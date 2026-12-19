<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcNature;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\ProductPhoto;
use App\Models\UgcDispute;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Litige UGC « produit abîmé ou différent » (#314) : la Face le signale sous 72 h après la
 * réception, avec un motif, une photo et un message ; ses délais s'arrêtent. Elle peut le retirer
 * tant que l'admin n'a pas tranché.
 */
class UgcDamagedProductReportTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const MESSAGE = 'Un des deux pots est arrivé fendu et la crème a coulé dans le coffret.';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2026-12-19 10:05:00');
        $this->setUpDisputeParties();
    }

    /** La page n'a pas à se recharger : la réponse ouvre déjà « Signaler un produit abîmé », 72 h après la réception. */
    #[DataProvider('ugcDealForms')]
    public function test_confirming_the_reception_answers_with_the_right_to_report_a_damaged_product(string $form): void
    {
        $this->travelTo('2026-12-14 10:00:00');
        $deal = $this->makeShippedDeal($form);

        $this->actingAs($this->faceUser)
            ->post(
                "/api/v1/face/shipments/{$deal->shipment()->sole()->uuid}/confirm-receipt",
                ['reception_photos' => [UploadedFile::fake()->image('recu.jpg', 800, 600)]],
                ['Accept' => 'application/json'],
            )
            ->assertOk()
            ->assertJsonPath('ugc_dispute.damage.allowed', true)
            ->assertJsonPath('ugc_dispute.damage.deadline_at', '2026-12-17T10:00:00+00:00')
            ->assertJsonPath('ugc_dispute.report.allowed', false);
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_face_reports_a_damaged_product(string $form): void
    {
        $deal = $this->makeReceivedDeal($form, ['recu_le' => '2026-12-18 09:40:00']);

        $this->damage($deal)
            ->assertCreated()
            ->assertJsonPath('message', 'Votre signalement est envoyé.')
            ->assertJsonPath('data.damage.allowed', false)
            ->assertJsonPath('data.damage.blocked_reason', 'already_used')
            ->assertJsonPath('data.disputes.0.type', 'product_damaged')
            ->assertJsonPath('data.disputes.0.type_label', 'Produit abîmé ou différent')
            ->assertJsonPath('data.disputes.0.reason', 'damaged_product')
            ->assertJsonPath('data.disputes.0.reason_label', 'Le produit est abîmé')
            ->assertJsonPath('data.disputes.0.message', self::MESSAGE)
            ->assertJsonPath('data.disputes.0.status', 'open');

        $dispute = UgcDispute::query()->sole();
        $this->assertSame(UgcDisputeType::ProductDamaged, $dispute->type);
        $this->assertSame($this->faceUser->id, $dispute->opened_by_user_id);

        $photo = ProductPhoto::query()->sole();
        $this->assertSame(UgcDispute::class, $photo->owner_type);
        $this->assertSame($dispute->id, $photo->owner_id);
        $this->assertSame('damage', $photo->kind);
        Storage::disk('local')->assertExists('products/'.$photo->filename);

        $shipment = $deal->shipment()->first();
        $this->assertSame('2026-12-19 10:05:00', $shipment->deadlines_paused_at?->toDateTimeString());
        $this->assertSame(UgcTunnelStatus::Received, $shipment->tunnel_status);
    }

    public function test_two_photos_are_accepted_and_three_refused(): void
    {
        $this->damage($this->makeReceivedDeal('paid_booking'), photos: 2)->assertCreated();
        $this->assertSame(2, ProductPhoto::query()->where('kind', 'damage')->count());

        $this->damage($this->makeReceivedDeal('product_mission'), photos: 3)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['damage_photos' => 'Vous ne pouvez joindre que 2 photos.']);
    }

    // --- Sous 72 h après la réception ---

    public function test_the_report_is_possible_until_72_hours_after_the_reception(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', ['recu_le' => '2026-12-18 09:40:00']);
        $this->travelTo('2026-12-21 09:40:00');

        $this->assertDamage($deal, allowed: true, blockedReason: null, deadlineAt: '2026-12-21T09:40:00+00:00');
        $this->damage($deal)->assertCreated();
    }

    public function test_after_72_hours_the_refusal_says_the_delay_is_over(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', ['recu_le' => '2026-12-18 09:40:00']);
        $this->travelTo('2026-12-21 09:40:01');

        $this->assertRefused(
            $this->damage($deal),
            'window_expired',
            'Le délai de 72 h pour signaler un produit abîmé ou différent est passé.',
        );
        $this->assertDamage($deal, allowed: false, blockedReason: 'window_expired', deadlineAt: '2026-12-21T09:40:00+00:00');
        $this->assertNull($deal->shipment()->first()->deadlines_paused_at);
    }

    public function test_a_product_not_received_yet_cannot_be_reported_damaged(): void
    {
        $deal = $this->makeShippedDeal('paid_booking');

        $this->assertRefused(
            $this->damage($deal),
            'not_received_yet',
            'Confirmez d\'abord la réception du produit : vous pourrez ensuite le signaler abîmé ou différent.',
        );
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function endedDeals(): array
    {
        return [
            'booking terminé' => ['paid_booking', ['status' => BookingStatus::Completed]],
            'candidature annulée' => ['paid_mission', ['status' => CandidatureStatus::Cancelled]],
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('endedDeals')]
    public function test_an_ended_deal_cannot_be_reported(string $form, array $state): void
    {
        $deal = $this->makeReceivedDeal($form);
        $deal->update($state);

        $this->assertRefused(
            $this->damage($deal),
            'deal_ended',
            'Ce deal est terminé : son produit ne peut plus être signalé.',
        );
    }

    // --- Un seul litige ---

    public function test_a_second_report_is_refused(): void
    {
        $deal = $this->makeReceivedDeal('product_booking');
        $this->makeDispute($deal, UgcDisputeType::ProductDamaged, ['status' => UgcDisputeStatus::Withdrawn, 'withdrawn_at' => now()]);

        $this->assertRefused(
            $this->damage($deal),
            'already_used',
            'Vous avez déjà signalé ce produit. Un seul signalement est possible par deal.',
        );
    }

    public function test_an_open_reception_contest_blocks_the_report(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $this->makeDispute($deal);

        $this->assertRefused(
            $this->damage($deal),
            'ugc_dispute_already_open',
            'Un litige est déjà ouvert sur ce deal. Vous pourrez en ouvrir un autre une fois qu\'il sera tranché ou retiré.',
        );
        $this->assertNull($deal->shipment()->first()->deadlines_paused_at);
    }

    public function test_an_open_damage_report_blocks_a_reception_contest(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->damage($deal)->assertCreated();

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/bookings/{$deal->uuid}/disputes", ['reason' => 'different_product', 'message' => 'Ce n\'est pas mon produit.'])
            ->assertUnprocessable()
            ->assertJsonPath('error.blocked_reason', 'ugc_dispute_already_open');
    }

    public function test_an_expired_window_is_not_blamed_on_an_open_dispute(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', ['recu_le' => now()->subHours(73)]);
        $this->makeDispute($deal);

        $this->assertRefused($this->damage($deal), 'window_expired');
    }

    public function test_a_prestation_cannot_be_reported_damaged(): void
    {
        // Même un suivi marqué reçu ne rend pas signalable une prestation : il n'y a pas de produit.
        $deal = $this->makeReceivedDeal('paid_booking');
        $deal->update(['ugc_nature' => UgcNature::Prestation]);

        $this->assertRefused(
            $this->damage($deal),
            'no_product',
            "Ce deal est une prestation : il n'y a pas de produit à signaler.",
        );
        $this->assertDatabaseCount('ugc_disputes', 0);
        $this->assertNull($deal->shipment->fresh()->deadlines_paused_at);
    }

    // --- Droits ---

    public function test_only_the_face_of_the_deal_reports(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $otherFace = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => Face::factory()->create()->id,
        ]);

        $this->damage($deal, as: $otherFace)->assertForbidden();
        $this->damage($deal, as: $this->producerUser)->assertForbidden();
        $this->assertDatabaseCount('ugc_disputes', 0);
    }

    // --- Saisie ---

    public function test_the_photo_is_required(): void
    {
        $this->damage($this->makeReceivedDeal('paid_booking'), photos: 0)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['damage_photos' => 'Ajoutez une photo qui montre le problème.']);
        $this->assertDatabaseCount('ugc_disputes', 0);
    }

    public function test_the_photo_must_be_a_jpg_or_png_image(): void
    {
        $this->actingAs($this->faceUser)
            ->post("/api/v1/face/bookings/{$this->makeReceivedDeal('paid_booking')->uuid}/disputes/damaged", [
                'reason' => 'damaged_product',
                'message' => self::MESSAGE,
                'damage_photos' => [UploadedFile::fake()->create('facture.pdf', 100, 'application/pdf')],
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['damage_photos.0']);
    }

    public function test_the_message_is_required(): void
    {
        $this->damage($this->makeReceivedDeal('paid_booking'), message: '  ')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['message' => 'Écrivez un message pour l\'administrateur.']);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidReasons(): array
    {
        return [
            'absent' => [null],
            'motif d\'une contestation du Producteur' => ['photos_do_not_show_product'],
            'inconnu' => ['broken'],
        ];
    }

    #[DataProvider('invalidReasons')]
    public function test_the_reason_must_be_one_of_the_three_damage_reasons(mixed $reason): void
    {
        $this->damage($this->makeReceivedDeal('paid_booking'), reason: $reason)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason' => 'Choisissez un motif dans la liste.']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function damageReasons(): array
    {
        return [
            'abîmé' => ['damaged_product', 'Le produit est abîmé'],
            'pas le produit annoncé' => ['not_the_announced_product', 'Ce n’est pas le produit annoncé'],
            'il manque une partie' => ['missing_part', 'Il manque une partie du produit'],
        ];
    }

    #[DataProvider('damageReasons')]
    public function test_each_damage_reason_is_accepted(string $reason, string $label): void
    {
        $this->damage($this->makeReceivedDeal('paid_booking'), reason: $reason)
            ->assertCreated()
            ->assertJsonPath('data.disputes.0.reason_label', $label);
    }

    public function test_the_producer_cannot_contest_with_a_damage_reason(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/bookings/{$deal->uuid}/disputes", ['reason' => 'damaged_product', 'message' => 'Abîmé.'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason' => 'Choisissez un motif dans la liste.']);
    }

    // --- Ce que voit le Producteur ---

    public function test_the_producer_reads_the_reason_but_neither_the_message_nor_the_photo(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->damage($deal)->assertCreated();

        $response = $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonPath('data.ugc_dispute.damage', null)
            ->assertJsonPath('data.ugc_dispute.disputes.0.type', 'product_damaged')
            ->assertJsonPath('data.ugc_dispute.disputes.0.reason_label', 'Le produit est abîmé')
            ->assertJsonMissingPath('data.ugc_dispute.disputes.0.message');

        $photo = ProductPhoto::query()->where('kind', 'damage')->sole();
        $this->assertStringNotContainsString($photo->uuid, (string) $response->getContent());
    }

    // --- Retrait par la Face ---

    public function test_the_face_withdraws_her_report(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->damage($deal)->assertCreated();
        $dispute = UgcDispute::query()->sole();

        $this->withdraw($dispute)
            ->assertOk()
            ->assertJsonPath('message', 'Votre signalement est retiré.')
            ->assertJsonPath('data.disputes.0.status', 'withdrawn');

        $this->assertSame(UgcDisputeStatus::Withdrawn, $dispute->refresh()->status);
        $this->assertNull($deal->shipment()->first()->deadlines_paused_at);

        $this->withdraw($dispute)
            ->assertConflict()
            ->assertJsonPath('error.message', 'Vous avez déjà retiré ce signalement.');
    }

    public function test_a_decided_report_cannot_be_withdrawn(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $dispute = $this->makeDispute($deal, UgcDisputeType::ProductDamaged, ['status' => UgcDisputeStatus::Resolved, 'resolved_at' => now()]);

        $this->withdraw($dispute)
            ->assertConflict()
            ->assertJsonPath('error.message', "Un administrateur a déjà tranché ce litige\u{00A0}: votre signalement ne peut plus être retiré.");
    }

    public function test_only_the_author_withdraws_the_report(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $dispute = $this->makeDispute($deal, UgcDisputeType::ProductDamaged);

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw")->assertForbidden();
        $this->withdraw($dispute, as: User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => Face::factory()->create()->id,
        ]))->assertForbidden();
        $this->assertSame(UgcDisputeStatus::Open, $dispute->refresh()->status);
    }

    public function test_the_face_cannot_withdraw_a_not_received_report(): void
    {
        $dispute = $this->makeDispute($this->makeShippedDeal('paid_booking'), UgcDisputeType::ProductNotReceived);

        $this->withdraw($dispute)->assertForbidden();
    }

    private function damage(
        Booking|Candidature $deal,
        mixed $reason = 'damaged_product',
        mixed $message = self::MESSAGE,
        int $photos = 1,
        ?User $as = null,
    ): TestResponse {
        return $this->reportDamagedProduct($deal, $reason, $message, $photos, $as);
    }

    private function withdraw(UgcDispute $dispute, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->faceUser)->postJson("/api/v1/face/disputes/{$dispute->uuid}/withdraw");
    }

    private function assertRefused(TestResponse $response, string $reason, ?string $message = null): void
    {
        $response->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.blocked_reason', $reason);

        if ($message !== null) {
            $this->assertSame($message, str_replace("\u{00A0}", ' ', $response->json('error.message')));
        }
    }

    private function assertDamage(Booking|Candidature $deal, bool $allowed, ?string $blockedReason, string $deadlineAt): void
    {
        $surfaces = $deal instanceof Booking
            ? ["/api/v1/bookings/{$deal->uuid}" => 'data', '/api/v1/bookings' => 'data.0']
            : ["/api/v1/face/missions/{$deal->mission->uuid}" => 'candidature', '/api/v1/face/candidatures' => 'data.0'];

        foreach ($surfaces as $url => $path) {
            $this->actingAs($this->faceUser)->getJson($url)->assertOk()->assertJsonPath("{$path}.ugc_dispute.damage", [
                'allowed' => $allowed,
                'deadline_at' => $deadlineAt,
                'blocked_reason' => $blockedReason,
            ]);
        }
    }
}
