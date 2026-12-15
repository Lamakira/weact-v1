<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\DisputeResolutionOutcome;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Producer;
use App\Models\User;
use App\Services\Ugc\UgcSuspensionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Litige UGC (#266) : le Producteur conteste la réception confirmée par la Face.
 */
class UgcReceptionContestTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->setUpDisputeParties();
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_producer_contests_a_reception(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);

        $this->contest($deal)->assertCreated();

        $this->assertDatabaseHas('ugc_disputes', [
            'owner_type' => $deal::class,
            'owner_id' => $deal->id,
            'type' => 'reception_contested',
            'opened_by_user_id' => $this->producerUser->id,
            'reason' => 'different_product',
            'message' => 'Le coffret envoyé est en bois.',
            'status' => 'open',
            'opened_at' => now(),
            'refunded_amount' => null,
        ]);
    }

    // --- Délai de 72 h ---

    public function test_a_reception_is_contestable_up_to_72_hours_included(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', ['recu_le' => now()]);

        $this->travel(72)->hours();

        $this->contest($deal)->assertCreated();
    }

    public function test_a_reception_is_no_longer_contestable_after_72_hours(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', ['recu_le' => now()]);

        $this->travel(72 * 3600 + 1)->seconds();

        $this->assertRefused($this->contest($deal), 'window_expired', 'Le délai de 72 h pour contester cette réception est passé.');
    }

    public function test_the_contest_window_follows_the_configuration(): void
    {
        config(['ugc.reception_contest_hours' => 24]);
        $deal = $this->makeReceivedDeal('paid_booking', ['recu_le' => now()->subHours(25)]);

        $this->assertRefused($this->contest($deal), 'window_expired', 'Le délai de 24 h pour contester cette réception est passé.');
    }

    // --- Droits ---

    #[DataProvider('ugcDealForms')]
    public function test_only_the_producer_of_the_deal_contests(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);

        $otherProducer = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => Producer::factory()->create()->id,
        ]);

        $this->contest($deal, as: $otherProducer)->assertForbidden();
        $this->contest($deal, as: $this->faceUser)->assertForbidden();
        $this->assertDatabaseCount('ugc_disputes', 0);
    }

    // --- État du deal ---

    public function test_a_product_not_received_yet_cannot_be_contested(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', [
            'recu_le' => null,
            'tunnel_status' => UgcTunnelStatus::Shipped,
        ]);

        $this->assertRefused($this->contest($deal), 'not_received_yet');
    }

    public function test_a_shooting_booking_cannot_be_contested(): void
    {
        $booking = Booking::factory()->accepted()->create([
            'producer_id' => $this->producerUser->id,
            'face_id' => $this->faceUser->id,
        ]);

        $this->assertRefused($this->contest($booking), 'not_received_yet');
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function endedDeals(): array
    {
        return [
            'booking terminé' => ['paid_booking', ['status' => BookingStatus::Completed]],
            'booking annulé par la Face' => ['product_booking', ['status' => BookingStatus::CancelledByFace]],
            'booking annulé par le Producteur' => ['paid_booking', ['status' => BookingStatus::CancelledByProducer]],
            'candidature terminée' => ['product_mission', ['status' => CandidatureStatus::Completed]],
            'candidature annulée' => ['paid_mission', ['status' => CandidatureStatus::Cancelled]],
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('endedDeals')]
    public function test_an_ended_deal_cannot_be_contested(string $form, array $state): void
    {
        $deal = $this->makeReceivedDeal($form);
        $deal->update($state);

        $this->assertRefused($this->contest($deal), 'deal_ended');
    }

    /**
     * @return array<string, array{0: UgcTunnelStatus}>
     */
    public static function finishedTunnels(): array
    {
        return [
            'terminé' => [UgcTunnelStatus::Completed],
            'clos par litige' => [UgcTunnelStatus::ClosedByDispute],
        ];
    }

    #[DataProvider('finishedTunnels')]
    public function test_a_finished_tunnel_cannot_be_contested(UgcTunnelStatus $status): void
    {
        $deal = $this->makeReceivedDeal('product_mission', ['tunnel_status' => $status]);

        $this->assertRefused($this->contest($deal), 'deal_ended');
    }

    public function test_a_candidature_in_progress_can_be_contested(): void
    {
        $deal = $this->makeReceivedDeal('product_mission');
        $deal->update(['status' => CandidatureStatus::InProgress]);

        $this->contest($deal)->assertCreated();
    }

    /**
     * Séquestre déjà rendu et envoi suspendu : le deal reste contestable pendant les 72 h.
     */
    #[DataProvider('ugcDealForms')]
    public function test_a_deal_suspended_with_its_face_can_be_contested(string $form): void
    {
        $deal = $this->makeReceivedDeal($form, ['recu_le' => now()->subHours(71)]);

        app(UgcSuspensionService::class)->suspendForOverdueShipment($deal->shipment);
        $this->assertSame(UgcTunnelStatus::Suspended, $deal->shipment->fresh()->tunnel_status);

        $this->contest($deal)->assertCreated();
    }

    public function test_a_face_suspended_by_another_deal_does_not_prevent_the_contest(): void
    {
        $otherDeal = $this->makeReceivedDeal('product_booking', ['recu_le' => now()->subDays(8)]);
        app(UgcSuspensionService::class)->suspendForOverdueShipment($otherDeal->shipment);
        $deal = $this->makeReceivedDeal('paid_booking');

        $this->contest($deal)->assertCreated();
    }

    // --- Un seul litige de ce type par deal ---

    #[DataProvider('ugcDealForms')]
    public function test_a_second_contest_is_refused(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);

        $this->contest($deal)->assertCreated();
        $this->assertRefused($this->contest($deal), 'already_used');
        $this->assertDatabaseCount('ugc_disputes', 1);
    }

    public function test_a_withdrawn_contest_does_not_open_the_right_again(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->makeDispute($deal, attributes: ['status' => UgcDisputeStatus::Withdrawn, 'withdrawn_at' => now()]);

        $this->assertRefused($this->contest($deal), 'already_used');
    }

    public function test_a_withdrawn_report_of_the_face_does_not_prevent_the_contest(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->makeDispute($deal, UgcDisputeType::ProductNotReceived, [
            'status' => UgcDisputeStatus::Withdrawn,
            'withdrawn_at' => now(),
        ]);

        $this->contest($deal)->assertCreated();
    }

    public function test_a_reception_recorded_by_the_admin_cannot_be_contested(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->makeDispute($deal, UgcDisputeType::ProductNotReceived, [
            'status' => UgcDisputeStatus::Resolved,
            'outcome' => DisputeResolutionOutcome::FavorProducer,
            'resolved_at' => now(),
        ]);

        $this->assertRefused($this->contest($deal), 'recorded_by_admin');
    }

    // --- Saisie ---

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function invalidInputs(): array
    {
        return [
            'motif absent' => [['reason' => null], 'reason', 'Choisissez un motif dans la liste.'],
            'motif hors liste' => [['reason' => 'too_late'], 'reason', 'Choisissez un motif dans la liste.'],
            'message vide' => [['message' => '   '], 'message', 'Écrivez un message pour l\'administrateur.'],
            'message trop long' => [['message' => str_repeat('é', 1001)], 'message', 'Le message ne peut pas dépasser 1 000 caractères.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('invalidInputs')]
    public function test_an_invalid_contest_is_refused_with_a_clear_message(array $payload, string $field, string $message): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');

        $this->contest($deal, $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field => $message]);
        $this->assertDatabaseCount('ugc_disputes', 0);
    }

    public function test_a_message_of_1000_characters_is_accepted(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');

        $this->contest($deal, ['message' => str_repeat('é', 1000)])->assertCreated();
    }

    private function assertRefused(TestResponse $response, string $reason, ?string $message = null): void
    {
        $response->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.blocked_reason', $reason);

        if ($message !== null) {
            $response->assertJsonPath('error.message', $message);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function contest(Booking|Candidature $deal, array $payload = [], ?User $as = null): TestResponse
    {
        $segment = $deal instanceof Booking ? 'bookings' : 'candidatures';

        return $this->actingAs($as ?? $this->producerUser)
            ->postJson("/api/v1/producer/{$segment}/{$deal->uuid}/disputes", [
                'reason' => 'different_product',
                'message' => 'Le coffret envoyé est en bois.',
                ...$payload,
            ]);
    }
}
