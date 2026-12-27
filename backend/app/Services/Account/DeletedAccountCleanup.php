<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\FaceSubscriptionStatus;
use App\Enums\MissionPaymentStatus;
use App\Enums\MissionType;
use App\Enums\PlaceClosedReason;
use App\Enums\PrestationLocation;
use App\Enums\UgcRefundReason;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Mission;
use App\Models\MissionPayment;
use App\Models\MissionPaymentCandidature;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\User;
use App\Services\BookingService;
use App\Services\CandidatureWithdrawal;
use App\Services\FaceSubscriptionPaymentService;
use App\Services\MissionPaymentService;
use App\Services\MissionService;
use App\Services\Ugc\UgcRefundService;
use App\Support\FrenchText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ferme ce qu'un compte supprimé laissait en attente : candidatures, bookings pas encore payés,
 * sélections, places et abonnement en cours de paiement, places UGC dont le deal n'a pas commencé
 * (produit pas envoyé, prestation en attente de passage). L'autre partie est prévenue tout de suite. Un produit de mission déjà envoyé n'est pas touché
 * ici. Un booking UGC dont la commission est payée est clos et sa commission rendue au Producteur (spec
 * #308, décision 1), sauf litige ouvert : l'admin tranche.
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
        private readonly UgcRefundService $ugcRefunds,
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

            // Deal pas commencé : plus personne ne recevrait le produit ni ne viendrait. Libérée tout de suite,
            // même pendant la période d'une prestation : la Face n'est pas une absente. Aucun argent de la Face
            // ici, un séquestre bloqué refuse la suppression (AccountDeletionGuard).
            Candidature::query()
                ->where('face_id', $user->userable_id)
                ->whereIn('status', [CandidatureStatus::Accepted->value, CandidatureStatus::Confirmed->value])
                ->whereHas('mission', fn ($q) => $q->where('type_mission', MissionType::Ugc->value))
                ->dealNotStarted()
                ->whereDoesntHave('ugcDisputes', fn ($dispute) => $dispute->scopes('open'))
                ->get()
                ->each(fn (Candidature $candidature) => $this->safely($candidature, fn () => $this->freePlace($candidature)));

            // Abonnement pas encore payé : annulé, un paiement tardif alerte l'admin sans l'activer.
            FaceSubscription::query()
                ->where('face_id', $user->userable_id)
                ->where('status', FaceSubscriptionStatus::PendingPayment->value)
                ->with('face')
                ->get()
                ->each(fn (FaceSubscription $subscription) => $this->safely($subscription, fn () => $this->subscriptions->cancelOwnPending($subscription->face)));

            // Booking UGC payé et en cours : clos, commission rendue au Producteur (séquestre déjà rendu, sinon
            // la suppression aurait été refusée). Avant la boucle générale, qui ignore ces bookings.
            Booking::query()
                ->where('face_id', $user->id)
                ->where('status', BookingStatus::Accepted->value)
                ->whereRaw("BINARY type_contenu = 'UGC'")
                ->get()
                ->each(fn (Booking $booking) => $this->safely($booking, fn () => $this->closeUgcBookingOfDeletedFace($booking)));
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

            // Places prestation que personne n'accueillera plus (#335) : AccountDeletionGuard refuse la suppression
            // tant qu'il y en a, filet pour celles arrivées entre-temps.
            Candidature::query()
                ->whereIn('status', [CandidatureStatus::Accepted->value, CandidatureStatus::Confirmed->value])
                ->whereIn('mission_id', Mission::query()->where('producer_id', $user->userable_id)->offersPrestation()->select('id'))
                ->dealNotStarted()
                ->whereDoesntHave('ugcDisputes', fn ($dispute) => $dispute->scopes('open'))
                ->with('mission')
                ->get()
                ->each(fn (Candidature $candidature) => $this->safely($candidature, fn () => $this->freePlaceOfDeletedProducer($candidature)));
        }

        Booking::query()
            ->where($user->userable_type === Face::class ? 'face_id' : 'producer_id', $user->id)
            ->whereIn('status', [BookingStatus::Pending->value, BookingStatus::Accepted->value])
            ->get()
            ->each(fn (Booking $booking) => $this->safely($booking, fn () => $this->bookings->cancelForDeletedAccount($booking, $user)));
    }

    /**
     * Place prestation restée en attente de passage alors que sa Face ou son Producteur a supprimé son compte
     * (libération échouée, ou place confirmée pendant la suppression) : libérée sans sanction, avec les mêmes
     * messages qu'à la suppression (#338).
     *
     * @return bool la place vient d'être libérée
     */
    public function freeWaitingPlace(Candidature $place): bool
    {
        return User::isDeletedProfile(Producer::class, $place->mission?->producer_id)
            ? $this->freePlaceOfDeletedProducer($place)
            : $this->freePlace($place);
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

    private function freePlace(Candidature $candidature): bool
    {
        if (! $this->missionPayments->unwindUgcCandidatureSlot($candidature, PlaceClosedReason::FaceAccountDeleted, onlyIfNotStarted: true)) {
            return false;
        }

        $mission = Mission::query()->find($candidature->mission_id); // relue : la libération a pu la rouvrir
        $producerUserId = User::query()
            ->where('userable_type', Producer::class)
            ->where('userable_id', $mission?->producer_id)
            ->value('id');

        if ($mission === null || $producerUserId === null) {
            return true;
        }

        $openUntil = $mission->freePlaceOpenUntil();
        $until = $openUntil === null ? null : FrenchText::dayWithYear($openUntil);
        $freed = $mission->isPrestation()
            ? "n'est plus disponible\u{00A0}: sa place est libérée"
            : "n'est plus disponible. N'envoyez pas le produit\u{00A0}: sa place est libérée";
        Notification::create([
            'user_id' => $producerUserId,
            'type' => 'candidature_withdrawn_unavailable',
            'data' => [
                'message' => "Une Face retenue pour votre mission « {$mission->titre} » {$freed}"
                    .($until === null ? '.' : " et rouverte aux candidatures jusqu'au {$until}."),
                'mission_id' => $mission->id,
                'candidature_id' => $candidature->id,
                'url' => "/producer/missions/{$mission->uuid}?tab=candidatures",
            ],
        ]);

        return true;
    }

    /** Aucune sanction : la Face est prévenue avant de se déplacer. Un séquestre bloqué revient au Producteur. */
    private function freePlaceOfDeletedProducer(Candidature $candidature): bool
    {
        if (! $this->missionPayments->unwindUgcCandidatureSlot($candidature, PlaceClosedReason::ProducerAccountDeleted, onlyIfNotStarted: true, notify: false)) {
            return false;
        }

        $mission = $candidature->mission;
        $faceUserId = User::query()
            ->where('userable_type', Face::class)
            ->where('userable_id', $candidature->face_id)
            ->value('id');

        if ($mission === null || $faceUserId === null) {
            return true;
        }

        $stayHome = $mission->prestation_location === PrestationLocation::OnSite ? ' Ne vous rendez pas sur place.' : '';
        Notification::create([
            'user_id' => $faceUserId,
            'type' => 'mission_candidature_slot_released',
            'data' => [
                'message' => "Votre place sur la mission « {$mission->titre} » est libérée\u{00A0}: le Producteur a supprimé son compte.{$stayHome} Aucune sanction ne s'applique à votre compte.",
                'mission_id' => $mission->id,
                'candidature_id' => $candidature->id,
                'url' => "/face/missions/{$mission->uuid}",
            ] + ($mission->isPrestation() ? [] : ['reason' => MissionPaymentService::PRODUCER_ACCOUNT_DELETED]),
        ]);

        return true;
    }

    /**
     * Verrous dans l'ordre des litiges (UgcRefundService::lockBookingOfGoneFace). Un litige ouvert, même
     * arrivé entre-temps, gagne.
     */
    private function closeUgcBookingOfDeletedFace(Booking $booking): void
    {
        DB::transaction(function () use ($booking): void {
            $locked = $this->ugcRefunds->lockBookingOfGoneFace($booking);
            if ($locked === null) {
                return;
            }

            $this->ugcRefunds->closeBookingOfGoneFace($locked['booking'], UgcRefundReason::FaceAccountDeletedDuringDeal);
        }, 3);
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
