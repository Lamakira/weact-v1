<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\FaceSubscriptionStatus;
use App\Enums\MissionPaymentStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Mission;
use App\Models\MissionPayment;
use App\Models\MissionPaymentCandidature;
use App\Models\Producer;
use App\Models\User;
use App\Services\BookingService;
use App\Services\CandidatureWithdrawal;
use App\Services\FaceSubscriptionPaymentService;
use App\Services\MissionPaymentService;
use App\Services\MissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ferme ce qu'un compte supprimé laissait en attente : candidatures, bookings pas encore payés,
 * sélections, places et abonnement en cours de paiement. L'autre partie est prévenue tout de suite. Un deal
 * UGC déjà réglé continue : il n'est pas touché ici.
 *
 * À appeler APRÈS le commit de l'anonymisation : chaque élément a sa propre transaction, avec
 * l'ordre de verrous de son flux, et un échec n'empêche ni la suppression ni les autres. Ce qui
 * resterait ouvert ne peut plus être accepté ni payé (Booking::hasDeletedParty, User::isDeletedProfile).
 */
final class DeletedAccountCleanup
{
    public function __construct(
        private readonly MissionPaymentService $missionPayments,
        private readonly MissionService $missions,
        private readonly BookingService $bookings,
        private readonly CandidatureWithdrawal $withdrawal,
        private readonly FaceSubscriptionPaymentService $subscriptions,
    ) {}

    public function run(User $user): void
    {
        if ($user->userable_type === Face::class) {
            Candidature::query()
                ->where('face_id', $user->userable_id)
                ->where('status', CandidatureStatus::Pending->value)
                ->with('mission')
                ->get()
                ->each(fn (Candidature $candidature) => $this->safely($candidature, fn () => $this->withdraw($candidature)));

            // Abonnement pas encore payé : annulé, un paiement tardif alerte l'admin sans l'activer.
            FaceSubscription::query()
                ->where('face_id', $user->userable_id)
                ->where('status', FaceSubscriptionStatus::PendingPayment->value)
                ->with('face')
                ->get()
                ->each(fn (FaceSubscription $subscription) => $this->safely($subscription, fn () => $this->subscriptions->cancelOwnPending($subscription->face)));
        }

        if ($user->userable_type === Producer::class) {
            MissionPaymentCandidature::query()
                ->whereNull('mission_payment_id')
                ->where('escrow_status', EscrowStatus::Pending->value)
                ->whereHas('candidature.mission', fn ($q) => $q->where('producer_id', $user->userable_id))
                ->get()
                ->each(fn (MissionPaymentCandidature $place) => $this->safely($place, fn () => $this->missionPayments
                    ->markUgcMissionCandidatureFailed($place, MissionPaymentService::PRODUCER_ACCOUNT_DELETED)));

            MissionPayment::query()
                ->where('producer_id', $user->userable_id)
                ->where('status', MissionPaymentStatus::Pending->value)
                ->get()
                ->each(fn (MissionPayment $payment) => $this->safely($payment, fn () => $this->dropSelection($payment)));
        }

        Booking::query()
            ->where($user->userable_type === Face::class ? 'face_id' : 'producer_id', $user->id)
            ->whereIn('status', [BookingStatus::Pending->value, BookingStatus::Accepted->value])
            ->get()
            ->each(fn (Booking $booking) => $this->safely($booking, fn () => $this->bookings->cancelForDeletedAccount($booking, $user)));
    }

    private function withdraw(Candidature $candidature): void
    {
        // Sélection créée par un Producteur pendant la suppression : même dénouement qu'un retrait
        // pendant le paiement, un paiement tardif revient au Producteur.
        // Lue hors transaction : sinon l'instantané de MySQL cacherait un paiement écrit entre-temps.
        $payment = $this->missionPayments->pendingCashPaymentFor($candidature);

        if ($payment !== null) {
            DB::transaction(fn (): bool => $this->missionPayments->resetPendingSelection($payment, 'face_withdrew_during_payment'));
        }

        $place = $candidature->paymentEntry()->whereNull('mission_payment_id')->first();

        if ($place instanceof MissionPaymentCandidature) {
            $this->missionPayments->markUgcMissionCandidatureFailed($place, MissionPaymentService::FACE_ACCOUNT_DELETED);
        }

        $this->withdrawal->withdraw($candidature);
    }

    private function dropSelection(MissionPayment $payment): void
    {
        DB::transaction(fn (): bool => $this->missionPayments->resetPendingSelection($payment, MissionPaymentService::PRODUCER_ACCOUNT_DELETED));

        // La mission est déjà close (MissionObserver) : les Faces en attente l'apprennent ici.
        $mission = Mission::query()->find($payment->mission_id);
        if ($mission !== null) {
            $this->missions->closeMission($mission);
        }
    }

    /** @param  \Closure(): mixed  $settle */
    private function safely(Booking|Candidature|FaceSubscription|MissionPayment|MissionPaymentCandidature $item, \Closure $settle): void
    {
        try {
            $settle();
        } catch (\Throwable $e) {
            Log::critical('Suppression de compte : un élément en attente n\'a pas pu être fermé — à fermer à la main', [
                'type' => $item::class,
                'id' => $item->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
