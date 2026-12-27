<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\PlaceClosedReason;
use App\Enums\UgcDisputeType;
use App\Enums\UgcRefundReason;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\EscrowTransaction;
use App\Models\MissionPaymentCandidature;
use App\Models\UgcSuspension;
use App\Services\BookingService;
use App\Services\FedapayService;
use App\Services\MissionPaymentService;
use App\Services\Ugc\UgcRefundService;
use App\Services\Ugc\UgcSuspensionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Revenus de la page Finance (#279, #280) : ce que WeAct garde réellement, y compris quand un deal
 * s'arrête avant la fin. Montants des deals UGC : voir BuildsUgcDisputes.
 */
class AdminFinanceRevenueTest extends TestCase
{
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
        $this->mock(FedapayService::class, fn (MockInterface $mock) => $mock->shouldReceive('getBalanceSummary')->andReturn([
            'available' => false, 'total_amount' => null, 'refreshed_at' => now()->toIso8601String(), 'error' => null,
        ]));
    }

    private function assertRevenue(int $bookings = 0, int $missions = 0): void
    {
        $platform = $this->actingAs($this->admin)->getJson('/api/v1/admin/finance/overview')->assertOk()->json('data.platform');

        $this->assertSame(
            ['total' => $bookings + $missions, 'bookings' => $bookings, 'missions' => $missions],
            ['total' => $platform['amount'], 'bookings' => $platform['from_bookings'], 'missions' => $platform['from_missions']],
        );
    }

    // --- Bookings (#279) ---

    public function test_a_paid_booking_closed_by_dispute_for_the_producer_counts_nothing(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->assertRevenue(bookings: 0);

        $this->decide($deal);

        $this->assertRevenue(bookings: 0);
    }

    public function test_a_product_only_booking_closed_by_dispute_counts_the_commission_only_if_it_is_kept(): void
    {
        $this->decide($this->makeShippedDeal('product_booking'), UgcDisputeType::ProductNotReceived, 'favor_face');
        $this->assertRevenue(bookings: 3000);

        // Commission rendue au Producteur : rien de plus.
        $this->decide($this->makeReceivedDeal('product_booking'));
        $this->assertRevenue(bookings: 3000);
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function suspendedBookings(): array
    {
        return ['payant' => ['paid_booking', 8000], 'produit seul' => ['product_booking', 3000]];
    }

    #[DataProvider('suspendedBookings')]
    public function test_a_suspended_booking_counts_once_even_if_the_face_finishes_late(string $form, int $kept): void
    {
        $deal = $this->makeReceivedDeal($form);
        $this->makeReceivedDeal('product_booking'); // Autre deal, toujours en cours : jamais compté.

        $this->suspendFace($deal);
        $this->assertRevenue(bookings: $kept);

        // La Face reprend en retard, puis le Producteur valide : la part de WeAct est déjà acquise.
        $this->assertSame('resumed', app(UgcSuspensionService::class)->resumeForLateCompletion(UgcSuspension::query()->sole()));
        $this->assertRevenue(bookings: $kept);

        DB::transaction(fn () => app(BookingService::class)->completeUgcBooking($deal->fresh()));
        $this->assertSame(BookingStatus::Completed, $deal->fresh()->status);
        $this->assertRevenue(bookings: $kept);
    }

    public function test_a_paid_booking_cancelled_before_the_shoot_counts_the_ten_percent_kept(): void
    {
        $booking = $this->makePaidBooking(['date_debut' => now()->addWeek(), 'date_fin' => now()->addWeek()]);

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/bookings/{$booking->uuid}/cancel", ['cancellation_reason' => 'schedule_conflict'])
            ->assertOk();

        $this->assertRevenue(bookings: 11000);
    }

    public function test_a_late_cancellation_counts_only_once_its_money_is_settled(): void
    {
        $this->makePaidBooking(['status' => BookingStatus::CancelledByProducer, 'settlement_due_at' => now()->subHour()]);
        $this->assertRevenue(bookings: 0);

        $this->artisan('bookings:settle-disputes')->assertSuccessful();

        $this->assertRevenue(bookings: 11000);
    }

    public function test_a_late_cancellation_decided_for_the_face_counts_both_commissions(): void
    {
        $booking = $this->makePaidBooking([
            'status' => BookingStatus::CancelledByProducer,
            'settlement_due_at' => now()->addHours(10),
            'disputed_at' => now()->subHour(),
        ]);

        $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/booking-disputes/{$booking->uuid}/resolve", ['outcome' => 'favor_face', 'notes' => 'Annulation le jour du tournage.'])
            ->assertOk();

        $this->assertRevenue(bookings: 20000);
    }

    public function test_a_fully_refunded_absence_brings_nothing(): void
    {
        $this->makePaidBooking(['status' => BookingStatus::NoShow, 'settlement_due_at' => now()->subHour()]);

        $this->artisan('bookings:settle-disputes')->assertSuccessful();

        $this->assertSame(110000, (int) $this->producerUser->fresh()->balance);
        $this->assertRevenue(bookings: 0);
    }

    public function test_completed_bookings_keep_their_revenue_and_running_ones_count_nothing(): void
    {
        $this->makePaidBooking(['status' => BookingStatus::Completed]);
        $this->makePaidBooking();
        $this->makeReceivedDeal('product_booking');

        $this->assertRevenue(bookings: 20000);
    }

    // --- Missions UGC (#280) ---

    public function test_a_product_only_mission_counts_its_commission_until_it_is_refunded(): void
    {
        $mission = $this->makeReceivedDeal('product_mission')->mission;
        $this->assertRevenue(missions: 3000);

        app(UgcRefundService::class)->settleRefundForMission($mission, UgcRefundReason::MissionDeadlineExpired);

        $this->assertSame(3000, (int) $this->producerUser->fresh()->balance);
        $this->assertRevenue(missions: 0);
    }

    public function test_a_product_only_mission_waiting_for_its_payment_counts_nothing(): void
    {
        $this->makeReceivedDeal('product_mission')->mission->update(['status' => MissionStatus::PendingPayment, 'commission_paid_at' => null]);

        $this->assertRevenue(missions: 0);
    }

    public function test_only_the_paid_places_of_a_paid_mission_count(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $this->assertRevenue(missions: 8000);

        // Paiement commencé pour une deuxième Face, pas encore confirmé.
        $waiting = Candidature::factory()->create(['mission_id' => $deal->mission_id, 'status' => CandidatureStatus::Pending]);
        $entry = $this->startPlacePayment($waiting, faceReceives: 38000);
        $this->assertRevenue(missions: 8000);

        // Palier différent : 44 000 payés, 38 000 pour cette Face.
        app(MissionPaymentService::class)->markUgcMissionCandidaturePaid($entry, 'ref-2');
        $this->assertSame(CandidatureStatus::Accepted, $waiting->fresh()->status);
        $this->assertRevenue(missions: 14000);
    }

    public function test_a_place_closed_by_dispute_or_suspended_keeps_what_weact_keeps(): void
    {
        $this->decide($this->makeReceivedDeal('paid_mission'));
        $this->assertRevenue(missions: 8000);

        $this->suspendFace($this->makeReceivedDeal('paid_mission'));
        $this->assertRevenue(missions: 16000);
    }

    public function test_a_failed_place_payment_counts_nothing(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $waiting = Candidature::factory()->create(['mission_id' => $deal->mission_id, 'status' => CandidatureStatus::Pending]);

        app(MissionPaymentService::class)->markUgcMissionCandidatureFailed($this->startPlacePayment($waiting, faceReceives: 38000), 'declined');

        $this->assertRevenue(missions: 8000);
    }

    public function test_a_freed_place_keeps_what_weact_keeps(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');

        $this->assertTrue(app(MissionPaymentService::class)->unwindUgcCandidatureSlot($deal, PlaceClosedReason::ProducerReleased));

        $this->assertSame(36000, (int) $this->producerUser->fresh()->balance);
        $this->assertRevenue(missions: 8000);
    }

    public function test_a_place_paid_too_late_and_fully_refunded_brings_nothing(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $late = Candidature::factory()->create(['mission_id' => $deal->mission_id, 'status' => CandidatureStatus::Cancelled]);

        app(MissionPaymentService::class)->markUgcMissionCandidaturePaid($this->startPlacePayment($late, faceReceives: 36000), 'ref-late', 44000);

        $this->assertSame(44000, (int) $this->producerUser->fresh()->balance);
        $this->assertRevenue(missions: 8000);
    }

    /** Paiement d'une place commencé chez FedaPay, pas encore confirmé. */
    private function startPlacePayment(Candidature $candidature, int $faceReceives): MissionPaymentCandidature
    {
        return MissionPaymentCandidature::create([
            'mission_payment_id' => null,
            'candidature_id' => $candidature->id,
            'face_id' => $candidature->face_id,
            'montant_face_recoit' => $faceReceives,
            'escrow_status' => EscrowStatus::Pending,
            'fedapay_transaction_id' => '88'.$candidature->id,
        ]);
    }

    /**
     * Booking classique : payé 110 000, part de la Face 90 000, encore en séquestre.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function makePaidBooking(array $attributes = []): Booking
    {
        $booking = Booking::factory()->create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
            'status' => BookingStatus::Paid,
            'type_contenu' => 'Publicité',
            'date_debut' => now()->subDay(),
            'date_fin' => now()->subDay(),
            'tarif_base' => 100000,
            'montant_total_producteur' => 110000,
            'montant_face_recoit' => 90000,
            ...$attributes,
        ]);
        EscrowTransaction::factory()->create(['booking_id' => $booking->id, 'amount' => 90000, 'status' => 'locked']);

        return $booking;
    }
}
