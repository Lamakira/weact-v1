<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\FaceSubscriptionStatus;
use App\Enums\MissionPaymentStatus;
use App\Enums\MissionStatus;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\FedapayWebhookEvent;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\MissionPayment;
use App\Models\MissionPaymentCandidature;
use App\Models\Notification;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Account\DeletedAccountCleanup;
use App\Services\FaceSubscriptionPaymentService;
use App\Services\FedapayService;
use App\Services\MissionPaymentService;
use App\Services\PlatformRevenueService;
use Carbon\CarbonInterface;
use FedaPay\Transaction;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\Feature\Ugc\Concerns\BuildsDeletableUgcMissions;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DispatchesFedapayWebhooks;
use Tests\TestCase;

/**
 * Ce qu'une suppression de compte laisse derrière elle : candidatures et bookings pas encore payés,
 * missions du Producteur, et argent payé autour de la suppression.
 */
class DeletedAccountLeftoversTest extends TestCase
{
    use BuildsDeletableUgcMissions;
    use BuildsUgcDisputes;
    use DispatchesFedapayWebhooks;
    use RefreshDatabase;

    private const TRANSACTION = 7001;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        $this->freezeSecond();
        $this->setUpDisputeParties();
        Log::spy();
    }

    // ---------------------------------------------------------------- Candidatures

    public function test_deleting_a_face_withdraws_its_pending_candidatures_and_tells_the_producers(): void
    {
        $classic = $this->candidature($this->classicMission());
        $ugc = $this->candidature($this->makeProductOnlyMission($this->makeProducerUser()));
        $rejected = $this->candidature($this->classicMission(), ['status' => CandidatureStatus::Rejected]);
        $ofAnotherFace = $this->candidature($classic->mission, ['face_id' => Face::factory()]);

        $this->deleteAccountOf($this->faceUser);

        $this->assertSame(CandidatureStatus::Cancelled, $classic->fresh()->status);
        $this->assertSame(CandidatureStatus::Cancelled, $ugc->fresh()->status);
        $this->assertSame(CandidatureStatus::Rejected, $rejected->fresh()->status);
        $this->assertSame(CandidatureStatus::Pending, $ofAnotherFace->fresh()->status);

        $notices = Notification::query()->where('type', 'candidature_withdrawn_unavailable')->get();
        $this->assertEqualsCanonicalizing(
            [$this->producerUser->id, $ugc->mission->producer->user->id],
            $notices->pluck('user_id')->all(),
        );
        $this->assertStringNotContainsStringIgnoringCase('supprim', (string) json_encode($notices->pluck('data'), JSON_UNESCAPED_UNICODE));
    }

    /** Filet : une candidature restée en attente malgré le retrait. */
    public function test_a_place_cannot_be_given_to_a_deleted_face(): void
    {
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $this->face->id]);
        $product = $this->candidature($this->makeProductOnlyMission($this->producerUser));
        $hybrid = $this->candidature($this->makeHybridMission($this->producerUser));
        $classic = $this->candidature($this->classicMission());
        $this->deleteAccountOf($this->faceUser);
        Candidature::query()->update(['status' => CandidatureStatus::Pending]);
        $this->mock(FedapayService::class)->shouldNotReceive('initiatePaymentForUgcMissionCandidature', 'initiatePaymentForMission');

        $this->actingAs($this->producerUser);
        $this->postJson("/api/v1/producer/candidatures/{$product->uuid}/accept")->assertUnprocessable();
        $this->postJson("/api/v1/producer/candidatures/{$hybrid->uuid}/accept")->assertUnprocessable();
        $this->postJson("/api/v1/producer/missions/{$classic->mission->uuid}/confirm-selection", ['candidature_ids' => [$classic->uuid]])
            ->assertUnprocessable();

        $this->assertSame(0, MissionPayment::query()->count() + MissionPaymentCandidature::query()->count());
        $this->assertSame(MissionStatus::Published, $classic->mission->fresh()->status);
    }

    /** Un compte désactivé par l'admin peut revenir : rien ne change pour lui. */
    public function test_a_face_deactivated_by_the_admin_can_still_be_accepted(): void
    {
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $this->face->id]);
        $candidature = $this->candidature($this->makeProductOnlyMission($this->producerUser));
        $this->faceUser->update(['is_active' => false]);

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$candidature->uuid}/accept")->assertOk();
    }

    public function test_a_face_cannot_delete_its_account_while_a_selection_with_it_awaits_payment(): void
    {
        [, $payment] = $this->pendingSelection(self::TRANSACTION);

        $this->assertDeletionRefused($this->faceUser, 'sélection');

        $payment->entries()->delete();
        $payment->delete();
        $this->deleteAccountOf($this->faceUser);
    }

    public function test_an_abandoned_place_payment_is_detached_and_a_late_approval_goes_back_to_the_active_producer(): void
    {
        $candidature = $this->candidature($this->makeHybridMission($this->producerUser));
        $this->placePayment($candidature);
        $this->fedapayReports('pending', now()->subHours(25));

        $this->deleteAccountOf($this->faceUser);

        $this->assertSame(CandidatureStatus::Cancelled, $candidature->fresh()->status);
        $this->assertSame(0, MissionPaymentCandidature::query()->count());
        $this->assertSame(['candidature_withdrawn_unavailable'], $this->typesSentTo($this->producerUser));

        $this->approve(16500);
        $this->assertSame(16500, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(CandidatureStatus::Cancelled, $candidature->fresh()->status);
    }

    // ---------------------------------------------------------------- Bookings

    /** @return array<string, array{0: string, 1: string}> */
    public static function unpaidBookings(): array
    {
        $cases = [];
        foreach (['Face' => 'face', 'Producteur' => 'producer'] as $label => $leaver) {
            $cases["{$label}, demande classique"] = [$leaver, 'pending'];
            $cases["{$label}, booking accepté pas payé"] = [$leaver, 'accepted'];
            $cases["{$label}, demande UGC"] = [$leaver, 'ugc'];
        }

        return $cases;
    }

    #[DataProvider('unpaidBookings')]
    public function test_deleting_an_account_cancels_its_unpaid_bookings_and_tells_the_other_party(string $leaver, string $form): void
    {
        $booking = $this->unpaidBooking($form);
        [$gone, $stays] = $leaver === 'face' ? [$this->faceUser, $this->producerUser] : [$this->producerUser, $this->faceUser];
        $penalty = (float) $this->face->fresh()->rating_penalty;

        $this->deleteAccountOf($gone);

        $this->assertSame(
            $leaver === 'face' ? BookingStatus::CancelledByFace : BookingStatus::CancelledByProducer,
            $booking->fresh()->status,
        );
        $this->assertSame($penalty, (float) $this->face->fresh()->rating_penalty);
        $this->assertSame([], $this->typesSentTo($gone));
        $this->assertSame(['booking_cancelled'], $this->typesSentTo($stays));
        $this->assertStringContainsString('a supprimé son compte', (string) $this->noticeFor($stays)->data['message']);

        [$email] = $this->emails();
        $this->assertSame([$stays->email], array_map(fn (Address $to): string => $to->getAddress(), $email->getTo()));
        $this->assertStringContainsString('a supprimé son compte', (string) $email->getHtmlBody());
        $this->assertStringNotContainsString('90%', (string) $email->getHtmlBody());
        $this->assertCount(1, $this->emails());
    }

    public function test_deleting_an_account_leaves_finished_bookings_alone(): void
    {
        $statuses = [BookingStatus::Completed, BookingStatus::Refused, BookingStatus::Expired, BookingStatus::CancelledByProducer];
        $bookings = array_map(fn (BookingStatus $status): Booking => $this->booking($status), $statuses);

        $this->deleteAccountOf($this->faceUser);

        $this->assertSame($statuses, array_map(fn (Booking $booking): BookingStatus => $booking->fresh()->status, $bookings));
    }

    /** Filet : un booking resté ouvert malgré l'annulation. */
    public function test_a_booking_left_open_with_a_deleted_face_cannot_be_paid(): void
    {
        $accepted = $this->unpaidBooking('accepted');
        $ugc = $this->unpaidBooking('ugc');
        $this->deleteAccountOf($this->faceUser);
        $accepted->fresh()->update(['status' => BookingStatus::Accepted]);
        $ugc->fresh()->update(['status' => BookingStatus::Pending]);
        $this->mock(FedapayService::class)->shouldNotReceive('initiatePayment', 'initiatePaymentForUgcBooking');

        $this->actingAs($this->producerUser);
        $this->postJson("/api/v1/bookings/{$accepted->uuid}/pay")->assertUnprocessable();
        $this->postJson("/api/v1/bookings/{$ugc->uuid}/pay-commission")->assertUnprocessable();
    }

    public function test_a_booking_left_open_with_a_deleted_producer_cannot_be_accepted(): void
    {
        $booking = $this->unpaidBooking('pending');
        $this->deleteAccountOf($this->producerUser);
        $booking->fresh()->update(['status' => BookingStatus::Pending]);

        $this->actingAs($this->faceUser)->postJson("/api/v1/bookings/{$booking->uuid}/accept")->assertUnprocessable();
        $this->assertSame(BookingStatus::Pending, $booking->fresh()->status);
    }

    /** Le Producteur actif qui a payé une demande UGC annulée par le départ de la Face retrouve son argent. */
    public function test_a_late_commission_on_a_request_cancelled_by_the_face_leaving_goes_back_to_the_active_producer(): void
    {
        $booking = $this->unpaidBooking('ugc', ['fedapay_transaction_id' => self::TRANSACTION]);
        $this->fedapayReports('pending', now()->subHours(25));
        $this->deleteAccountOf($this->faceUser);

        $this->approve(2500);
        $this->approve(2500);

        $this->assertSame(2500, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(BookingStatus::CancelledByFace, $booking->fresh()->status);
        $this->assertNotNull($booking->fresh()->commission_refunded_at);
    }

    // ---------------------------------------------------------------- Paiement ouvert

    /** @return array<string, array{0: string, 1: string}> */
    public static function openPayments(): array
    {
        return [
            'Producteur, commission d\'un booking UGC' => ['producer', 'ugcBookingPayment'],
            'Face, commission d\'un booking UGC' => ['face', 'ugcBookingPayment'],
            'Producteur, commission d\'une mission UGC' => ['producer', 'ugcMissionPayment'],
            'Producteur, place d\'une mission UGC payante' => ['producer', 'ugcPlacePayment'],
            'Face, place d\'une mission UGC payante' => ['face', 'ugcPlacePayment'],
            'Producteur, booking expiré pendant le paiement' => ['producer', 'expiredBookingPayment'],
            'Producteur, demande UGC expirée pendant le paiement' => ['producer', 'expiredUgcBookingPayment'],
            'Producteur, sélection annulée pendant le paiement' => ['producer', 'detachedSelectionPayment'],
            'Face, abonnement' => ['face', 'subscriptionPayment'],
            'Face, abonnement annulé pendant le paiement' => ['face', 'cancelledSubscriptionPayment'],
        ];
    }

    #[DataProvider('openPayments')]
    public function test_an_account_cannot_be_deleted_while_a_payment_is_open(string $party, string $payment): void
    {
        $user = $party === 'face' ? $this->faceUser : $this->producerUser;
        $this->{$payment}();

        $this->fedapayReports('pending', now()->subHours(23));
        $this->assertDeletionRefused($user, 'paiement est ouvert');

        // Payé, pas encore enregistré chez nous : même ancien, l'argent est là.
        $this->fedapayReports('approved', now()->subHours(30));
        $this->assertDeletionRefused($user, 'paiement vient d');

        $this->mock(FedapayService::class)->shouldReceive('retrieveTransaction')->andThrow(new \RuntimeException('FedaPay injoignable'));
        $this->assertDeletionRefused($user, 'vérifier');
    }

    #[DataProvider('openPayments')]
    public function test_an_abandoned_payment_blocks_for_24_hours_at_most(string $party, string $payment): void
    {
        $this->{$payment}();
        $this->fedapayReports('pending', now()->subHours(24));

        $this->deleteAccountOf($party === 'face' ? $this->faceUser : $this->producerUser);
    }

    #[DataProvider('openPayments')]
    public function test_a_failed_payment_does_not_block_the_deletion(string $party, string $payment): void
    {
        $this->{$payment}();
        $this->fedapayReports('declined', now()->subMinutes(5));

        $this->deleteAccountOf($party === 'face' ? $this->faceUser : $this->producerUser);
    }

    /** FedaPay ne rend plus une vieille transaction : le compte ne reste pas bloqué sans fin. */
    public function test_an_old_payment_fedapay_cannot_read_does_not_block_the_deletion(): void
    {
        $this->ugcMissionPayment();
        $this->travel(25)->hours();
        $this->mock(FedapayService::class)->shouldReceive('retrieveTransaction')->andThrow(new \RuntimeException('404'));

        $this->deleteAccountOf($this->producerUser);
    }

    /** Argent déjà rendu pour une sélection annulée : plus rien n'est en attente. */
    public function test_a_detached_payment_already_credited_does_not_block_the_deletion(): void
    {
        $this->detachedSelectionPayment();
        $this->approve(22000);
        $this->producerUser->fresh()->forceFill(['balance' => 0])->save();
        $this->fedapayReports('approved', now()->subHour());

        $this->deleteAccountOf($this->producerUser->fresh());
    }

    public function test_a_subscription_paid_after_the_face_left_is_not_activated_and_alerts_the_admin_once(): void
    {
        $this->subscriptionPayment();
        $this->fedapayReports('pending', now()->subHours(25));
        $this->deleteAccountOf($this->faceUser);

        $this->approve(25000);
        $this->approve(25000);

        $subscription = FaceSubscription::query()->sole();
        $this->assertSame(FaceSubscriptionStatus::Failed, $subscription->status);
        $this->assertNull($subscription->paid_amount);
        Log::shouldHaveReceived('critical')->once();
    }

    public function test_the_admin_is_refused_like_the_user_while_a_payment_is_open(): void
    {
        $this->ugcMissionPayment();
        $this->fedapayReports('pending', now()->subHour());

        $this->withToken(Admin::factory()->create()->createToken('admin-token', ['2fa'])->plainTextToken)
            ->deleteJson("/api/v1/admin/producers/{$this->producer->uuid}")
            ->assertConflict()
            ->assertJsonPath('error.code', 'ACCOUNT_DELETION_BLOCKED');
    }

    // ---------------------------------------------------------------- Argent arrivé après la suppression

    /** @return array<string, array{0: string, 1: int}> */
    public static function latePayments(): array
    {
        return [
            'commission d\'un booking UGC' => ['ugcBookingPayment', 2500],
            'commission d\'une demande UGC expirée' => ['expiredUgcBookingPayment', 2500],
            'booking classique expiré' => ['expiredBookingPayment', 22000],
            'booking classique annulé' => ['cancelledBookingPayment', 22000],
            'commission d\'une mission UGC' => ['ugcMissionPayment', 5000],
            'place d\'une mission UGC payante' => ['ugcPlacePayment', 16500],
            'sélection annulée pendant le paiement' => ['detachedSelectionPayment', 22000],
        ];
    }

    #[DataProvider('latePayments')]
    public function test_money_paid_after_the_producer_left_opens_nothing_and_waits_for_a_manual_refund(string $payment, int $amount): void
    {
        $this->{$payment}();
        $this->fedapayReports('pending', now()->subHours(25));
        $this->deleteAccountOf($this->producerUser);
        $revenue = $this->revenue();

        $this->approve($amount);
        $this->approve($amount);

        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(0, Mission::query()->where('status', MissionStatus::Published)->count());
        $this->assertNothingOpened();
        $this->assertSame($revenue, $this->revenue());

        $due = FinancialEvent::query()->where('status', 'manual_refund_due')->sole();
        $this->assertSame($amount, $due->amount);
        $this->assertSame((string) self::TRANSACTION, $due->metadata['fedapay_transaction_id']);
        Log::shouldHaveReceived('critical')->once()->withArgs(
            fn (string $message, array $context): bool => str_contains($message, 'compte supprimé') && $context['montant'] === $amount,
        );
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function paymentsLeftOpen(): array
    {
        return [
            'booking classique' => ['acceptedBookingPayment', 22000],
            'booking UGC' => ['ugcBookingPayment', 2500],
            'place d\'une mission UGC payante' => ['ugcPlacePayment', 16500],
        ];
    }

    /** Filet : le paiement aboutit alors que rien n'a été fermé. Le compte devient supprimé sans passer par le flux. */
    #[DataProvider('paymentsLeftOpen')]
    public function test_a_payment_left_open_for_a_deleted_face_goes_back_to_the_active_producer(string $payment, int $amount): void
    {
        $this->{$payment}();
        $this->anonymize($this->faceUser);

        $this->approve($amount);
        $this->approve($amount);

        $this->assertSame($amount, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, (int) $this->faceUser->fresh()->balance);
        $this->assertNothingOpened();
        Log::shouldNotHaveReceived('critical');
    }

    #[DataProvider('paymentsLeftOpen')]
    public function test_a_payment_left_open_by_a_deleted_producer_waits_for_a_manual_refund(string $payment, int $amount): void
    {
        $this->{$payment}();
        $this->anonymize($this->producerUser);

        $this->approve($amount);
        $this->approve($amount);

        $this->assertNothingOpened();
        $this->assertSame(0, WalletTransaction::query()->count());
        $due = FinancialEvent::query()->where('status', 'manual_refund_due')->sole();
        $this->assertSame($amount, $due->amount);
        $this->assertSame('ref_paiement', $due->metadata['fedapay_reference']);
        Log::shouldHaveReceived('critical')->once();
    }

    public function test_a_selection_paid_for_a_deleted_producer_waits_for_a_manual_refund(): void
    {
        [$mission] = $this->pendingSelection(self::TRANSACTION);
        $this->anonymize($this->producerUser);

        $this->approve(22000);
        $this->approve(22000);

        $this->assertNothingOpened();
        $this->assertSame(0, MissionPayment::query()->count());
        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
        $this->assertSame(22000, FinancialEvent::query()->where('status', 'manual_refund_due')->sole()->amount);
        Log::shouldHaveReceived('critical')->once();
    }

    /** Filet : la sélection d'une Face supprimée n'a pas pu être annulée avant son paiement. */
    public function test_a_selection_paid_for_a_deleted_face_goes_back_to_the_active_producer(): void
    {
        [$mission] = $this->pendingSelection(self::TRANSACTION);
        $this->anonymize($this->faceUser);

        $this->approve(22000);
        $this->approve(22000);

        $this->assertNothingOpened();
        $this->assertSame(22000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
        Log::shouldNotHaveReceived('critical');
    }

    /** @return array<string, array{0: MissionPaymentStatus, 1: string}> */
    public static function selectionsNoLongerPending(): array
    {
        return [
            'échouée, Face partie' => [MissionPaymentStatus::Failed, 'face'],
            'échouée, Producteur parti' => [MissionPaymentStatus::Failed, 'producer'],
            'remboursée, Face partie' => [MissionPaymentStatus::Refunded, 'face'],
            'remboursée, Producteur parti' => [MissionPaymentStatus::Refunded, 'producer'],
        ];
    }

    /** Il n'y a plus de sélection en attente à annuler, mais l'argent reçu laisse toujours une trace. */
    #[DataProvider('selectionsNoLongerPending')]
    public function test_money_paid_on_a_selection_no_longer_pending_is_never_lost(MissionPaymentStatus $status, string $leaver): void
    {
        [, $payment] = $this->pendingSelection(self::TRANSACTION);
        $payment->update(['status' => $status]);
        $this->anonymize($leaver === 'face' ? $this->faceUser : $this->producerUser);

        $this->approve(22000);
        $this->dispatchWebhook('transaction.transferred', self::TRANSACTION, 'ref_paiement', amount: 22000);

        $this->assertNothingOpened();
        $this->assertSame($status, $payment->fresh()->status);
        $this->assertSame($leaver === 'face' ? 22000 : 0, (int) $this->producerUser->fresh()->balance);
        if ($leaver === 'face') {
            Log::shouldNotHaveReceived('critical');

            return;
        }
        $this->assertSame(22000, FinancialEvent::query()->where('status', 'manual_refund_due')->sole()->amount);
        Log::shouldHaveReceived('critical')->once();
    }

    /** Argent déjà encaissé puis rendu : le même paiement réannoncé n'est pas crédité une seconde fois. */
    public function test_a_payment_already_collected_then_refunded_is_not_credited_again(): void
    {
        [, $payment] = $this->pendingSelection(self::TRANSACTION);
        $payment->update(['status' => MissionPaymentStatus::Refunded, 'paid_at' => now()->subDay()]);
        $this->anonymize($this->faceUser);

        $this->approve(22000);

        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
        Log::shouldHaveReceived('critical')->once();
    }

    /** Ni portefeuille à créditer ni compte supprimé à rembourser : l'alerte est la seule trace, et le webhook se termine. */
    public function test_money_paid_by_a_producer_without_any_user_alerts_the_admin(): void
    {
        [, $payment] = $this->pendingSelection(self::TRANSACTION);
        $payment->update(['status' => MissionPaymentStatus::Failed]);
        $this->producer->forceFill(['anonymized_at' => now()])->save();
        $this->producerUser->delete();

        $this->approve(22000);

        $this->assertNothingOpened();
        $this->assertSame('processed', FedapayWebhookEvent::query()->sole()->status);
        Log::shouldHaveReceived('critical')->once()->withArgs(
            fn (string $message, array $context): bool => $context['fedapay_transaction_id'] === (string) self::TRANSACTION && $context['montant'] === 22000,
        );
    }

    /**
     * Le webhook a trouvé la place, puis la suppression du compte l'a détachée avant le règlement.
     *
     * @return array<string, array{0: string, 1: int, 2: int}>
     */
    public static function partiesOfAPlace(): array
    {
        return ['Face partie, Producteur actif' => ['face', 16500, 0], 'Producteur parti' => ['producer', 0, 1]];
    }

    #[DataProvider('partiesOfAPlace')]
    public function test_a_place_detached_while_its_payment_is_being_settled_does_not_lose_the_money(string $leaver, int $credited, int $alerts): void
    {
        $this->ugcPlacePayment();
        $service = app(MissionPaymentService::class);
        $racing = \Mockery::mock($service);
        $racing->shouldReceive('markUgcMissionCandidaturePaid')->once()->andReturnUsing(
            function (MissionPaymentCandidature $entry, string $reference, ?int $amount) use ($service, $leaver): void {
                $this->anonymize($leaver === 'face' ? $this->faceUser : $this->producerUser);
                $service->markUgcMissionCandidatureFailed($entry, MissionPaymentService::FACE_ACCOUNT_DELETED);
                $service->markUgcMissionCandidaturePaid($entry, $reference, $amount);
            },
        );
        $this->instance(MissionPaymentService::class, $racing);

        $this->approve(16500);

        $this->assertNothingOpened();
        $this->assertSame($credited, (int) $this->producerUser->fresh()->balance);
        $this->assertSame($alerts, FinancialEvent::query()->where('status', 'manual_refund_due')->count());
        $alerts === 0 ? Log::shouldNotHaveReceived('critical') : Log::shouldHaveReceived('critical')->once();
    }

    /** Le Producteur découvre le paiement avant le webhook : jamais « payé » pour une sélection annulée. */
    public function test_a_paid_selection_dropped_for_a_deleted_face_is_never_announced_as_paid(): void
    {
        [$mission] = $this->pendingSelection(self::TRANSACTION);
        $this->anonymize($this->faceUser);
        $this->fedapayReports('approved', now()->subHour());

        $this->withToken($this->producerUser->createToken('test')->plainTextToken)->postJson("/api/v1/producer/missions/{$mission->uuid}/cancel-selection")
            ->assertOk()
            ->assertJsonPath('data.mission_status', MissionStatus::Published->value)
            ->assertJsonPath('message', "Une Face de cette sélection n'est plus disponible\u{00A0}: la sélection est annulée et votre paiement vous est remboursé sur votre portefeuille.");
        $this->assertSame(22000, (int) $this->producerUser->fresh()->balance);
    }

    public function test_the_payment_status_of_a_selection_dropped_for_a_deleted_face_is_refunded(): void
    {
        [$mission] = $this->pendingSelection(self::TRANSACTION);
        $this->anonymize($this->faceUser);
        $this->fedapayReports('approved', now()->subHour());

        $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$mission->uuid}/payment-status")
            ->assertOk()
            ->assertJsonPath('data.status', 'refunded')
            ->assertJsonPath('data.is_trackable', false);
    }

    public function test_a_candidature_can_be_rejected_when_its_paid_selection_was_dropped_for_a_deleted_face(): void
    {
        [$mission] = $this->pendingSelection(self::TRANSACTION);
        $this->anonymize($this->faceUser);
        $this->fedapayReports('approved', now()->subHour());
        $candidature = $mission->candidatures()->sole();

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$candidature->uuid}/reject")->assertOk();

        $this->assertSame(22000, (int) $this->producerUser->fresh()->balance);
    }

    /** Filet : l'abonnement n'a pas pu être annulé au départ de la Face. */
    public function test_a_subscription_left_open_for_a_deleted_face_is_never_activated(): void
    {
        $this->subscriptionPayment();
        $this->anonymize($this->faceUser);

        $this->approve(25000);
        $this->approve(25000);

        $this->assertSame(FaceSubscriptionStatus::Failed, FaceSubscription::query()->sole()->status);
        Log::shouldHaveReceived('critical')->once();
    }

    /** @return array<string, array{0: string}> */
    public static function partiesOfASelection(): array
    {
        return ['Face' => ['faceUser'], 'Producteur' => ['producerUser']];
    }

    #[DataProvider('partiesOfASelection')]
    public function test_an_old_selection_fedapay_cannot_read_does_not_block_the_deletion(string $leaver): void
    {
        $this->pendingSelection(self::TRANSACTION);
        $this->travel(25)->hours();
        $this->mock(FedapayService::class)->shouldReceive('retrieveTransaction')->andThrow(new \RuntimeException('404'));

        $this->deleteAccountOf($this->{$leaver});

        $this->assertSame(0, MissionPayment::query()->count());
    }

    #[DataProvider('partiesOfASelection')]
    public function test_an_old_selection_paid_but_not_recorded_yet_still_blocks_the_deletion(string $leaver): void
    {
        $this->pendingSelection(self::TRANSACTION);
        $this->travel(25)->hours();
        $this->fedapayReports('approved', now()->subHours(25));

        $this->assertDeletionRefused($this->{$leaver}, 'vient d\'être reçu');
    }

    /** Une annulation de MySQL se rejoue : l'événement n'est pas marqué traité. */
    public function test_a_deadlock_while_settling_a_selection_is_left_to_the_queue_retry(): void
    {
        $this->pendingSelection(self::TRANSACTION);
        $this->mock(MissionPaymentService::class)->shouldReceive('markAsPaid')
            ->andThrow(new DeadlockException('Deadlock found when trying to get lock'));

        $this->expectException(DeadlockException::class);

        $this->approve(22000);
    }

    public function test_resuming_a_paid_selection_dropped_for_a_deleted_face_says_it_was_cancelled(): void
    {
        [$mission] = $this->pendingSelection(self::TRANSACTION);
        $this->anonymize($this->faceUser);
        $this->fedapayReports('approved', now()->subHour());

        try {
            app(MissionPaymentService::class)->confirmAndInitiatePayment($mission, []);
            $this->fail('La reprise devait être refusée.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('remboursé', $e->getMessage());
        }
        $this->assertSame(22000, (int) $this->producerUser->fresh()->balance);
    }

    /** Un Producteur a lancé une sélection pendant que la Face supprimait son compte. */
    public function test_a_selection_made_during_the_deletion_is_dropped(): void
    {
        [$mission] = $this->pendingSelection(self::TRANSACTION);
        $this->anonymize($this->faceUser);

        app(DeletedAccountCleanup::class)->run($this->faceUser->fresh());

        $this->assertSame(0, MissionPayment::query()->count());
        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
        $this->assertSame(CandidatureStatus::Cancelled, $mission->candidatures()->sole()->status);

        $this->approve(22000);
        $this->assertSame(22000, (int) $this->producerUser->fresh()->balance);
    }

    public function test_a_refund_made_from_the_fedapay_dashboard_closes_the_manual_refund(): void
    {
        $this->ugcBookingPayment();
        $this->fedapayReports('pending', now()->subHours(25));
        $this->deleteAccountOf($this->producerUser);
        $this->approve(2500);

        $this->dispatchWebhook('transaction.refunded', self::TRANSACTION, 'ref_rendu', 'refunded');
        $this->dispatchWebhook('transaction.refunded', self::TRANSACTION, 'ref_rendu', 'refunded');

        $this->assertSame(2500, FinancialEvent::query()->where('status', 'manual_refund_done')->sole()->amount);
        Log::shouldHaveReceived('critical')->once();
    }

    // ---------------------------------------------------------------- Produit pas encore envoyé

    /** @return array<string, array{0: CandidatureStatus}> */
    public static function placesBeforeShipment(): array
    {
        return ['acceptée' => [CandidatureStatus::Accepted], 'confirmée' => [CandidatureStatus::Confirmed]];
    }

    #[DataProvider('placesBeforeShipment')]
    public function test_the_place_of_a_face_leaving_before_the_product_is_sent_is_freed(CandidatureStatus $status): void
    {
        $mission = $this->makeProductOnlyMission($this->producerUser, [
            'status' => MissionStatus::Closed,
            'nombre_faces_voulu' => 1,
            'commission_paid_at' => now(),
            'date_limite_candidature' => now()->addDays(10),
        ]);
        $place = $this->candidature($mission, ['status' => $status, 'accepted_at' => now()]);

        $this->deleteAccountOf($this->faceUser);

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
        $this->assertSame(['candidature_withdrawn_unavailable'], $this->typesSentTo($this->producerUser));
        $message = $this->noticeFor($this->producerUser)->data['message'];
        $this->assertStringContainsString("N'envoyez pas le produit", $message);
        $this->assertStringContainsString('rouverte aux candidatures', $message);
        $this->assertSame([], $this->typesSentTo($this->faceUser));
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
    }

    public function test_a_deal_whose_product_is_already_sent_is_left_alone(): void
    {
        $mission = $this->makeProductOnlyMission($this->producerUser, ['commission_paid_at' => now()]);
        $place = $this->candidature($mission, ['status' => CandidatureStatus::Confirmed, 'accepted_at' => now()]);
        $this->sendProductTo($place)->assertCreated();

        $this->deleteAccountOf($this->faceUser);

        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);
    }

    public function test_no_product_can_be_sent_to_a_deleted_face(): void
    {
        $mission = $this->makeProductOnlyMission($this->producerUser, ['commission_paid_at' => now()]);
        $place = $this->candidature($mission, ['status' => CandidatureStatus::Confirmed, 'accepted_at' => now()]);
        $this->anonymize($this->faceUser); // la libération de la place n'est pas encore passée

        $response = $this->sendProductTo($place);

        $response->assertUnprocessable();
        $this->assertStringContainsString("n'envoyez pas le produit", (string) $response->json('error.message'));
        $this->assertNull($place->fresh()->shipment);
    }

    private function sendProductTo(Candidature $place): TestResponse
    {
        return $this->actingAs($this->producerUser->fresh(), 'sanctum')
            ->postJson("/api/v1/producer/candidatures/{$place->uuid}/confirm-shipment", ['transporteur' => 'DHL', 'numero_suivi' => 'TEST-1']);
    }

    // ---------------------------------------------------------------- Missions d'un Producteur supprimé

    public function test_a_freed_place_does_not_republish_the_mission_of_a_deleted_producer(): void
    {
        $mission = $this->makeProductOnlyMission($this->producerUser, ['status' => MissionStatus::Closed, 'nombre_faces_voulu' => 1]);
        $this->candidature($mission, ['status' => CandidatureStatus::Accepted, 'accepted_at' => now()]);
        $this->deleteAccountOf($this->producerUser);

        $this->travel(3)->days();
        $this->artisan('ugc:expire-unreconfirmed-candidatures')->assertSuccessful();

        $this->assertSame(CandidatureStatus::Cancelled, $mission->candidatures()->sole()->status);
        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
        $this->assertNull($mission->fresh()->freePlaceOpenUntil());
    }

    public function test_deleting_a_producer_drops_its_unpaid_selection_without_republishing_the_mission(): void
    {
        [$mission] = $this->pendingSelection(null);

        $this->deleteAccountOf($this->producerUser);

        $this->assertSame(0, MissionPayment::query()->count());
        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
        $this->assertNull($mission->fresh()->published_at);
        $this->assertSame(['mission_closed_pending_candidature'], $this->typesSentTo($this->faceUser));
    }

    public function test_the_unpaid_ugc_mission_of_a_deleted_producer_is_closed(): void
    {
        $mission = $this->makeProductOnlyMission($this->producerUser, ['status' => MissionStatus::PendingPayment, 'commission_paid_at' => null]);

        $this->deleteAccountOf($this->producerUser);

        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
    }

    // ---------------------------------------------------------------- Paiements en cours, par leur nom dans les jeux de cas

    private function ugcBookingPayment(): void
    {
        $this->unpaidBooking('ugc', ['fedapay_transaction_id' => self::TRANSACTION]);
    }

    private function acceptedBookingPayment(): void
    {
        $this->unpaidBooking('accepted', ['fedapay_transaction_id' => self::TRANSACTION]);
    }

    private function expiredUgcBookingPayment(): void
    {
        $this->unpaidBooking('ugc', ['fedapay_transaction_id' => self::TRANSACTION, 'status' => BookingStatus::Expired]);
    }

    private function expiredBookingPayment(): void
    {
        $this->booking(BookingStatus::Expired, ['fedapay_transaction_id' => self::TRANSACTION]);
    }

    private function cancelledBookingPayment(): void
    {
        $this->booking(BookingStatus::CancelledByFace, ['fedapay_transaction_id' => self::TRANSACTION]);
    }

    private function ugcMissionPayment(): void
    {
        $this->makeProductOnlyMission($this->producerUser, [
            'status' => MissionStatus::PendingPayment,
            'commission_paid_at' => null,
            'fedapay_transaction_id' => self::TRANSACTION,
        ]);
    }

    private function ugcPlacePayment(): void
    {
        $this->placePayment($this->candidature($this->makeHybridMission($this->producerUser)));
    }

    private function subscriptionPayment(): void
    {
        FaceSubscription::factory()->pendingPayment()->create([
            'face_id' => $this->face->id,
            'provider' => 'fedapay',
            'provider_reference' => (string) self::TRANSACTION,
        ]);
    }

    private function cancelledSubscriptionPayment(): void
    {
        $this->subscriptionPayment();
        app(FaceSubscriptionPaymentService::class)->cancelOwnPending($this->face);
    }

    private function detachedSelectionPayment(): void
    {
        [$mission] = $this->pendingSelection(self::TRANSACTION);
        $this->fedapayReports('pending', now()->subHours(2));
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/missions/{$mission->uuid}/cancel-selection")->assertOk();
    }

    // ---------------------------------------------------------------- Fabriques

    private function placePayment(Candidature $candidature): void
    {
        MissionPaymentCandidature::create([
            'mission_payment_id' => null,
            'candidature_id' => $candidature->id,
            'face_id' => $candidature->face_id,
            'montant_face_recoit' => 13500,
            'escrow_status' => EscrowStatus::Pending,
            'fedapay_transaction_id' => (string) self::TRANSACTION,
        ]);
    }

    private function classicMission(): Mission
    {
        return Mission::factory()->published()->create([
            'producer_id' => $this->producer->id,
            'budget' => 20000,
            'nombre_faces_voulu' => 1,
            'date_limite_candidature' => now()->addWeek(),
            'date_tournage' => now()->addMonth(),
        ]);
    }

    /** @return array{0: Mission, 1: MissionPayment} */
    private function pendingSelection(?int $transactionId): array
    {
        $mission = $this->classicMission();
        Mission::query()->whereKey($mission->id)->update(['status' => MissionStatus::PendingPayment, 'published_at' => null]);
        $payment = MissionPayment::create([
            'mission_id' => $mission->id,
            'producer_id' => $this->producer->id,
            'nombre_faces_retenues' => 1,
            'budget_par_face' => 20000,
            'montant_sous_total' => 20000,
            'commission_producteur' => 2000,
            'montant_total_producteur' => 22000,
            'commission_faces_total' => 2000,
            'montant_total_faces' => 18000,
            'fedapay_transaction_id' => $transactionId,
            'status' => MissionPaymentStatus::Pending,
        ]);
        MissionPaymentCandidature::create([
            'mission_payment_id' => $payment->id,
            'candidature_id' => $this->candidature($mission)->id,
            'face_id' => $this->face->id,
            'montant_face_recoit' => 18000,
            'escrow_status' => EscrowStatus::Pending,
        ]);

        return [$mission->refresh(), $payment];
    }

    /** @param  array<string, mixed>  $attributes */
    private function candidature(Mission $mission, array $attributes = []): Candidature
    {
        return Candidature::factory()->create([
            'mission_id' => $mission->id,
            'face_id' => $this->face->id,
            'status' => CandidatureStatus::Pending,
            ...$attributes,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function unpaidBooking(string $form, array $attributes = []): Booking
    {
        return match ($form) {
            'accepted' => $this->booking(BookingStatus::Accepted, ['accepted_at' => now(), ...$attributes]),
            'ugc' => $this->booking(BookingStatus::Pending, [
                'type_contenu' => 'UGC',
                'date_debut' => null,
                'date_fin' => null,
                'duree_heures' => null,
                'tarif_base' => 0,
                'montant_face_recoit' => 0,
                'montant_total_producteur' => 2500,
                'type_compensation' => 'product',
                'nom_produit' => 'Coffret karité',
                'valeur_produit' => 20000,
                'nombre_videos' => 2,
                'commission_ugc' => 2500,
                ...$attributes,
            ]),
            default => $this->booking(BookingStatus::Pending, $attributes),
        };
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(BookingStatus $status, array $attributes = []): Booking
    {
        return Booking::factory()->create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
            'status' => $status,
            'type_contenu' => 'Publicité',
            'date_debut' => now()->addMonth(),
            'date_fin' => now()->addMonth(),
            'tarif_base' => 20000,
            'montant_total_producteur' => 22000,
            'montant_face_recoit' => 18000,
            ...$attributes,
        ]);
    }

    // ---------------------------------------------------------------- FedaPay et vérifications

    private function fedapayReports(string $status, CarbonInterface $openedAt): void
    {
        $transaction = \Mockery::mock(Transaction::class);
        $transaction->status = $status;
        $transaction->reference = 'ref_paiement';
        $transaction->created_at = $openedAt->toIso8601String();

        $this->mock(FedapayService::class)->shouldReceive('retrieveTransaction')->andReturn($transaction);
    }

    private function approve(int $amount): void
    {
        $this->dispatchWebhook('transaction.approved', self::TRANSACTION, 'ref_paiement', amount: $amount);
    }

    private function assertNothingOpened(): void
    {
        $this->assertSame(0, Candidature::query()->where('status', CandidatureStatus::Accepted)->count());
        $this->assertSame(0, Booking::query()->whereIn('status', [BookingStatus::CommissionPaid, BookingStatus::Paid, BookingStatus::Accepted])->count());
        $this->assertSame(0, MissionPaymentCandidature::query()->where('escrow_status', EscrowStatus::Locked)->count());
    }

    private function anonymize(User $user): void
    {
        $user->update(['email' => "deleted_{$user->id}".User::ANONYMIZED_EMAIL_DOMAIN, 'is_active' => false]);
    }

    private function revenue(): int
    {
        return app(PlatformRevenueService::class)->fromBookings() + app(PlatformRevenueService::class)->fromMissions();
    }

    private function requestDeletionOf(User $user): TestResponse
    {
        return $this->actingAs($user)->deleteJson('/api/v1/user/account', ['password' => 'password']);
    }

    private function deleteAccountOf(User $user): void
    {
        Mail::mailer('array')->getSymfonyTransport()->flush();
        $this->requestDeletionOf($user)->assertOk();
    }

    private function assertDeletionRefused(User $user, string $fragment): void
    {
        $response = $this->requestDeletionOf($user)->assertConflict()->assertJsonPath('error.code', 'ACCOUNT_DELETION_BLOCKED');

        $this->assertStringContainsString($fragment, (string) $response->json('error.message'));
        $this->assertFalse(User::isAnonymizedEmail((string) $user->fresh()->email));
    }

    /** @return list<string> */
    private function typesSentTo(User $user): array
    {
        return Notification::query()->where('user_id', $user->id)->pluck('type')->all();
    }

    private function noticeFor(User $user): Notification
    {
        return Notification::query()->where('user_id', $user->id)->sole();
    }

    /** @return list<Email> */
    private function emails(): array
    {
        $emails = [];
        foreach (Mail::mailer('array')->getSymfonyTransport()->messages() as $sent) {
            $email = $sent->getOriginalMessage();
            $this->assertInstanceOf(Email::class, $email);
            $emails[] = $email;
        }

        return $emails;
    }
}
