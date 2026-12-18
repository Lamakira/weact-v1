<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Enums\BookingStatus;
use App\Enums\EscrowStatus;
use App\Enums\FinancialEventType;
use App\Enums\UgcRefundReason;
use App\Enums\UgcTunnelStatus;
use App\Enums\WalletCreditMotif;
use App\Mail\WalletCreditedMail;
use App\Models\Booking;
use App\Models\FinancialEvent;
use App\Models\Notification;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Account\AccountErasure;
use App\Services\PlatformRevenueService;
use App\Services\Ugc\UgcSuspensionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Décision 1 du PO (2026-12-17) : la Face d'un booking UGC payé et en cours supprime son compte. La
 * suppression clôt le booking et rend la commission au Producteur en crédit, quelle que soit la formule,
 * produit envoyé ou non. Un séquestre encore bloqué refuse toujours la suppression : sur un UGC payant,
 * seul le cas où la suspension l'a déjà rendu arrive jusqu'ici.
 */
class DeletedFaceUgcBookingClosureTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    /** Identifiant FedaPay de la commission : gardé après le paiement, comme en production (booking 98). */
    private const TRANSACTION = '4518702';

    private const PRODUCER_NOTICE = "Votre booking UGC « Coffret karité » est clos\u{00A0}: la Face a quitté WeAct. %s ont été crédités sur votre portefeuille WeAct.";

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Mail::fake();
        $this->freezeSecond();
        $this->setUpDisputeParties();
        Log::spy();
    }

    /**
     * Étape du deal, et revenu WeAct avant la suppression : la commission d'un produit seul n'est acquise
     * qu'une fois la Face suspendue (PlatformRevenueService).
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function productStages(): array
    {
        return [
            'produit reçu' => ['received', 0],
            'produit pas encore envoyé' => ['not_shipped', 0],
            'Face suspendue' => ['suspended', 3000],
        ];
    }

    #[DataProvider('productStages')]
    public function test_a_product_only_booking_is_closed_and_its_commission_given_back(string $stage, int $revenueBefore): void
    {
        $booking = $this->productOnlyBooking($stage);
        $faceEmail = $this->faceUser->email;
        $this->assertSame($revenueBefore, $this->revenue());

        $this->deleteAccountOf($this->faceUser);

        // Commission de 3 000 F rendue en crédit.
        $this->assertSame(3000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(3000, (int) WalletTransaction::query()->where('booking_id', $booking->id)->where('type', 'credit')->sole()->amount);
        $refund = FinancialEvent::query()->where('booking_id', $booking->id)->sole();
        $this->assertSame(FinancialEventType::Refund, $refund->type);
        $this->assertSame(3000, (int) $refund->amount);
        $this->assertSame(0, $this->revenue());

        $booking->refresh();
        $this->assertSame(BookingStatus::CancelledByFace, $booking->status);
        $this->assertSame(Booking::FACE_GONE_CLOSURE_REASON, $booking->cancellation_reason);
        $this->assertSame(UgcRefundReason::FaceAccountDeletedDuringDeal, $booking->commission_refund_reason);
        $this->assertSame('Compte de la Face supprimé, deal en cours', $booking->commission_refund_reason->label());
        $this->assertNotNull($booking->commission_refunded_at);

        // Le Producteur est prévenu, dans l'app et par e-mail ; rien au compte supprimé.
        $this->assertSame(['ugc_commission_refunded'], $this->typesSentTo($this->producerUser));
        $notice = Notification::query()->where('user_id', $this->producerUser->id)->sole();
        $this->assertSame(sprintf(self::PRODUCER_NOTICE, "3\u{202F}000\u{00A0}F\u{00A0}CFA"), $notice->data['message']);
        $this->assertStringNotContainsStringIgnoringCase('susp', (string) json_encode($notice->data));
        Mail::assertQueued(WalletCreditedMail::class, fn (WalletCreditedMail $mail) => $mail->amount === 3000
            && $mail->motif === WalletCreditMotif::UgcBookingClosedRefund
            && $mail->hasTo($this->producerUser->email));
        Mail::assertQueuedCount(1);
        $this->assertSame([], $this->typesSentTo($this->faceUser));
        Mail::assertNotQueued(WalletCreditedMail::class, fn (WalletCreditedMail $mail) => $mail->hasTo($faceEmail));
        $this->assertNoFailureWasSwallowed();
    }

    public function test_the_rest_of_the_deletion_is_unchanged(): void
    {
        $this->productOnlyBooking('received');
        $request = Booking::factory()->create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
            'status' => BookingStatus::Pending,
            'type_contenu' => 'Publicité',
            'date_debut' => now()->addMonth(),
            'date_fin' => now()->addMonth(),
            'tarif_base' => 20000,
            'montant_total_producteur' => 22000,
            'montant_face_recoit' => 18000,
        ]);

        $this->deleteAccountOf($this->faceUser);

        $this->assertTrue(User::isAnonymizedEmail((string) $this->faceUser->fresh()->email));
        $this->assertSame(BookingStatus::CancelledByFace, $request->fresh()->status);
        $this->assertSame(Booking::ACCOUNT_DELETED_REASON, $request->fresh()->cancellation_reason);
        $this->assertEqualsCanonicalizing(['booking_cancelled', 'ugc_commission_refunded'], $this->typesSentTo($this->producerUser));
        $this->assertSame([], $this->typesSentTo($this->faceUser));
        $this->assertNoFailureWasSwallowed();
    }

    /**
     * UGC payant (rémunération 40 000, payé 44 000, séquestre 36 000, commission 8 000) : la suspension a
     * rendu les 36 000, la suppression rend les 8 000 de commission.
     */
    public function test_a_paid_booking_whose_escrow_was_given_back_gets_its_commission_back(): void
    {
        $booking = $this->makeReceivedDeal('paid_booking', ['recu_le' => now()->subDays(30)]);
        $booking->update(['fedapay_transaction_id' => self::TRANSACTION]);
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(UgcTunnelStatus::Suspended, $booking->shipment()->first()->tunnel_status);
        $this->assertSame(36000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(8000, $this->revenue());
        Notification::query()->delete();
        Mail::fake();

        $this->deleteAccountOf($this->faceUser);

        $this->assertSame(44000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, $this->revenue());
        $this->assertSame([36000, 8000], FinancialEvent::query()->where('booking_id', $booking->id)
            ->where('type', FinancialEventType::Refund->value)->orderBy('id')->pluck('amount')->map(fn ($a) => (int) $a)->all());
        $this->assertSame(EscrowStatus::Refunded->value, $booking->escrowTransaction()->first()->status);
        $booking->refresh();
        $this->assertSame(BookingStatus::CancelledByFace, $booking->status);
        $this->assertSame(UgcRefundReason::FaceAccountDeletedDuringDeal, $booking->commission_refund_reason);

        $notice = Notification::query()->where('user_id', $this->producerUser->id)->sole();
        $this->assertSame(sprintf(self::PRODUCER_NOTICE, "8\u{202F}000\u{00A0}F\u{00A0}CFA"), $notice->data['message']);
        Mail::assertQueued(WalletCreditedMail::class, fn (WalletCreditedMail $mail) => $mail->amount === 8000
            && $mail->motif === WalletCreditMotif::UgcBookingClosedRefund);
        $this->assertSame([], $this->typesSentTo($this->faceUser));
        $this->assertNoFailureWasSwallowed();
    }

    /** Séquestre encore bloqué : la suppression reste refusée, rien ne bouge. */
    public function test_a_face_holding_an_escrow_still_cannot_delete_its_account(): void
    {
        $booking = $this->makeReceivedDeal('paid_booking');
        $booking->update(['fedapay_transaction_id' => self::TRANSACTION]);

        $this->requestDeletionOf($this->faceUser)->assertConflict()->assertJsonPath('error.code', 'ACCOUNT_DELETION_BLOCKED');

        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertSame(EscrowStatus::Locked->value, $booking->escrowTransaction()->first()->status);
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
    }

    /** Pour le Producteur du même booking, rien ne change : sa suppression reste refusée. */
    public function test_the_producer_of_a_paid_booking_still_cannot_delete_its_account(): void
    {
        $booking = $this->productOnlyBooking('received');

        $this->requestDeletionOf($this->producerUser)->assertConflict()->assertJsonPath('error.code', 'ACCOUNT_DELETION_BLOCKED');

        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertNull($booking->fresh()->commission_refunded_at);
    }

    /** Litige ouvert : la suppression ne clôt pas, l'admin tranche. */
    public function test_a_booking_with_an_open_dispute_is_left_to_the_admin(): void
    {
        $booking = $this->productOnlyBooking('received');
        $this->makeDispute($booking);

        $this->deleteAccountOf($this->faceUser);

        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertNull($booking->fresh()->commission_refunded_at);
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, WalletTransaction::query()->count());
    }

    /** Booking clos par la suppression, produit reçu : au délai dépassé, rien ne repart (pas de rappel, de retard ni de suspension). */
    public function test_a_closed_booking_gets_no_reminder_nor_suspension(): void
    {
        $booking = $this->productOnlyBooking('received');
        $this->deleteAccountOf($this->faceUser);
        $money = $this->money();

        foreach ([3, 2, 1, 2] as $days) {
            $this->travel($days)->days();
            $this->artisan('ugc:process-deadlines')->assertSuccessful();
        }

        $shipment = $booking->shipment()->first();
        $this->assertSame(UgcTunnelStatus::Received, $shipment->tunnel_status);
        $this->assertSame(0, (int) $shipment->last_notified_threshold);
        $this->assertSame(0, UgcSuspension::query()->count());
        $this->assertSame(['ugc_commission_refunded'], $this->typesSentTo($this->producerUser));
        $this->assertSame([], $this->typesSentTo($this->faceUser));
        $this->assertSame($money, $this->money());
    }

    /** Envoi lu par le cron avant la clôture : la suspension relit le booking sous verrou et ne fait rien. */
    public function test_a_suspension_racing_the_closure_does_nothing(): void
    {
        $booking = $this->makeReceivedDeal('product_booking', ['recu_le' => now()->subDays(8)]);
        $booking->update(['fedapay_transaction_id' => self::TRANSACTION]);
        $stale = $booking->shipment()->first();
        $this->deleteAccountOf($this->faceUser);

        app(UgcSuspensionService::class)->suspendForOverdueShipment($stale);

        $this->assertSame(UgcTunnelStatus::Received, $booking->shipment()->first()->tunnel_status);
        $this->assertSame(0, UgcSuspension::query()->count());
        $this->assertSame(['ugc_commission_refunded'], $this->typesSentTo($this->producerUser));
        $this->assertNoFailureWasSwallowed();
    }

    /** Face suspendue puis partie : la levée et la fin de la fenêtre de reprise ne font rien repartir. */
    public function test_the_suspension_sweep_leaves_a_closed_booking_alone(): void
    {
        $booking = $this->productOnlyBooking('suspended');
        $this->deleteAccountOf($this->faceUser);
        $money = $this->money();

        foreach ([7, 1, 1] as $days) {
            $this->travel($days)->days();
            $this->artisan('ugc:enforce-suspensions')->assertSuccessful();
            $this->artisan('ugc:process-deadlines')->assertSuccessful();
        }

        $this->assertSame(BookingStatus::CancelledByFace, $booking->fresh()->status);
        $this->assertSame(UgcRefundReason::FaceAccountDeletedDuringDeal, $booking->fresh()->commission_refund_reason);
        $this->assertSame(UgcTunnelStatus::Suspended, $booking->shipment()->first()->tunnel_status);
        $this->assertSame(['ugc_commission_refunded'], $this->typesSentTo($this->producerUser));
        $this->assertSame($money, $this->money());
        $this->assertNoFailureWasSwallowed();
    }

    public function test_resuming_the_deletion_gives_nothing_more(): void
    {
        $this->productOnlyBooking('received');
        $this->deleteAccountOf($this->faceUser);
        $money = $this->money();

        app(AccountErasure::class)->resume($this->face->fresh());

        $this->assertSame($money, $this->money());
        $this->assertSame(1, Notification::query()->where('user_id', $this->producerUser->id)->count());
        Mail::assertQueuedCount(1);
    }

    /**
     * Commission payée, Face pas encore acceptée : la suppression laisse la demande, et la fin de la
     * fenêtre d'acceptation (7 jours) rend la commission comme pour toute demande sans réponse.
     */
    public function test_a_request_paid_but_not_accepted_is_given_back_when_the_acceptance_window_ends(): void
    {
        $booking = Booking::create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
            'status' => BookingStatus::CommissionPaid,
            'type_contenu' => 'UGC',
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret karité',
            'valeur_produit' => 60000,
            'nombre_videos' => 2,
            'commission_ugc' => 3000,
            'commission_paid_at' => now(),
            'fedapay_transaction_id' => self::TRANSACTION,
            'tarif_base' => 0,
            'montant_total_producteur' => 3000,
            'montant_face_recoit' => 0,
        ]);

        $this->deleteAccountOf($this->faceUser);
        $this->assertSame(BookingStatus::CommissionPaid, $booking->fresh()->status);

        $this->travel(7)->days();
        $this->travel(1)->seconds();
        $this->artisan('ugc:expire-unaccepted-deals')->assertSuccessful();

        $booking->refresh();
        $this->assertSame(BookingStatus::Expired, $booking->status);
        $this->assertSame(UgcRefundReason::AcceptanceWindowExpired, $booking->commission_refund_reason);
        $this->assertSame(3000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame([], $this->typesSentTo($this->faceUser));
    }

    // ---------------------------------------------------------------- Aides

    /** Booking produit seul accepté, commission de 3 000 F payée par FedaPay. */
    private function productOnlyBooking(string $stage): Booking
    {
        $booking = $this->makeReceivedDeal('product_booking', $stage === 'suspended' ? ['recu_le' => now()->subDays(30)] : []);
        $this->assertInstanceOf(Booking::class, $booking);
        $booking->update(['fedapay_transaction_id' => self::TRANSACTION]);
        if ($stage === 'not_shipped') {
            $booking->shipment()->delete();
        }
        if ($stage === 'suspended') {
            $this->artisan('ugc:process-deadlines')->assertSuccessful();
            $this->assertSame(UgcTunnelStatus::Suspended, $booking->shipment()->first()->tunnel_status);
            Notification::query()->delete();
            Mail::fake();
        }

        return $booking->fresh();
    }

    private function requestDeletionOf(User $user): TestResponse
    {
        return $this->actingAs($user)->deleteJson('/api/v1/user/account', ['password' => 'password']);
    }

    private function deleteAccountOf(User $user): void
    {
        $this->requestDeletionOf($user)->assertOk();
    }

    /** @return list<string> */
    private function typesSentTo(User $user): array
    {
        return Notification::query()->where('user_id', $user->id)->pluck('type')->all();
    }

    private function revenue(): int
    {
        return app(PlatformRevenueService::class)->fromBookings();
    }

    /** Le nettoyage avale ses erreurs : un échec ne se verrait que là. */
    private function assertNoFailureWasSwallowed(): void
    {
        Log::shouldNotHaveReceived('critical');
    }

    /** @return array<string, mixed> */
    private function money(): array
    {
        return [
            'soldes' => User::query()->orderBy('id')->pluck('balance', 'id')->all(),
            'mouvements' => WalletTransaction::query()->count(),
            'journal' => FinancialEvent::query()->count(),
            'statuts' => Booking::query()->orderBy('id')->pluck('status', 'id')->map(fn (BookingStatus $s) => $s->value)->all(),
            'revenu' => $this->revenue(),
        ];
    }
}
