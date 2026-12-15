<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\User;
use App\Services\Ugc\UgcSuspensionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Litige UGC (#271) : la Face signale qu'elle n'a pas reçu le produit, à partir de 7 jours après
 * l'expédition et tant que l'envoi est à « Produit expédié ».
 */
class UgcNotReceivedReportTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const MESSAGE = 'Le point relais n\'a aucun colis à mon nom.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->setUpDisputeParties();
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_face_reports_a_product_not_received(string $form): void
    {
        $deal = $this->makeShippedDeal($form);

        $this->report($deal)
            ->assertCreated()
            ->assertJsonPath('message', 'Votre signalement est envoyé.')
            ->assertJsonPath('data.contest', null)
            ->assertJsonPath('data.report.allowed', false)
            ->assertJsonPath('data.report.blocked_reason', 'already_used')
            ->assertJsonPath('data.disputes.0.type', 'product_not_received')
            ->assertJsonPath('data.disputes.0.reason_label', 'Produit non reçu')
            ->assertJsonPath('data.disputes.0.message', self::MESSAGE);

        $this->assertDatabaseHas('ugc_disputes', [
            'owner_type' => $deal::class,
            'owner_id' => $deal->id,
            'type' => 'product_not_received',
            'opened_by_user_id' => $this->faceUser->id,
            'reason' => null,
            'message' => self::MESSAGE,
            'status' => 'open',
            'opened_at' => now(),
            'refunded_amount' => null,
        ]);
        $this->assertSame(UgcTunnelStatus::Shipped, $deal->shipment()->first()->tunnel_status);
    }

    // --- À partir de 7 jours ---

    /**
     * @return array<string, array{0: int}>
     */
    public static function tooEarly(): array
    {
        return ['6 jours' => [6 * 86400], '7 jours moins une seconde' => [7 * 86400 - 1]];
    }

    #[DataProvider('tooEarly')]
    public function test_before_seven_days_the_face_reads_from_when_she_can_report(int $seconds): void
    {
        $this->travelTo('2026-12-10 14:10:00');
        $deal = $this->makeShippedDeal('paid_booking', ['shipped_at' => now()]);

        $this->travel($seconds)->seconds();

        $this->assertRefused(
            $this->report($deal),
            'too_early',
            'Vous pourrez signaler un produit non reçu à partir du 17 décembre 2026 à 15:10.',
        );
        $this->assertReport($deal, allowed: false, blockedReason: 'too_early', availableAt: '2026-12-17T14:10:00+00:00');
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_report_opens_exactly_seven_days_after_the_shipment(string $form): void
    {
        $this->travelTo('2026-12-10 14:10:00');
        $deal = $this->makeShippedDeal($form, ['shipped_at' => now()]);

        $this->travel(7)->days();

        $this->assertReport($deal, allowed: true, blockedReason: null, availableAt: '2026-12-17T14:10:00+00:00');
        $this->report($deal)->assertCreated();
    }

    public function test_the_delay_follows_the_configuration(): void
    {
        config(['ugc.not_received_report_days' => 10]);

        $this->assertRefused($this->report($this->makeShippedDeal('paid_booking')), 'too_early');
    }

    // --- Droits ---

    #[DataProvider('ugcDealForms')]
    public function test_only_the_face_of_the_deal_reports(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $otherFace = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => Face::factory()->create()->id,
        ]);

        $this->report($deal, as: $otherFace)->assertForbidden();
        $this->report($deal, as: $this->producerUser)->assertForbidden();
        $this->assertDatabaseCount('ugc_disputes', 0);
    }

    public function test_the_producer_never_reads_when_the_face_can_report(): void
    {
        $deal = $this->makeShippedDeal('paid_booking');

        $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonPath('data.ugc_dispute.report', null)
            ->assertJsonPath('data.ugc_dispute.contest.blocked_reason', 'not_received_yet');
    }

    // --- État du deal ---

    #[DataProvider('ugcDealForms')]
    public function test_a_received_product_cannot_be_reported(string $form): void
    {
        $deal = $this->makeReceivedDeal($form, ['shipped_at' => now()->subDays(9)]);

        $this->assertRefused(
            $this->report($deal),
            'already_received',
            'La réception de ce produit est déjà enregistrée : il ne peut plus être signalé comme non reçu.',
        );
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function endedDeals(): array
    {
        return [
            'booking terminé' => ['paid_booking', ['status' => BookingStatus::Completed]],
            'booking annulé' => ['product_booking', ['status' => BookingStatus::CancelledByProducer]],
            'candidature terminée' => ['product_mission', ['status' => CandidatureStatus::Completed]],
            'candidature annulée' => ['paid_mission', ['status' => CandidatureStatus::Cancelled]],
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('endedDeals')]
    public function test_an_ended_deal_cannot_be_reported(string $form, array $state): void
    {
        $deal = $this->makeShippedDeal($form);
        $deal->update($state);

        $this->assertRefused(
            $this->report($deal),
            'deal_ended',
            'Ce deal est terminé : son produit ne peut plus être signalé comme non reçu.',
        );
    }

    public function test_a_product_not_shipped_yet_is_not_called_an_ended_deal(): void
    {
        $deal = $this->makeShippedDeal('paid_booking');
        $deal->shipment->delete();

        $this->assertRefused($this->report($deal), 'deal_ended', 'Aucun produit n\'a encore été expédié pour ce deal.');
    }

    public function test_a_face_suspended_by_another_deal_can_still_report(): void
    {
        $late = $this->makeReceivedDeal('product_booking', ['recu_le' => now()->subDays(8)]);
        app(UgcSuspensionService::class)->suspendForOverdueShipment($late->shipment);
        $this->assertDatabaseCount('ugc_suspensions', 1);

        $this->report($this->makeShippedDeal('paid_booking'))->assertCreated();
    }

    // --- Un seul signalement par deal ---

    #[DataProvider('ugcDealForms')]
    public function test_a_second_report_is_refused(string $form): void
    {
        $deal = $this->makeShippedDeal($form);

        $this->report($deal)->assertCreated();
        $this->assertRefused(
            $this->report($deal),
            'already_used',
            'Vous avez déjà signalé ce produit comme non reçu. Un seul signalement est possible par deal.',
        );
        $this->assertDatabaseCount('ugc_disputes', 1);
    }

    public function test_a_withdrawn_report_does_not_open_the_right_again(): void
    {
        $deal = $this->makeShippedDeal('paid_booking');
        $this->makeDispute($deal, UgcDisputeType::ProductNotReceived, ['status' => UgcDisputeStatus::Withdrawn, 'withdrawn_at' => now()]);

        $this->assertRefused($this->report($deal), 'already_used');
    }

    // --- Saisie ---

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function invalidMessages(): array
    {
        return [
            'absent' => [null, 'Écrivez un message pour l\'administrateur.'],
            'vide' => ['   ', 'Écrivez un message pour l\'administrateur.'],
            'trop long' => [str_repeat('é', 1001), 'Le message ne peut pas dépasser 1 000 caractères.'],
        ];
    }

    #[DataProvider('invalidMessages')]
    public function test_a_report_without_a_valid_message_is_refused(mixed $message, string $error): void
    {
        $this->report($this->makeShippedDeal('paid_booking'), $message)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['message' => $error]);
        $this->assertDatabaseCount('ugc_disputes', 0);
    }

    public function test_a_message_of_1000_characters_is_accepted(): void
    {
        $this->report($this->makeShippedDeal('paid_booking'), str_repeat('é', 1000))->assertCreated();
    }

    private function report(Booking|Candidature $deal, mixed $message = self::MESSAGE, ?User $as = null): TestResponse
    {
        $segment = $deal instanceof Booking ? 'bookings' : 'candidatures';

        return $this->actingAs($as ?? $this->faceUser)
            ->postJson("/api/v1/face/{$segment}/{$deal->uuid}/disputes", ['message' => $message]);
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

    /** Le bloc `report` sur chaque écran de la Face qui porte l'envoi. */
    private function assertReport(Booking|Candidature $deal, bool $allowed, ?string $blockedReason, string $availableAt): void
    {
        $surfaces = $deal instanceof Booking
            ? ["/api/v1/bookings/{$deal->uuid}" => 'data', '/api/v1/bookings' => 'data.0']
            : ["/api/v1/face/missions/{$deal->mission->uuid}" => 'candidature', '/api/v1/face/candidatures' => 'data.0'];

        foreach ($surfaces as $url => $path) {
            $this->actingAs($this->faceUser)->getJson($url)->assertOk()->assertJsonPath("{$path}.ugc_dispute.report", [
                'allowed' => $allowed,
                'available_at' => $availableAt,
                'blocked_reason' => $blockedReason,
            ]);
        }
    }
}
