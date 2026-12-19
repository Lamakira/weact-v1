<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\FinancialEventType;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcRefundReason;
use App\Models\Booking;
use App\Models\FinancialEvent;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * La Face d'un booking UGC supprime son compte pendant un litige ouvert (#312) : la suppression laisse le
 * booking à l'admin. Quand sa décision laisse le deal continuer, le booking est clos dans la même
 * transaction, comme à la suppression : commission de 3 000 F CFA rendue en crédit, une seule fois.
 */
class UgcDisputeContinuesAfterFaceDeletionTest extends TestCase
{
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Mail::fake();
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
    }

    /**
     * @return array<string, array{0: UgcDisputeType}>
     */
    public static function disputeTypes(): array
    {
        return [
            'réception contestée' => [UgcDisputeType::ReceptionContested],
            'produit non reçu' => [UgcDisputeType::ProductNotReceived],
            'produit abîmé' => [UgcDisputeType::ProductDamaged],
        ];
    }

    #[DataProvider('disputeTypes')]
    public function test_a_decision_that_lets_the_deal_continue_closes_the_booking_of_the_deleted_face(UgcDisputeType $type): void
    {
        $booking = $type === UgcDisputeType::ProductNotReceived
            ? $this->makeShippedDeal('product_booking')
            : $this->makeReceivedDeal('product_booking');
        $this->assertInstanceOf(Booking::class, $booking);
        $booking->update(['fedapay_transaction_id' => '4518702']);
        $dispute = $this->makeDispute($booking, $type);

        $this->actingAs($this->faceUser)->deleteJson('/api/v1/user/account', ['password' => 'password'])->assertOk();
        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertSame(0, WalletTransaction::query()->count());

        $listed = collect($this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')->assertOk()->json('data'))
            ->firstWhere('id', $dispute->uuid);
        // Le choix qui laisserait continuer : il s'annonce maintenant comme une clôture, avec son montant (point 32).
        $continues = collect($listed['options'])->firstWhere('outcome', $type->closesInFavorOfFace() ? 'favor_producer' : 'favor_face');
        $this->assertTrue($continues['closes_deal']);
        $this->assertSame(3000, $continues['refund_amount']);
        $this->resolve($dispute, $continues['refund_amount'], $continues['outcome'])->assertOk();

        $this->assertSame(UgcDisputeStatus::Resolved, $dispute->fresh()->status);
        $fresh = $booking->fresh();
        $this->assertSame(BookingStatus::CancelledByFace, $fresh->status);
        $this->assertSame(Booking::FACE_GONE_CLOSURE_REASON, $fresh->cancellation_reason);
        $this->assertSame(UgcRefundReason::FaceAccountDeletedDuringDeal, $fresh->commission_refund_reason);
        $this->assertSame(3000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame([3000], WalletTransaction::query()->where('booking_id', $booking->id)->where('type', 'credit')->pluck('amount')->map(fn ($a) => (int) $a)->all());
        $this->assertSame(3000, (int) FinancialEvent::query()->where('booking_id', $booking->id)->where('type', FinancialEventType::Refund->value)->sole()->amount);

        // Une décision rejouée ne rend rien de plus.
        $this->resolve($dispute, $continues['refund_amount'], $continues['outcome']);
        $this->assertSame(3000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(1, WalletTransaction::query()->where('booking_id', $booking->id)->count());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function producerDisputes(): array
    {
        return [
            'réception contestée' => ['reception'],
            'fausse confirmation de passage' => ['false_visit'],
        ];
    }

    /** Le Producteur retire son litige : le deal continuerait sans Face, il est clos dans la même transaction. */
    #[DataProvider('producerDisputes')]
    public function test_a_withdrawal_by_the_producer_closes_the_booking_of_the_deleted_face(string $kind): void
    {
        [$booking, $type] = $kind === 'reception'
            ? [$this->makeReceivedDeal('product_booking'), UgcDisputeType::ReceptionContested]
            : [$this->makeVisitedPrestation('prestation_only'), UgcDisputeType::FalseVisitConfirmation];
        $this->assertInstanceOf(Booking::class, $booking);
        $booking->update(['fedapay_transaction_id' => '4518702']);
        $dispute = $this->makeDispute($booking, $type);

        $this->actingAs($this->faceUser)->deleteJson('/api/v1/user/account', ['password' => 'password'])->assertOk();
        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw")->assertOk();

        $this->assertSame(UgcDisputeStatus::Withdrawn, $dispute->fresh()->status);
        $fresh = $booking->fresh();
        $this->assertSame(BookingStatus::CancelledByFace, $fresh->status);
        $this->assertSame(Booking::FACE_GONE_CLOSURE_REASON, $fresh->cancellation_reason);
        $this->assertSame(UgcRefundReason::FaceAccountDeletedDuringDeal, $fresh->commission_refund_reason);
        $this->assertSame(3000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame([3000], WalletTransaction::query()->where('booking_id', $booking->id)->where('type', 'credit')->pluck('amount')->map(fn ($a) => (int) $a)->all());
        $this->assertSame(3000, (int) FinancialEvent::query()->where('booking_id', $booking->id)->where('type', FinancialEventType::Refund->value)->sole()->amount);

        // Un retrait rejoué ne rend rien de plus.
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw");
        $this->assertSame(3000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(1, WalletTransaction::query()->where('booking_id', $booking->id)->count());
    }

    /** Un litige ouvert par la Face reste à l'admin : son compte supprimé, sa connexion ne vaut plus rien. */
    public function test_a_face_whose_account_is_deleted_can_no_longer_withdraw_her_dispute(): void
    {
        $booking = $this->makeReceivedDeal('product_booking');
        $this->assertInstanceOf(Booking::class, $booking);
        $dispute = $this->makeDispute($booking, UgcDisputeType::ProductDamaged);
        $token = $this->faceUser->createToken('app')->plainTextToken;

        $this->withToken($token)->deleteJson('/api/v1/user/account', ['password' => 'password'])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson("/api/v1/face/disputes/{$dispute->uuid}/withdraw")->assertUnauthorized();

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertSame(0, WalletTransaction::query()->count());
    }
}
