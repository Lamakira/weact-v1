<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Events\ProductReceived;
use App\Mail\UgcDisputeMail;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Notification;
use App\Models\Shipment;
use App\Models\UgcDispute;
use App\Models\UgcSuspension;
use App\Services\Ugc\UgcDeliverableService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ImageContract\Concerns\BuildsImageContracts;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Produit non reçu, raison au Producteur (#271) : la réception est enregistrée à la date de la
 * décision, sans photo, et le deal continue. Aucun argent ne bouge.
 */
class AdminUgcDisputeNotReceivedForProducerTest extends TestCase
{
    use BuildsImageContracts;
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_reception_is_recorded_at_the_decision_without_moving_money(string $form): void
    {
        Event::fake([ProductReceived::class]);
        $deal = $this->makeShippedDeal($form);
        $dispute = $this->report($deal);
        $before = $this->moneyAndStates($deal);
        $this->travel(5)->hours();

        $this->resolve($dispute, expectedRefund: 0)
            ->assertOk()
            ->assertJsonPath('data.outcome_label', 'Le Producteur a raison')
            ->assertJsonPath('data.options', []);

        $this->assertDecided($dispute, refunded: 0);
        $shipment = $deal->shipment()->first();
        $this->assertSame(UgcTunnelStatus::Received, $shipment->tunnel_status);
        $this->assertTrue(now()->equalTo($shipment->recu_le));
        $this->assertTrue($dispute->fresh()->resolved_at->equalTo($shipment->recu_le));
        $this->assertSame(0, $shipment->receptionPhotos()->count());
        // Deal, mission, séquestre, soldes et journaux d'argent : identiques.
        $this->assertSame(
            array_diff_key($before, ['shipment' => 1]),
            array_diff_key($this->moneyAndStates($deal), ['shipment' => 1]),
        );
        Event::assertNotDispatched(ProductReceived::class);
    }

    /** Les messages « produit reçu » diraient que la Face a confirmé la réception. */
    public function test_no_product_received_message_is_sent(): void
    {
        Mail::fake();

        $this->decideForProducer($this->makeShippedDeal('paid_booking'));

        $this->assertDatabaseMissing('notifications', ['type' => 'ugc_product_received']);
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_face_has_seven_days_from_the_decision_to_send_her_video(string $form): void
    {
        $this->travelTo('2026-12-15 09:00:00');
        $deal = $this->makeShippedDeal($form);
        $this->decideForProducer($deal);

        $this->assertSame('2026-12-22T09:00:00+00:00', $this->seenByFace($deal)['shipment']['unboxing_deadline_at']);
        // Les deux parties lisent la même date (heure du Bénin).
        foreach ([$this->faceUser, $this->producerUser] as $user) {
            $this->assertStringContainsString('22 décembre 2026 à 10:00', Notification::query()
                ->where('user_id', $user->id)->where('type', 'ugc_dispute_resolved')->sole()->data['message']);
        }

        $this->travelTo('2026-12-22 08:59:59');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertDatabaseCount('ugc_suspensions', 0);

        $this->travelTo('2026-12-22 09:00:01');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame($deal->shipment()->first()->id, UgcSuspension::query()->sole()->shipment_id);
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_face_can_send_her_unboxing_video(string $form): void
    {
        Storage::fake('local');
        // Seules les étapes ffmpeg sont doublées : les gardes et la transition restent réelles.
        $this->partialMock(UgcDeliverableService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getVideoDuration')->andReturn(42.0);
            $mock->shouldReceive('storeMedia')->andReturn(['video_path' => 'ugc/test.mp4', 'thumbnail_path' => 'ugc/test.jpg', 'duree_seconds' => 42]);
        });
        $deal = $this->makeShippedDeal($form);
        $this->decideForProducer($deal);

        $this->actingAs($this->faceUser)
            ->post("/api/v1/face/shipments/{$deal->shipment()->first()->uuid}/deliverables", [
                'video' => UploadedFile::fake()->create('unboxing.mp4', 1000, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertCreated();

        $this->assertSame(UgcTunnelStatus::UnboxingInReview, $deal->shipment()->first()->tunnel_status);
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_producer_cannot_contest_this_reception(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $this->decideForProducer($deal);

        $segment = $deal instanceof Booking ? 'bookings' : 'candidatures';
        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/{$segment}/{$deal->uuid}/disputes", ['reason' => 'other', 'message' => 'Bocal cassé.'])
            ->assertUnprocessable()
            ->assertJsonPath('error.blocked_reason', 'recorded_by_admin')
            ->assertJsonPath('error.message', "Un administrateur a enregistré cette réception\u{00A0}: elle ne peut pas être contestée.");

        $this->assertDatabaseCount('ugc_disputes', 1);
    }

    /** Aucune photo sur les écrans des deux parties ni dans l'export : une liste vide, pas une erreur. */
    #[DataProvider('ugcDealForms')]
    public function test_both_parties_read_a_reception_without_photos(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $this->decideForProducer($deal);

        $producer = $deal instanceof Booking
            ? $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$deal->uuid}")->assertOk()->json('data')
            : $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$deal->mission->uuid}/candidatures")->assertOk()->json('data.0');

        foreach ([$producer, $this->seenByFace($deal)] as $seen) {
            $this->assertSame(now()->toIso8601String(), $seen['shipment']['recu_le']);
            $this->assertSame([], $seen['shipment']['reception_photos'] ?? []);
            $this->assertSame('favor_producer', $seen['ugc_dispute']['disputes'][0]['outcome']);
            $this->assertNull($seen['ugc_dispute']['disputes'][0]['amounts']);
        }
        $this->actingAs($this->faceUser)->getJson('/api/v1/user/data-export')->assertOk();
    }

    // --- Autorisation d'image ---

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function imageAuthorisations(): array
    {
        return [
            'booking produit seul : prend effet' => ['product_booking', 'effective'],
            'mission produit seul : prend effet' => ['product_mission', 'effective'],
            'booking payant : attend le versement' => ['paid_booking', 'signed'],
            'mission payante : attend le versement' => ['paid_mission', 'signed'],
        ];
    }

    #[DataProvider('imageAuthorisations')]
    public function test_the_image_authorisation_takes_effect_as_for_a_confirmed_reception(string $form, string $status): void
    {
        $byDecision = $this->makeShippedDeal($form);
        $contract = $this->signedContract($byDecision);
        $this->decideForProducer($byDecision);

        $byFace = $this->makeShippedDeal($form);
        $witness = $this->signedContract($byFace);
        ProductReceived::dispatch($byFace->shipment);

        $this->assertSame($status, $contract->fresh()->status());
        $this->assertSame($status, $witness->fresh()->status());
        if ($status === 'effective') {
            $this->assertTrue(now()->equalTo($contract->fresh()->effective_at));
        }
    }

    public function test_a_cancelled_image_authorisation_never_takes_effect(): void
    {
        $deal = $this->makeShippedDeal('product_booking');
        $contract = $this->signedContract($deal, ['voided_at' => now()->subDay()]);

        $this->decideForProducer($deal);

        $this->assertNull($contract->fresh()->effective_at);
    }

    // --- Refus et échecs ---

    #[DataProvider('ugcDealForms')]
    public function test_a_replayed_decision_never_restarts_the_delay(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $dispute = $this->decideForProducer($deal);
        $before = $this->moneyAndStates($deal);

        $this->travel(2)->days();
        foreach (['favor_producer', 'favor_face'] as $outcome) {
            $this->resolve($dispute, expectedRefund: 0, outcome: $outcome)
                ->assertConflict()
                ->assertJsonPath('error.message', 'Vous avez déjà tranché ce litige.');
        }

        $this->assertSame($before, $this->moneyAndStates($deal));
    }

    /**
     * @return array<string, array{0: class-string<Model>}>
     */
    public static function failingWrites(): array
    {
        return ['envoi' => [Shipment::class], 'litige' => [UgcDispute::class]];
    }

    /**
     * @param  class-string<Model>  $failing
     */
    #[DataProvider('failingWrites')]
    public function test_a_failed_write_cancels_the_whole_decision(string $failing): void
    {
        $deal = $this->makeShippedDeal('product_booking');
        $contract = $this->signedContract($deal);
        $dispute = $this->report($deal);
        $before = $this->moneyAndStates($deal);
        $broken = true;
        $failing::saving(function () use (&$broken): void {
            if ($broken) {
                throw new \RuntimeException('Base indisponible');
            }
        });

        $this->resolve($dispute, expectedRefund: 0)->assertInternalServerError();

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertSame($before, $this->moneyAndStates($deal));
        $this->assertNull($contract->fresh()->effective_at);

        $broken = false;
        $this->resolve($dispute, expectedRefund: 0)->assertOk();
        $this->assertSame('effective', $contract->fresh()->status());
    }

    /**
     * Là où la Face ne pourrait pas confirmer la réception, elle ne pourrait pas non plus envoyer sa
     * vidéo : enregistrer la réception la suspendrait au bout de 7 jours.
     *
     * @return array<string, array{0: string, 1: \Closure(Booking|Candidature): mixed, 2: string}>
     */
    public static function unrecordableReceptions(): array
    {
        return [
            'commission en cours de remboursement' => ['product_booking', fn (Booking $b) => $b->update(['commission_refund_requested_at' => now()]), 'le booking'],
            'commission de la mission rendue' => ['product_mission', fn (Candidature $c) => $c->mission->update(['commission_refunded_at' => now()]), 'la mission'],
            'séquestre de la place déjà rendu' => ['paid_mission', fn (Candidature $c) => $c->paymentEntry()->update(['escrow_status' => 'refunded']), 'la mission'],
            'place marquée en cours' => ['paid_mission', fn (Candidature $c) => $c->update(['status' => CandidatureStatus::InProgress]), 'la mission'],
        ];
    }

    /**
     * @param  \Closure(Booking|Candidature): mixed  $break
     */
    #[DataProvider('unrecordableReceptions')]
    public function test_a_reception_the_face_could_not_follow_up_is_not_recorded(string $form, \Closure $break, string $toCheck): void
    {
        $deal = $this->makeShippedDeal($form);
        $dispute = $this->report($deal);
        $break($deal);
        $before = $this->moneyAndStates($deal);
        $message = "La réception ne peut pas être enregistrée : dans l'état actuel du deal, Aïcha Dossou ne pourrait pas envoyer sa vidéo. Faites vérifier {$toCheck} par l'équipe technique avant de donner raison au Producteur.";

        $this->assertSame($message, $this->readable($this->producerOption())['blocked_reason']);
        $response = $this->resolve($dispute, expectedRefund: 0)->assertUnprocessable();

        $this->assertSame($message, str_replace("\u{00A0}", ' ', $response->json('error.message')));
        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertSame($before, $this->moneyAndStates($deal));
    }

    public function test_a_deal_that_already_ended_records_the_decision_without_a_reception(): void
    {
        $deal = $this->makeShippedDeal('paid_booking');
        $dispute = $this->report($deal);
        $deal->update(['status' => BookingStatus::CancelledByProducer]);
        $before = $this->moneyAndStates($deal);

        $option = $this->readable($this->producerOption());
        $this->assertSame('Enregistrer la décision', $option['confirm']['submit_label']);
        $this->assertSame([
            ['check', null, 'Le deal est déjà terminé : il ne change pas.'],
            ['wallet', null, 'Aucun mouvement d\'argent.'],
        ], $option['confirm']['consequences']);
        $this->resolve($dispute, expectedRefund: 0)->assertOk();

        $this->assertDecided($dispute, refunded: 0);
        $this->assertSame($before, $this->moneyAndStates($deal));
    }

    // --- Conséquences lues par l'admin ---

    public function test_the_consequences_of_the_recorded_reception(): void
    {
        $this->report($this->makeShippedDeal('paid_booking'));

        $this->assertSame([
            'outcome' => 'favor_producer',
            'title' => 'Le Producteur a raison',
            'action_label' => 'Donner raison au Producteur',
            'closes_deal' => false,
            'refund_amount' => 0,
            'blocked_reason' => null,
            'summary' => [
                ['check', null, 'Réception enregistrée, sans photo'],
                ['clock', null, '7 jours pour envoyer la vidéo Unboxing'],
                ['wallet', null, 'Aucun mouvement d\'argent'],
            ],
            'confirm' => [
                'title' => 'Donner raison à Nala Cosmétiques ?',
                'consequences' => [
                    ['check', null, 'La réception est enregistrée à la date de votre décision, sans photo.'],
                    ['clock', null, 'Aïcha Dossou a 7 jours pour envoyer sa vidéo Unboxing.'],
                    ['wallet', null, 'Aucun mouvement d\'argent.'],
                    ['lock', null, 'Nala Cosmétiques ne pourra pas contester cette réception.'],
                ],
                'submit_label' => 'Enregistrer la réception',
            ],
        ], $this->readable($this->producerOption()));
    }

    public function test_a_party_without_a_name_is_called_by_its_role(): void
    {
        $this->eraseDisputePartyNames();
        $this->report($this->makeShippedDeal('paid_booking'));

        $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')
            ->assertJsonPath('data.0.face.display_name', 'Face')
            ->assertJsonPath('data.0.producer.display_name', 'Producteur');

        $recorded = $this->readable($this->option('favor_producer'));
        $this->assertSame('Donner raison au Producteur ?', $recorded['confirm']['title']);
        $this->assertContains(['clock', null, 'La Face a 7 jours pour envoyer sa vidéo Unboxing.'], $recorded['confirm']['consequences']);
        $this->assertContains(['lock', null, 'Le Producteur ne pourra pas contester cette réception.'], $recorded['confirm']['consequences']);

        $closed = $this->readable($this->option('favor_face'));
        $this->assertSame('Donner raison à la Face ?', $closed['confirm']['title']);
        $this->assertContains(['wallet', '36 000 F CFA', 'rendus au Producteur'], $closed['summary']);
        $this->assertContains(['closed', null, "Le deal est clos. La Face n'a pas de vidéo à livrer et garde son accès à l'UGC."], $closed['confirm']['consequences']);
        $this->assertContains(['wallet', '36 000 F CFA', 'sont crédités sur le portefeuille du Producteur.'], $closed['confirm']['consequences']);
    }

    /** Inventaire complet, sans doublure d'événement : un message de litige par partie, rien d'autre. */
    #[DataProvider('ugcDealForms')]
    public function test_each_party_receives_the_dispute_message_and_nothing_else(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $dispute = $this->makeDispute($deal, UgcDisputeType::ProductNotReceived);
        $amount = $this->option('favor_producer', $dispute)['refund_amount'];
        $before = (int) Notification::query()->max('id');
        $sent = Mail::fake();

        $this->resolve($dispute, $amount, 'favor_producer')->assertOk();

        $received = Notification::query()->where('id', '>', $before)->get();
        $this->assertEqualsCanonicalizing(
            [[$this->producerUser->id, 'ugc_dispute_resolved'], [$this->faceUser->id, 'ugc_dispute_resolved']],
            $received->map(fn (Notification $notification): array => [$notification->user_id, $notification->type])->all(),
        );
        Mail::assertQueued(UgcDisputeMail::class, 2);
        $sent->assertOutgoingCount(2);
    }

    // --- Aides ---

    private function report(Booking|Candidature $deal): UgcDispute
    {
        return $this->makeDispute($deal, UgcDisputeType::ProductNotReceived);
    }

    private function decideForProducer(Booking|Candidature $deal): UgcDispute
    {
        return $this->decide($deal, UgcDisputeType::ProductNotReceived);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function signedContract(Booking|Candidature $deal, array $overrides = []): \App\Models\ImageContract
    {
        return $deal instanceof Booking
            ? $this->makeSignedContract($deal, $overrides)
            : $this->makeCandidatureContract($deal, $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function seenByFace(Booking|Candidature $deal): array
    {
        [$url, $path] = $deal instanceof Booking
            ? ["/api/v1/bookings/{$deal->uuid}", 'data']
            : ['/api/v1/face/candidatures', 'data.0'];

        return $this->actingAs($this->faceUser)->getJson($url)->assertOk()->json($path);
    }
}
