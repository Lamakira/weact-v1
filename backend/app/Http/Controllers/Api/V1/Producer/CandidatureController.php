<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Producer;

use App\Enums\CandidatureStatus;
use App\Enums\CompensationType;
use App\Enums\ErrorCodes;
use App\Enums\MissionGender;
use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Enums\PlaceClosedReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\Producer\IndexMissionCandidaturesRequest;
use App\Http\Resources\CandidatureResource;
use App\Http\Resources\ProducerCandidatureResource;
use App\Mail\CandidatureAcceptedMail;
use App\Mail\CandidatureRefusedMail;
use App\Models\Candidature;
use App\Models\Conversation;
use App\Models\Face;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Services\FaceEntitlementService;
use App\Services\FreedPlaceService;
use App\Services\MissionPaymentService;
use App\Services\Ugc\UgcCommissionPaymentService;
use App\Services\Ugc\UgcDisputeAmounts;
use App\Support\Money;
use App\Support\PrestationPlaceClosure;
use App\Support\PrestationRenounceText;
use App\Support\UgcPrestation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class CandidatureController extends Controller
{
    public function __construct(
        private readonly FaceEntitlementService $entitlement,
        private readonly MissionPaymentService $missionPayments,
    ) {}

    /**
     * List all candidatures for a specific mission.
     *
     * Returns paginated candidatures with face details.
     * Only the mission owner (Producer) can access this endpoint.
     * Supports optional status filter via query parameter, and `candidature` to get the page that
     * contains this one.
     */
    public function index(IndexMissionCandidaturesRequest $request, Mission $mission, FreedPlaceService $freedPlaces): AnonymousResourceCollection
    {
        $user = $request->user();
        $producer = $user->userable;

        // Authorization: mission must belong to this Producer
        if ($mission->producer_id !== $producer->id) {
            abort(403, 'Cette mission ne vous appartient pas');
        }

        $query = Candidature::where('mission_id', $mission->id)
            ->with([
                'mission',
                'face.activeSubscription',
                'conversation',
                'shipment.receptionPhotos',
                'ugcDisputes',
                'deliverables',
                // Lot C8 : seulement la note de ce Producteur (jamais celle de la Face sur le Producteur).
                'ratings' => fn ($q) => $q->where('rater_id', $user->id),
            ])
            ->latest()
            // Départage les candidatures de la même seconde : sans lui, une page peut en répéter une.
            ->orderByDesc('id');

        // Bilan d'un deal clos par litige : le séquestre de chaque place (1 requête pour toute la page).
        if ($mission->type_mission === MissionType::Ugc) {
            $query->with('paymentEntry');
        }

        // Autorisation d'image : le contrat signé par chaque Face (1 requête pour toute la page).
        if (config('image_contracts.enabled')) {
            $query->with('imageContract');
        }

        // Apply status filter if provided
        $statusFilter = $request->getStatusFilter();
        if ($statusFilter !== []) {
            $query->whereIn('status', $statusFilter);
        }

        $perPage = 15;
        $designated = $request->validated('page') === null ? $request->validated('candidature') : null;
        $candidatures = $query->paginate(
            $perPage,
            page: $designated === null ? null : $this->pageOfCandidature($query, $designated, $perPage),
        );

        // Le colis et les livrables connaissent leur deal : ni échéance ni nature relue par ligne.
        $candidatures->getCollection()->each(
            fn (Candidature $candidature) => UgcPrestation::shareDealWithFollowUp($candidature),
        );

        // Lot B4 : seules les candidatures que le serveur accepterait pour reprendre une place libérée.
        $replaceableIds = $freedPlaces->replaceableCandidatureIds($mission);
        $candidatures->getCollection()->each(
            fn (Candidature $candidature) => $candidature->setAttribute('can_replace_freed_place', in_array($candidature->id, $replaceableIds, true)),
        );

        // Mission UGC : la Face peut-elle recevoir une mission UGC (abonnement ET non suspendue) ? Une requête
        // de suspensions pour la page ; `face.activeSubscription` est déjà chargée (pas de N+1).
        if ($mission->type_mission === MissionType::Ugc) {
            $suspendedFaceIds = UgcSuspension::query()
                ->whereIn('face_id', $candidatures->getCollection()->pluck('face_id')->filter()->unique())
                ->whereNull('reactivated_at')
                ->pluck('face_id')
                ->all();
            $candidatures->getCollection()->each(
                fn (Candidature $candidature) => $candidature->setAttribute(
                    'face_ugc_available',
                    $candidature->face !== null
                        && $this->entitlement->capabilities($candidature->face)->ugcAccess
                        && ! in_array($candidature->face_id, $suspendedFaceIds, true),
                ),
            );

            // Libérer une place rouvre-t-il la mission ? Même règle que la réouverture elle-même.
            // Une mission produit encore publiée n'a rien à rouvrir ; une prestation dit aussi jusqu'à quand (#337).
            $isClosed = $mission->status === MissionStatus::Closed;
            $openUntil = $isClosed || $mission->isPrestation()
                ? $mission->freePlaceOpenUntil(leaving: 1)?->toDateString()
                : null;
            $reopens = $isClosed && $openUntil !== null;
            $candidatures->getCollection()->each(
                fn (Candidature $candidature) => $candidature
                    ->setAttribute('release_reopens_mission', $reopens)
                    ->setAttribute('release_open_until', $openUntil),
            );
        }

        // Place prestation close (#341) : rouverte ou fermée, la même phrase pour toute la page.
        if ($mission->isPrestation() && $candidatures->getCollection()->contains('status', CandidatureStatus::Cancelled)) {
            $reopening = PrestationPlaceClosure::reopening($mission);
            $candidatures->getCollection()->each(
                fn (Candidature $candidature) => $candidature->setAttribute('place_reopening', $reopening),
            );
        }

        return ProducerCandidatureResource::collection($candidatures);
    }

    /**
     * Page de la liste (déjà filtrée) où se trouve cette candidature ; la première si elle n'y est pas.
     *
     * @param  Builder<Candidature>  $list
     */
    private function pageOfCandidature(Builder $list, string $uuid, int $perPage): int
    {
        $rows = $list->toBase()->cloneWithout(['orders']);
        $designated = (clone $rows)->where('uuid', $uuid)->first(['id', 'created_at']);
        if ($designated === null) {
            return 1;
        }

        $before = $rows->where(fn (QueryBuilder $q) => $q
            ->where('created_at', '>', $designated->created_at)
            ->orWhere(fn (QueryBuilder $same) => $same
                ->where('created_at', $designated->created_at)
                ->where('id', '>', $designated->id)))
            ->count();

        return intdiv($before, $perPage) + 1;
    }

    /**
     * Accept a UGC candidature (product-only — free, no escrow).
     *
     * Replaces the former Face auto-acceptance (ugc-8-2, D-8.2.a): the Producer
     * explicitly accepts a pending candidature, which lands "accepted". Capacity
     * is bounded here (engaged = accepted|confirmed|in_progress|completed,
     * D-8.2.b) and the mission auto-closes when full. The hybrid path (payment at
     * acceptance) is deferred to ugc-8-4 → 422 until then.
     */
    public function accept(Request $request, Candidature $candidature): JsonResponse
    {
        $user = $request->user();

        // Verify user is a Producer
        if ($user->userable_type !== Producer::class) {
            abort(403, 'Accès réservé aux Producteurs');
        }

        $producer = $user->userable;

        $candidature->loadMissing('mission');
        $mission = $candidature->mission;

        // Verify candidature's mission belongs to this Producer
        if ($mission->producer_id !== $producer->id) {
            abort(403, 'Cette candidature ne concerne pas une de vos missions');
        }

        // L'acceptation manuelle est réservée à l'UGC (le cash standard accepte
        // via l'effet de bord du paiement escrow, intouchable ici).
        if ($mission->type_mission !== MissionType::Ugc) {
            return response()->json(ErrorCodes::InvalidStatus->envelope(
                "L'acceptation manuelle d'une candidature est réservée aux missions UGC."
            ), 422);
        }

        if ($candidature->status !== CandidatureStatus::Pending) {
            return response()->json(ErrorCodes::InvalidStatus->envelope(
                'Seules les candidatures en attente peuvent être acceptées.'
            ), 422);
        }

        // ugc-8-2 (D-2.4.c restauré en revue) : l'engagement exige l'éligibilité
        // ACTUELLE de la Face — re-check abonnement + genre AU MOMENT de l'accept
        // (calque l'auto-accept supprimé). L'apply a pu dater : le Producteur review
        // ses candidatures après date_limite_candidature. ugc-8-4 (S2) : ces gardes
        // sont remontées AVANT le switch produit/hybride pour gater les DEUX chemins.
        $candidature->loadMissing('face');
        $face = $candidature->face;

        if (User::isDeletedProfile(Face::class, $face->id) || ! $this->entitlement->canAccessUgc($face)) {
            // Message neutre : ne révèle ni la suspension, ni l'abonnement, ni la suppression du compte.
            return response()->json(ErrorCodes::FaceUgcUnavailable->envelope(
                'Cette Face ne peut pas recevoir de mission UGC pour le moment.'
            ), 422);
        }

        if ($mission->genre_voulu !== MissionGender::Tous) {
            $faceSexe = $face->sexe;
            if ($faceSexe === null || $faceSexe->value !== $mission->genre_voulu->value) {
                return response()->json(ErrorCodes::InvalidStatus->envelope(
                    'Le profil de cette Face ne correspond pas au genre requis par la mission.'
                ), 422);
            }
        }

        // ugc-8-4 (D-8.4.e) : hybride = paiement à l'acceptation → escrow par-Face. Le
        // service crée l'entry escrow Pending + initie FedaPay (cash + 10 %) et renvoie le
        // checkout_url ; la candidature reste `pending` jusqu'au webhook approved
        // (markUgcMissionCandidaturePaid). Le produit-seul continue vers l'accept gratuit.
        if ($mission->type_compensation === CompensationType::Hybrid) {
            $result = app(UgcCommissionPaymentService::class)->initiateForUgcMissionCandidature($candidature);

            if ($result['outcome'] === 'initiated') {
                return response()->json([
                    'data' => new CandidatureResource($result['candidature']),
                    'checkout_url' => $result['checkout_url'],
                    'message' => 'Paiement du règlement initié',
                ]);
            }

            return match ($result['outcome']) {
                'full' => response()->json(ErrorCodes::MissionFull->envelope(
                    'Toutes les places de cette mission sont déjà pourvues.'
                ), 422),
                'already' => response()->json(ErrorCodes::AlreadyAccepted->envelope(
                    'Cette candidature a déjà été traitée.'
                ), 422),
                'commission_given_back' => response()->json(ErrorCodes::InvalidStatus->envelope(
                    Mission::COMMISSION_GIVEN_BACK_ACCEPT_MESSAGE
                ), 422),
            };
        }

        // Produit-seul (CompensationType::Product) : acceptation gratuite directe (inchangé).
        // Cœur transactionnel : capacité + écriture + auto-clôture, sérialisés par le lock mission (calque D-2.4.d).
        $result = DB::transaction(function () use ($mission, $candidature): array {
            /** @var Mission $lockedMission */
            $lockedMission = Mission::query()->lockForUpdate()->findOrFail($mission->id);

            if ($lockedMission->commissionGivenBack()) {
                return ['outcome' => 'commission_given_back'];
            }

            $lockedMission->assertPrestationPeriodNotOver(Mission::PERIOD_OVER_ACCEPT_CONSEQUENCE);

            if ($lockedMission->status !== MissionStatus::Published) {
                return ['outcome' => 'full']; // auto-fermée à capacité (Closed) ou état non engageable
            }

            $engagedCount = Candidature::where('mission_id', $lockedMission->id)
                ->whereIn('status', [
                    CandidatureStatus::Accepted->value,    // ← NOUVEL état engagé (D-8.2.b)
                    CandidatureStatus::Confirmed->value,
                    CandidatureStatus::InProgress->value,
                    CandidatureStatus::Completed->value,
                ])
                ->count();

            if ($engagedCount >= $lockedMission->nombre_faces_voulu) {
                return ['outcome' => 'full'];
            }

            /** @var Candidature $locked */
            $locked = Candidature::where('id', $candidature->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== CandidatureStatus::Pending) {
                return ['outcome' => 'already'];
            }

            // accepted_at (ugc-9-1, D-9.1.a) : ancre le sweep de reconfirmation 48h.
            $locked->update(['status' => CandidatureStatus::Accepted, 'accepted_at' => now()]);
            Conversation::firstOrCreate(['candidature_id' => $locked->id]);

            if ($engagedCount + 1 >= $lockedMission->nombre_faces_voulu) {
                $lockedMission->update(['status' => MissionStatus::Closed]);
            }

            return ['outcome' => 'accepted', 'candidature' => $locked];
        });

        if ($result['outcome'] === 'accepted') {
            /** @var Candidature $accepted */
            $accepted = $result['candidature'];
            $accepted->loadMissing(['face.user', 'mission']);

            // Notif in-app Face (non-fatal, post-commit) — calque reject:94-104.
            try {
                Notification::create([
                    'user_id' => $accepted->face->user->id,
                    'type' => 'candidature_accepted',
                    'data' => [
                        'mission_title' => $accepted->mission->titre,
                        'candidature_id' => $accepted->id,
                        'message' => PrestationRenounceText::toConfirm($accepted)
                            ?? 'Votre candidature a été acceptée — confirmez votre participation.',
                        'url' => "/face/missions/{$accepted->mission->uuid}",
                    ],
                ]);
            } catch (\Throwable) {
                // Non-fatal : l'acceptation est déjà persistée.
            }

            // Email Face (non-fatal, post-commit) — calque confirm:267-288.
            try {
                $faceEmail = trim((string) $accepted->face->user->email);
                if ($faceEmail !== '') {
                    Mail::to($faceEmail)->queue(new CandidatureAcceptedMail(
                        faceName: (string) $accepted->face->prenom,
                        missionTitle: (string) $accepted->mission->titre,
                        productName: (string) $accepted->mission->nom_produit,
                        reconfirmUrl: rtrim((string) config('app.frontend_url'), '/')."/face/missions/{$accepted->mission->uuid}",
                        reconfirmDeadline: $accepted->reconfirmDeadline(),
                        prestationLocation: $accepted->mission->isPrestation() ? $accepted->mission->prestation_location : null,
                        renounceTerms: PrestationRenounceText::terms($accepted),
                    ));
                }
            } catch (\Throwable $e) {
                Log::warning('CandidatureAcceptedMail queue failed', [
                    'candidature_id' => $accepted->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return response()->json([
                'data' => new CandidatureResource($accepted),
                'message' => 'Candidature acceptée',
            ]);
        }

        return match ($result['outcome']) {
            'full' => response()->json(ErrorCodes::MissionFull->envelope(
                'Toutes les places de cette mission sont déjà pourvues.'
            ), 422),
            'already' => response()->json(ErrorCodes::AlreadyAccepted->envelope(
                'Cette candidature a déjà été traitée.'
            ), 422),
            'commission_given_back' => response()->json(ErrorCodes::InvalidStatus->envelope(
                Mission::COMMISSION_GIVEN_BACK_ACCEPT_MESSAGE
            ), 422),
        };
    }

    /**
     * Release (unwind) an accepted or confirmed UGC candidature's slot at the Producer's initiative
     * (ugc-9-1, D-9.1.h), until the product is shipped (re-checked under the shipment's lock).
     *
     * Refunds the hybrid escrow to the Producer (net), cancels the candidature, reopens the
     * mission if a slot is freed.
     * The deadline sweep (ugc:expire-unreconfirmed-candidatures) does this automatically after
     * 48h; this endpoint is the manual lever. Reuses MissionPaymentService::unwindUgcCandidatureSlot.
     * Ownership-guarded (producer → mission → candidature, calque accept:87-99) and status-guarded
     * (Candidature::canBeReleasedByProducer, 400 INVALID_STATUS).
     *
     * POST /api/v1/producer/candidatures/{candidature}/release
     */
    public function release(Request $request, Candidature $candidature): JsonResponse
    {
        $user = $request->user();

        // Verify user is a Producer
        if ($user->userable_type !== Producer::class) {
            abort(403, 'Accès réservé aux Producteurs');
        }

        $candidature->loadMissing('mission');

        // Verify candidature's mission belongs to this Producer
        if ($candidature->mission?->producer_id !== $user->userable->id) {
            abort(403, 'Cette candidature ne concerne pas une de vos missions');
        }

        // Le release ne concerne que les missions UGC : sur une mission cash il rembourserait
        // l'escrow d'une Face au Producteur et rouvrirait une mission payée.
        if ($candidature->mission->type_mission !== MissionType::Ugc) {
            return response()->json(ErrorCodes::InvalidStatus->envelope(
                'La libération d\'une place n\'est possible que sur une mission UGC.'
            ), 422);
        }

        if (! $candidature->canBeReleasedByProducer()) {
            return $this->releaseRefused($candidature);
        }

        $released = $this->missionPayments->unwindUgcCandidatureSlot($candidature, PlaceClosedReason::ProducerReleased, onlyBeforeShipment: true);

        $fresh = $candidature->fresh() ?? $candidature;

        // Produit envoyé entre-temps. Une place déjà libérée (double clic) reste un succès.
        if (! $released && $fresh->status !== CandidatureStatus::Cancelled) {
            return $this->releaseRefused($fresh);
        }

        return response()->json([
            'data' => [
                'candidature_status' => $fresh->status->value,
                'message' => $this->releasedMessage($fresh),
            ],
        ]);
    }

    /** Place payée : ce qui est rendu et ce que WeAct garde. Produit seul : aucun argent ne bouge, rien n'en est dit. */
    private function releasedMessage(Candidature $candidature): string
    {
        $amounts = app(UgcDisputeAmounts::class);
        $returned = $amounts->returned($candidature);
        if ($returned === 0) {
            return 'La place a été libérée.';
        }

        $wallet = $candidature->mission?->isPrestation() === true ? 'votre portefeuille WeAct' : 'votre portefeuille';
        $message = 'La place a été libérée. '.Money::format($returned)." ont été crédités sur {$wallet}.";
        $kept = (int) $amounts->kept($candidature);

        return $kept > 0
            ? $message.' WeAct garde '.Money::format($kept).' sur les '.Money::format($amounts->paid($candidature)).' payés.'
            : $message;
    }

    private function releaseRefused(Candidature $candidature): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => 'INVALID_STATUS',
                'message' => $candidature->producerReleaseBlocker() ?? 'Seule une place acceptée ou confirmée peut être libérée.',
            ],
        ], 400);
    }

    /**
     * Poll FedaPay and self-heal a hybrid candidature payment (ugc-8-5, D-8.5.a/d).
     *
     * Mirror of MissionPaymentController::paymentStatus / ugcCommissionStatus for the
     * hybrid per-Face escrow: the producer overlay polls this endpoint after opening
     * the FedaPay checkout. The service re-checks FedaPay actively (resilient to a
     * delayed/missed webhook in sandbox/local) and settles. Returns a lean payload —
     * the frontend polls until candidature_status === 'accepted' (success) or
     * payment_status === 'failed' (retryable).
     *
     * GET /api/v1/producer/candidatures/{candidature}/payment-status
     */
    public function paymentStatus(Request $request, Candidature $candidature): JsonResponse
    {
        $user = $request->user();

        // Verify user is a Producer
        if ($user->userable_type !== Producer::class) {
            abort(403, 'Accès réservé aux Producteurs');
        }

        $candidature->loadMissing('mission');

        // Verify candidature's mission belongs to this Producer
        if ($candidature->mission->producer_id !== $user->userable->id) {
            abort(403, 'Cette candidature ne concerne pas une de vos missions');
        }

        $result = $this->missionPayments->checkAndProcessUgcMissionCandidature($candidature);

        return response()->json(['data' => [
            'candidature_status' => $result['candidature']->status->value,
            'payment_status' => $result['payment_status'],
            'is_trackable' => $result['is_trackable'],
        ]]);
    }

    /**
     * Reject a candidature.
     *
     * Changes the candidature status from "pending" to "rejected".
     * Only the mission owner (Producer) can reject candidatures.
     * Only pending candidatures can be rejected.
     */
    public function reject(Request $request, Candidature $candidature): JsonResponse
    {
        $user = $request->user();

        // Verify user is a Producer
        if ($user->userable_type !== Producer::class) {
            abort(403, 'Accès réservé aux Producteurs');
        }

        $producer = $user->userable;

        // Eager load mission to avoid N+1 query
        $candidature->loadMissing('mission');

        // Verify candidature's mission belongs to this Producer
        if ($candidature->mission->producer_id !== $producer->id) {
            abort(403, 'Cette candidature ne concerne pas une de vos missions');
        }

        // Verify candidature is pending
        if ($candidature->status !== CandidatureStatus::Pending) {
            return response()->json([
                'error' => [
                    'code' => 'INVALID_STATUS',
                    'message' => 'Seules les candidatures en attente peuvent être refusées',
                ],
            ], 400);
        }

        // Checkout cash : FedaPay (API serveur) est interrogé AVANT tout verrou — voir assessCashCheckout.
        $assessment = $this->missionPayments->assessCashCheckout($candidature);

        if ($assessment !== null) {
            if ($assessment['kind'] === MissionPaymentService::CHECKOUT_UNVERIFIABLE) {
                return response()->json(ErrorCodes::InvalidStatus->envelope(
                    'Impossible de vérifier le paiement pour le moment, réessayez dans quelques minutes.'
                ), 422);
            }

            if ($assessment['kind'] === MissionPaymentService::CHECKOUT_IN_FLIGHT) {
                return response()->json(ErrorCodes::InvalidStatus->envelope(
                    'Un paiement est en cours pour cette sélection : réessayez dans une heure s\'il n\'aboutit pas.'
                ), 422);
            }
        }

        // Sous verrou : relit la candidature et refuse si un paiement hybride est en vol — sinon
        // l'argent encaissé serait séquestré pour une candidature refusée.
        $blocked = DB::transaction(function () use ($candidature, $assessment): ?JsonResponse {
            // Ordre de verrous (aligné sur markAsPaid) : payment → entries → mission → candidature.
            if ($assessment !== null && $assessment['kind'] === MissionPaymentService::CHECKOUT_RESETTABLE) {
                $this->missionPayments->lockCashSelection($assessment['payment_id']);
            }
            Mission::query()->lockForUpdate()->find($candidature->mission_id);

            /** @var Candidature $locked */
            $locked = Candidature::query()->lockForUpdate()->findOrFail($candidature->id);

            if ($locked->status !== CandidatureStatus::Pending) {
                return response()->json([
                    'error' => [
                        'code' => 'INVALID_STATUS',
                        'message' => 'Seules les candidatures en attente peuvent être refusées',
                    ],
                ], 400);
            }

            if ($this->missionPayments->hasInFlightHybridPayment($locked)) {
                return response()->json(ErrorCodes::InvalidStatus->envelope(
                    'Un paiement est en cours pour cette candidature : attendez sa confirmation avant de la refuser.'
                ), 422);
            }

            // Checkout cash abandonné / mort : la sélection est réinitialisée (le Producteur est
            // notifié), puis le refus se poursuit normalement.
            if ($assessment !== null
                && ! $this->missionPayments->resetPendingCashSelection($locked, 'producer_rejected_stale_checkout', $assessment)) {
                return response()->json(ErrorCodes::InvalidStatus->envelope(
                    'Un paiement est en cours pour cette sélection : réessayez dans une heure s\'il n\'aboutit pas.'
                ), 422);
            }

            $locked->status = CandidatureStatus::Rejected;
            $locked->save();

            return null;
        }, 3);

        if ($blocked !== null) {
            return $blocked;
        }

        $candidature->refresh();

        // Create notification for the Face
        $candidature->loadMissing('face.user');
        Notification::create([
            'user_id' => $candidature->face->user->id,
            'type' => 'candidature_rejected',
            'data' => [
                'mission_title' => $candidature->mission->titre,
                'candidature_id' => $candidature->id,
                'message' => 'Votre candidature a été refusée',
            ],
        ]);

        // Email refus — UGC uniquement (FR6) ; le standard reste in-app seul (non-régression). Non-fatal.
        if ($candidature->mission->type_mission === MissionType::Ugc) {
            try {
                $faceEmail = trim((string) $candidature->face->user->email);
                if ($faceEmail !== '') {
                    Mail::to($faceEmail)->queue(new CandidatureRefusedMail(
                        faceName: (string) $candidature->face->prenom,
                        missionTitle: (string) $candidature->mission->titre,
                        browseUrl: rtrim((string) config('app.frontend_url'), '/').'/face/missions',
                    ));
                }
            } catch (\Throwable $e) {
                Log::warning('CandidatureRefusedMail queue failed', [
                    'candidature_id' => $candidature->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'data' => new CandidatureResource($candidature),
            'message' => 'Candidature refusée',
        ]);
    }
}
