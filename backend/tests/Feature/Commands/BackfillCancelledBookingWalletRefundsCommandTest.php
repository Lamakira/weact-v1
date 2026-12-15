<?php

declare(strict_types=1);

namespace Tests\Feature\Commands;

use App\Enums\EscrowStatus;
use App\Enums\FinancialEventType;
use App\Models\Booking;
use App\Models\EscrowTransaction;
use App\Models\Face;
use App\Models\Producer;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BackfillCancelledBookingWalletRefundsCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $producerUser;

    private User $faceUser;

    protected function setUp(): void
    {
        parent::setUp();

        $producer = Producer::factory()->create();
        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $producer->id,
            'balance' => 0,
        ]);

        $face = Face::factory()->create();
        $this->faceUser = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
    }

    public function test_command_backfills_missing_wallet_refund_for_cancelled_paid_booking(): void
    {
        $booking = Booking::factory()->cancelledByProducer()->withFedapayTransaction()->create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
        ]);

        EscrowTransaction::factory()->create([
            'booking_id' => $booking->id,
            'amount' => $booking->montant_face_recoit,
            'status' => EscrowStatus::Locked->value,
        ]);

        $expectedRefund = (int) round($booking->montant_total_producteur * 0.90);

        $this->artisan('bookings:backfill-cancelled-wallet-refunds', [
            '--booking-id' => $booking->id,
        ])->assertSuccessful();

        $this->producerUser->refresh();
        $this->assertSame($expectedRefund, $this->producerUser->balance);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $this->producerUser->id,
            'booking_id' => $booking->id,
            'type' => 'credit',
            'amount' => $expectedRefund,
            'description' => 'Booking : rattrapage remboursement annulation',
        ]);

        $this->assertDatabaseHas('escrow_transactions', [
            'booking_id' => $booking->id,
            'status' => EscrowStatus::Refunded->value,
        ]);

        $this->assertDatabaseHas('financial_events', [
            'booking_id' => $booking->id,
            'type' => FinancialEventType::Refund->value,
            'amount' => $expectedRefund,
            'status' => 'completed',
            'idempotency_key' => "backfill-refund-booking-{$booking->id}",
        ]);
    }

    public function test_command_is_idempotent_when_run_twice(): void
    {
        $booking = Booking::factory()->cancelledByFace()->withFedapayTransaction()->create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
        ]);

        EscrowTransaction::factory()->create([
            'booking_id' => $booking->id,
            'amount' => $booking->montant_face_recoit,
            'status' => EscrowStatus::Locked->value,
        ]);

        $expectedRefund = (int) round($booking->montant_total_producteur * 0.90);

        $this->artisan('bookings:backfill-cancelled-wallet-refunds', [
            '--booking-id' => $booking->id,
        ])->assertSuccessful();

        $this->artisan('bookings:backfill-cancelled-wallet-refunds', [
            '--booking-id' => $booking->id,
        ])->assertSuccessful();

        $this->producerUser->refresh();
        $this->assertSame($expectedRefund, $this->producerUser->balance);

        $this->assertSame(
            1,
            WalletTransaction::query()
                ->where('user_id', $this->producerUser->id)
                ->where('booking_id', $booking->id)
                ->where('type', 'credit')
                ->count()
        );
    }

    /**
     * UGC payant clos par litige : 16 500 payés, 14 250 rendus, WeAct garde 2 250. Le rattrapage vise
     * 90 % de 16 500 = 14 850 et rendrait donc 600 de trop.
     */
    public function test_command_never_completes_the_refund_of_a_ugc_booking(): void
    {
        $ugc = Booking::factory()->cancelledByFace()->withFedapayTransaction()->create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
            'type_contenu' => 'UGC',
            'type_compensation' => 'hybrid',
            'montant_face_recoit' => 14250,
            'montant_total_producteur' => 16500,
        ]);
        EscrowTransaction::factory()->create([
            'booking_id' => $ugc->id,
            'amount' => 14250,
            'status' => EscrowStatus::Refunded->value,
        ]);
        app(WalletService::class)->credit($this->producerUser->id, 14250, $ugc, 'Remboursement après litige');

        foreach ([['--booking-id' => $ugc->id], []] as $options) {
            $this->artisan('bookings:backfill-cancelled-wallet-refunds', $options)->assertSuccessful();

            $this->assertSame(14250, $this->producerUser->fresh()->balance);
            $this->assertSame(1, WalletTransaction::where('booking_id', $ugc->id)->count());
        }
    }

    public function test_command_still_completes_other_bookings_when_a_ugc_booking_is_cancelled_too(): void
    {
        $amounts = ['montant_face_recoit' => 18000, 'montant_total_producteur' => 22000];
        $parties = ['face_id' => $this->faceUser->id, 'producer_id' => $this->producerUser->id];
        $ugc = Booking::factory()->cancelledByFace()->withFedapayTransaction()->create([...$parties, ...$amounts, 'type_contenu' => 'UGC']);
        $cash = Booking::factory()->cancelledByFace()->withFedapayTransaction()->create([...$parties, ...$amounts, 'type_contenu' => 'Publicité']);
        foreach ([$ugc, $cash] as $booking) {
            EscrowTransaction::factory()->create([
                'booking_id' => $booking->id,
                'amount' => 18000,
                'status' => EscrowStatus::Locked->value,
            ]);
        }

        $this->artisan('bookings:backfill-cancelled-wallet-refunds')->assertSuccessful();

        // 90 % de 22 000, une seule fois.
        $this->assertSame(19800, $this->producerUser->fresh()->balance);
        $this->assertSame(0, WalletTransaction::where('booking_id', $ugc->id)->count());
        $this->assertDatabaseHas('escrow_transactions', ['booking_id' => $ugc->id, 'status' => EscrowStatus::Locked->value]);
    }
}
