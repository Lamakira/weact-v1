<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Face;

use App\Enums\CandidatureStatus;
use App\Enums\CompensationType;
use App\Enums\ErrorCodes;
use App\Enums\EscrowStatus;
use App\Enums\MissionPaymentStatus;
use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Enums\PlaceClosedReason;
use App\Enums\UgcTunnelStatus;
use App\Events\UgcMissionDealAccepted;
use App\Exceptions\SignatureCodeException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Face\ConfirmCandidatureRequest;
use App\Http\Requests\Face\RespondDateChangeRequest;
use App\Http\Requests\Face\StoreCandidatureRequest;
use App\Http\Resources\CandidatureResource;
use App\Http\Resources\FaceCandidatureResource;
use App\Mail\FaceConfirmedMail;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\User;
use App\Services\DateChange\MissionDateChangeService;
use App\Services\ImageContract\ImageContractService;
use App\Services\MissionEligibility;
use App\Services\MissionPaymentService;
use App\Services\Ugc\UgcPlaceRenouncement;
use App\Support\DateChangePayload;
use App\Support\UgcPrestation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class CandidatureController extends Controller
{
    public function __construct(
        private readonly MissionEligibility $eligibility,
    ) {}

    /**
     * List all candidatures for the authenticated Face.
     *
     * Returns paginated candidatures with mission and producer details.
     * Supports optional status filter via query parameter.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $face = $request->user()->userable;

        $query = Candidature::where('face_id', $face->id)
            ->with([
                'mission' => fn ($q) => $q->withPaidPaymentFlag()->withCount('candidatures')
                    ->when(config('image_contracts.enabled'), fn ($q) => $q->with('imageTerms')),
                'mission.producer' => fn ($q) => $q->withRatingAggregates(),
                'conversation',
                'shipment.receptionPhotos',
                'ugcDisputes',
                'deliverables',
                'paymentEntry',
                // Lot C8 : sa propre notation (can_rate / my_rating), 1 requête pour toute la page.
                'ratings' => fn ($q) => $q->where('rater_id', $request->user()->id),
            ])
            ->latest();

        // Autorisation d'image : conditions de la mission et contrat déjà signé (must_sign_image_contract).
        if (config('image_contracts.enabled')) {
            $query->with('imageContract');
        }

        // Optional status filter
        if ($request->query('status') === 'to_process') {
            // Lot D7 : candidatures où la Face doit agir maintenant (Candidature::toProcess).
            $query->toProcess();
        } elseif ($request->query('status') === 'active') {
            // Lot F4 : « En cours » = acceptée, confirmée ou en cours de mission.
            $query->whereIn('status', CandidatureStatus::active());
        } elseif ($request->has('status') && $request->status !== '') {
            $status = CandidatureStatus::tryFrom($request->status);
            if ($status) {
                $query->where('status', $status);
            }
        }

        $candidatures = $query->paginate(15);

        // Le colis et les livrables connaissent leur deal : ni échéance ni nature relue par ligne.
        $candidatures->getCollection()->each(
            fn (Candidature $candidature) => UgcPrestation::shareDealWithFollowUp($candidature),
        );

        return FaceCandidatureResource::collection($candidatures);
    }

    /**
     * Apply to a mission as a Face.
     *
     * Creates a candidature with status "pending" if:
     * - Mission is published and accepting candidatures
     * - Face hasn't already applied to this mission
     * - Face holds an active paid subscription (UGC: UGC_SUBSCRIPTION_REQUIRED,
     *   standard: SUBSCRIPTION_REQUIRED)
     * - Gender is compatible with the mission
     */
    public function store(StoreCandidatureRequest $request, Mission $mission): JsonResponse
    {
        // Check mission is published
        if ($mission->status !== MissionStatus::Published) {
            abort(404);
        }

        // is_active (3.0) : pas de nouvelle candidature vers un producteur désactivé.
        if (! $mission->hasActiveProducer()) {
            abort(404);
        }

        // Check mission is accepting candidatures (published + deadline not passed)
        if (! $mission->isAcceptingCandidatures()) {
            return response()->json([
                'error' => [
                    'code' => 'MISSION_CLOSED',
                    'message' => "Cette mission n'accepte plus de candidatures",
                ],
            ], 422);
        }

        // Get Face from authenticated user
        $face = $request->user()->userable;

        // Check if Face has already applied to this mission
        if (Candidature::where('face_id', $face->id)->where('mission_id', $mission->id)->exists()) {
            return response()->json([
                'error' => [
                    'code' => 'ALREADY_APPLIED',
                    'message' => 'Vous avez déjà postulé à cette mission',
                ],
            ], 422);
        }

        // Éligibilité (abonnement UGC / standard, puis genre) : source unique MissionEligibility (lot D8).
        // Après le check duplicate : une Face détentrice d'une candidature reçoit ALREADY_APPLIED, pas le paywall
        // (cohérent avec l'exception candidature de show()). Le booking direct reste ouvert à toutes les Faces.
        $eligibility = $this->eligibility->evaluate($face, $mission);

        if ($eligibility === MissionEligibility::UGC_SUSPENDED) {
            return response()->json(ErrorCodes::UgcSuspended->envelope(
                'Votre accès aux missions UGC est suspendu. Consultez la page Suspension UGC pour régulariser ou faire appel.'
            ), 403);
        }

        if ($eligibility === MissionEligibility::UGC_SUBSCRIPTION_REQUIRED) {
            return response()->json(
                ErrorCodes::UgcSubscriptionRequired->envelope(
                    'Postuler aux missions UGC est réservé aux Faces abonnées Pro ou Élite.'
                ),
                403
            );
        }

        // Candidatures standard réservées aux Faces abonnées (Starter et plus).
        if ($eligibility === MissionEligibility::SUBSCRIPTION_REQUIRED) {
            return response()->json(
                ErrorCodes::SubscriptionRequired->envelope(
                    'Postuler aux missions est réservé aux Faces abonnées (Starter et plus). Les Producteurs peuvent toujours vous réserver directement.',
                    ['pricing_url' => '/pricing']
                ),
                403
            );
        }

        if ($eligibility === MissionEligibility::GENDER_MISMATCH) {
            if ($face->sexe === null) {
                return response()->json([
                    'error' => [
                        'code' => 'gender_mismatch',
                        'message' => 'Veuillez compléter votre profil (genre) avant de postuler.',
                    ],
                ], 422);
            }

            return response()->json([
                'error' => [
                    'code' => 'gender_mismatch',
                    'message' => "Cette mission recherche un profil {$mission->genre_voulu->label()}. Votre profil ne correspond pas au genre requis.",
                ],
            ], 422);
        }

        // Create the candidature (status defaults to 'pending')
        $candidature = Candidature::create([
            'face_id' => $face->id,
            'mission_id' => $mission->id,
            'message_motivation' => $request->validated('message_motivation'),
        ]);

        // Notify producer of new candidature
        $mission->loadMissing('producer');
        $producerUser = User::where('userable_type', \App\Models\Producer::class)
            ->where('userable_id', $mission->producer_id)
            ->first();

        if ($producerUser) {
            try {
                Notification::create([
                    'user_id' => $producerUser->id,
                    'type' => 'new_candidature',
                    'data' => [
                        'message' => "Nouvelle candidature reçue pour la mission \"{$mission->titre}\"",
                        'mission_id' => $mission->id,
                        'url' => "/producer/missions/{$mission->uuid}?tab=candidatures",
                    ],
                ]);
            } catch (\Throwable) {
                // Non-fatal: notification failure should not block candidature creation
            }
        }

        return response()->json([
            'data' => new CandidatureResource($candidature),
            'message' => 'Candidature envoyée avec succès',
        ], 201);
    }

    /**
     * Réponse à un changement de date de mission : confirmer ou se retirer (sans pénalité).
     * Autorisation : RespondDateChangeRequest::authorize() ; gardes métier : MissionDateChangeService (422).
     */
    public function respondDateChange(RespondDateChangeRequest $request, Candidature $candidature, MissionDateChangeService $dateChanges): JsonResponse
    {
        $decision = (string) $request->validated('decision');

        $dateChanges->respond($candidature, $decision);

        /** @var Mission $mission */
        $mission = $candidature->mission()->firstOrFail();

        return response()->json([
            'data' => DateChangePayload::forFace($mission, $candidature, $request->user()),
            'message' => $decision === 'confirm'
                ? 'Votre participation à la nouvelle date est confirmée.'
                : 'Vous avez quitté la mission, sans pénalité.',
        ]);
    }

    /**
     * Confirm participation in a mission after candidature is accepted.
     *
     * Changes candidature status from "accepted" to "confirmed".
     * Only the Face who owns the candidature can confirm it.
     */
    public function confirm(ConfirmCandidatureRequest $request, Candidature $candidature): JsonResponse
    {
        $user = $request->user();

        // Verify user is a Face
        if ($user->userable_type !== Face::class) {
            abort(403, 'Accès réservé aux Faces');
        }

        $face = $user->userable;

        // Verify candidature belongs to this Face
        if ($candidature->face_id !== $face->id) {
            abort(403, 'Cette candidature ne vous appartient pas');
        }

        // Verify candidature is accepted
        if ($candidature->status !== CandidatureStatus::Accepted) {
            return response()->json([
                'error' => [
                    'code' => 'INVALID_STATUS',
                    'message' => 'Seules les candidatures acceptées peuvent être confirmées',
                ],
            ], 400);
        }

        // ugc-8-2 : une candidature UGC produit-seul est `Accepted` SANS MissionPayment
        // (acceptation gratuite). Elle se reconfirme via l'endpoint dédié `reconfirm` ;
        // la router ici tomberait sur le canary cash INVARIANT_VIOLATION (:218) en
        // faux positif. Garde explicite AVANT le lookup payment.
        $candidature->loadMissing('mission');
        if ($candidature->mission?->type_mission === MissionType::Ugc) {
            return response()->json(ErrorCodes::InvalidStatus->envelope(
                'Une candidature UGC se reconfirme via l\'endpoint dédié.'
            ), 422);
        }

        /** @var Mission $mission */
        $mission = $candidature->mission()->with('payment.entries')->firstOrFail();
        $missionPayment = $mission->payment;

        if (! $missionPayment || $missionPayment->status !== MissionPaymentStatus::Paid) {
            // FIX-20.2: under FIX-20.1's contract, an Accepted candidature always
            // points at a Paid payment. Reaching this branch signals a broken
            // invariant — log a greppable canary before returning.
            Log::warning('INVARIANT_VIOLATION: candidature accepted without paid payment', [
                'candidature_id' => $candidature->id,
                'mission_id' => $mission->id,
                'payment_id' => $missionPayment?->id,
                'payment_status' => $missionPayment?->status?->value,
            ]);

            return response()->json([
                'error' => [
                    'code' => 'PAYMENT_NOT_CONFIRMED',
                    'message' => 'Le paiement de la mission doit être confirmé avant de pouvoir confirmer votre participation',
                ],
            ], 422);
        }

        if (! $missionPayment->entries->contains('candidature_id', $candidature->id)) {
            return response()->json([
                'error' => [
                    'code' => 'NOT_IN_FINAL_SELECTION',
                    'message' => 'Cette candidature ne fait pas partie de la sélection finale du producteur',
                ],
            ], 422);
        }

        // Update status to confirmed — sous verrou (payment → entries → candidature, même ordre que
        // l'expiration B3) : une expiration concurrente ne doit pas être écrasée par cette confirmation.
        // Autorisation d'image : la Face signe en confirmant. Le code se vérifie dans la transaction,
        // avant d'écrire le statut ; l'échec est levé APRÈS le commit (sinon le compteur de
        // tentatives serait annulé avec la transaction).
        $failure = null;
        $contractId = null;

        $confirmed = DB::transaction(function () use ($request, $user, $candidature, $missionPayment, &$failure, &$contractId): bool {
            app(MissionPaymentService::class)->lockCashSelection($missionPayment->id);

            /** @var Candidature $locked */
            $locked = Candidature::query()->lockForUpdate()->findOrFail($candidature->id);

            if ($locked->status !== CandidatureStatus::Accepted) {
                return false;
            }

            $signed = app(ImageContractService::class)->signForCandidature(
                $locked,
                $user,
                $request->validated('signature'),
                $request->userAgent(),
            );
            if ($signed instanceof SignatureCodeException) {
                $failure = $signed;

                return false;
            }
            $contractId = $signed?->id;

            $locked->status = CandidatureStatus::Confirmed;
            $locked->save();

            return true;
        });

        if ($failure !== null) {
            throw $failure;
        }

        if (! $confirmed) {
            return response()->json([
                'error' => [
                    'code' => 'INVALID_STATUS',
                    'message' => 'Seules les candidatures acceptées peuvent être confirmées',
                ],
            ], 409);
        }

        $candidature->refresh();

        if ($contractId !== null) {
            app(ImageContractService::class)->queuePdf($contractId);
        }
        if (config('image_contracts.enabled')) {
            $candidature->load('imageContract', 'mission.imageTerms');
        }

        // Notify the producer that this face confirmed
        $producerUser = User::where('userable_type', Producer::class)
            ->where('userable_id', $mission->producer_id)
            ->first();

        if ($producerUser) {
            try {
                Notification::create([
                    'user_id' => $producerUser->id,
                    'type' => 'face_confirmed_participation',
                    'data' => [
                        'message' => $face->prenom.' a confirmé sa participation à la mission "'.$mission->titre.'".',
                        'mission_id' => $mission->id,
                        'candidature_id' => $candidature->id,
                        'url' => "/producer/missions/{$mission->uuid}?tab=candidatures",
                    ],
                ]);
            } catch (\Throwable) {
                // Non-fatal: confirmation is already persisted
            }

            // FIX-24.3: best-effort confirmation email to Producer.
            // Non-fatal: confirmation + in-app notification remain the source of truth.
            try {
                $mission->loadMissing('producer');
                $producer = $mission->producer;
                $producerEmail = trim((string) $producerUser->email);

                if ($producer instanceof Producer && $producerEmail !== '') {
                    Mail::to($producerEmail)->queue(
                        new FaceConfirmedMail(
                            producer: $producer,
                            face: $face,
                            mission: $mission,
                        )
                    );
                }
            } catch (\Throwable $e) {
                Log::warning('FaceConfirmedMail queue failed', [
                    'candidature_id' => $candidature->id,
                    'mission_id' => $mission->id,
                    'producer_user_id' => $producerUser->id,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        // Check if all selected faces have now confirmed → move candidatures to in_progress
        app(MissionPaymentService::class)->startConfirmedCandidaturesIfNonePending($missionPayment);

        return response()->json([
            'data' => new CandidatureResource($candidature),
            'message' => 'Participation confirmée',
        ]);
    }

    /**
     * Reconfirm participation in a UGC mission after the Producer accepted (ugc-8-2, D-8.2.d).
     *
     * Changes candidature status from "accepted" to "confirmed". SÉPARÉ du confirm
     * cash standard (qui exige un MissionPayment Paid, absent en UGC produit-seul).
     * Le 2ᵉ oui de la Face arme le tunnel : dispatch UgcMissionDealAccepted (event
     * REPURPOSÉ, D-8.2.e) ⇒ le Producteur est notifié de préparer l'expédition.
     */
    public function reconfirm(ConfirmCandidatureRequest $request, Candidature $candidature): JsonResponse
    {
        $user = $request->user();

        // Verify user is a Face
        if ($user->userable_type !== Face::class) {
            abort(403, 'Accès réservé aux Faces');
        }

        $face = $user->userable;

        // Verify candidature belongs to this Face
        if ($candidature->face_id !== $face->id) {
            abort(403, 'Cette candidature ne vous appartient pas');
        }

        // La reconfirmation directe est réservée à l'UGC (le standard passe par confirm).
        $candidature->loadMissing('mission');
        if ($candidature->mission?->type_mission !== MissionType::Ugc) {
            return response()->json(ErrorCodes::InvalidStatus->envelope(
                'La reconfirmation directe est réservée aux missions UGC.'
            ), 422);
        }

        // Verify candidature is accepted
        if ($candidature->status !== CandidatureStatus::Accepted) {
            return response()->json(ErrorCodes::InvalidStatus->envelope(
                $candidature->mission->isPrestation()
                    ? 'Seule une place acceptée peut être confirmée.'
                    : 'Seules les candidatures acceptées peuvent être reconfirmées.'
            ), 422);
        }

        // ugc-8-4 (D-8.4.l) : une candidature hybride ne se reconfirme que si son escrow est
        // Locked (paiement confirmé par le webhook). Défense — en nominal une candidature
        // hybride n'est `accepted` que via le webhook qui locke l'escrow, donc la garde tient
        // toujours ; c'est un filet. Produit-seul (pas d'entry) : inchangé. La garde
        // type_mission ci-dessus (:350) garantit déjà mission non-null ⇒ `->`.
        if ($candidature->mission->type_compensation === CompensationType::Hybrid
            && $candidature->paymentEntry?->escrow_status !== EscrowStatus::Locked) {
            return response()->json(ErrorCodes::InvalidStatus->envelope(
                'Le règlement de cette candidature n\'est pas finalisé.'
            ), 422);
        }

        // Autorisation d'image : la Face signe en reconfirmant (même patron que confirm).
        $failure = null;
        $contractId = null;

        $confirmed = DB::transaction(function () use ($request, $user, $candidature, &$failure, &$contractId): ?Candidature {
            /** @var Candidature $locked */
            $locked = Candidature::where('id', $candidature->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== CandidatureStatus::Accepted) {
                return null; // idempotence : une requête concurrente a déjà reconfirmé
            }

            // Avant la signature : un code reçu par e-mail ne se consomme pas sur une place perdue.
            $candidature->mission->assertPrestationPeriodNotOver('cette place ne peut plus être confirmée.');

            $signed = app(ImageContractService::class)->signForCandidature(
                $locked,
                $user,
                $request->validated('signature'),
                $request->userAgent(),
            );
            if ($signed instanceof SignatureCodeException) {
                $failure = $signed;

                return null;
            }
            $contractId = $signed?->id;

            $locked->update(['status' => CandidatureStatus::Confirmed, 'confirmed_at' => now()]);

            // Prestation (#335) : rien ne s'expédie, le deal attend le passage de la Face dès maintenant.
            if ($candidature->mission->isPrestation()) {
                $locked->shipment()->create(['tunnel_status' => UgcTunnelStatus::AwaitingVisit]);
            }

            return $locked;
        });

        if ($failure !== null) {
            throw $failure;
        }

        if ($confirmed === null) {
            return response()->json(ErrorCodes::InvalidStatus->envelope(
                $candidature->mission->isPrestation()
                    ? 'Cette place n\'est plus à confirmer.'
                    : 'Cette candidature a déjà été reconfirmée.'
            ), 422);
        }

        if ($contractId !== null) {
            app(ImageContractService::class)->queuePdf($contractId);
        }
        if (config('image_contracts.enabled')) {
            $confirmed->load('imageContract', 'mission.imageTerms');
        }

        // Post-commit : le deal est ON, le Producteur doit expédier (D-8.2.e, event REPURPOSÉ).
        UgcMissionDealAccepted::dispatch($confirmed);

        // Prestation : le suivi, la date pour renoncer et l'adresse exacte partent avec la réponse.
        $isPrestation = $candidature->mission->isPrestation();
        if ($isPrestation) {
            $confirmed->loadMissing(['mission', 'shipment']);
            UgcPrestation::shareDealWithFollowUp($confirmed);
        }

        return response()->json([
            'data' => new CandidatureResource($confirmed),
            'message' => $isPrestation
                ? 'Place confirmée. Fixez votre créneau dans la conversation.'
                : 'Participation reconfirmée — le producteur va expédier le produit',
        ]);
    }

    /**
     * Renonce à une place confirmée d'une mission prestation, sans sanction jusqu'au dernier jour prévu (#337).
     * Conditions relues sous verrou par UgcPlaceRenouncement. Le refus avant confirmation passe par cancel.
     *
     * POST /api/v1/face/candidatures/{candidature}/renounce
     */
    public function renounce(Request $request, Candidature $candidature, UgcPlaceRenouncement $renouncement): JsonResponse
    {
        $user = $request->user();

        if ($user->userable_type !== Face::class) {
            abort(403, 'Accès réservé aux Faces');
        }
        if ($candidature->face_id !== $user->userable->id) {
            abort(403, 'Cette candidature ne vous appartient pas');
        }

        $refusal = $renouncement->renounce($candidature);
        if ($refusal !== null) {
            return response()->json($refusal['code']->envelope($refusal['message']), 422);
        }

        return response()->json(['message' => 'Vous avez renoncé à votre place.']);
    }

    /**
     * Cancel a pending candidature (withdraw application).
     *
     * Changes candidature status from "pending" to "cancelled".
     * Only the Face who owns the candidature can cancel it.
     */
    public function cancel(Request $request, Candidature $candidature): JsonResponse
    {
        $user = $request->user();

        // Verify user is a Face
        if ($user->userable_type !== Face::class) {
            abort(403, 'Accès réservé aux Faces');
        }

        $face = $user->userable;

        // Verify candidature belongs to this Face
        if ($candidature->face_id !== $face->id) {
            abort(403, 'Cette candidature ne vous appartient pas');
        }

        // ugc-8-4 (D-8.4.h) / ugc-9-1 (D-9.1.k) : décline d'une candidature hybride payée
        // (accepted, escrow Locked) → dénouement complet via unwindUgcCandidatureSlot (refund
        // Producteur du net escrow + candidature Cancelled + RÉOUVERTURE du slot). Les autres
        // cas (produit-seul accepted, pending) tombent sur la garde pending-only ci-dessous. Une
        // candidature confirmed/en tunnel ne se décline pas ici — c'est le chemin deadline/suspension.
        $candidature->loadMissing('mission');
        if ($candidature->status === CandidatureStatus::Accepted
            && $candidature->mission?->type_compensation === CompensationType::Hybrid) {
            app(MissionPaymentService::class)->unwindUgcCandidatureSlot($candidature, PlaceClosedReason::FaceDeclined);

            return response()->json([
                'message' => 'Candidature annulée — le producteur a été remboursé.',
            ]);
        }

        $payments = app(MissionPaymentService::class);

        // Face sélectionnée dans une sélection cash en attente de paiement : on règle / réinitialise
        // la sélection AVANT tout verrou (appel FedaPay). Réinitialisée → le retrait se poursuit ;
        // checkout récent, payé ou invérifiable → refus. Non sélectionnée : retrait inchangé.
        $payment = $candidature->status === CandidatureStatus::Pending
            ? $payments->pendingCashPaymentFor($candidature)
            : null;

        if ($payment !== null) {
            $outcome = $payments->settleOrResetPendingSelection($payment, 'face_withdrew_during_payment', respectOpenCheckout: true);

            $refusal = match ($outcome) {
                MissionPaymentService::SELECTION_IN_FLIGHT => 'Le producteur est en train de payer sa sélection. Réessayez dans une heure.',
                MissionPaymentService::SELECTION_UNVERIFIABLE => 'Impossible de vérifier le paiement pour le moment, réessayez dans quelques minutes.',
                MissionPaymentService::SELECTION_SETTLED => 'Le producteur vient de finaliser le paiement : votre candidature est retenue. Confirmez votre participation depuis vos candidatures.',
                default => null,
            };

            if ($refusal !== null) {
                return response()->json(ErrorCodes::InvalidStatus->envelope($refusal), 422);
            }
        }

        // Sous verrou : relit la candidature (une approbation concurrente peut l'avoir fait
        // avancer) puis applique les gardes et l'annulation de façon atomique.
        $blocked = DB::transaction(function () use ($candidature, $payments): ?JsonResponse {
            // Ordre de verrous (aligné sur markAsPaid) : payment → entries → mission → candidature.
            $stillPending = $payments->pendingCashPaymentFor($candidature);
            if ($stillPending !== null) {
                $payments->lockCashSelection($stillPending->id);
            }
            Mission::query()->lockForUpdate()->find($candidature->mission_id);

            /** @var Candidature $locked */
            $locked = Candidature::query()->lockForUpdate()->findOrFail($candidature->id);

            // Verify candidature is pending
            if ($locked->status !== CandidatureStatus::Pending) {
                return response()->json(
                    ErrorCodes::InvalidStatus->envelope('Seules les candidatures en attente peuvent être annulées.'),
                    400
                );
            }

            // Fail-closed : la candidature figure encore dans une sélection cash en attente de
            // paiement (reset impossible : checkout repris en parallèle, sélection confirmée
            // entre-temps) → le Producteur paierait une place sans Face. Lecture verrouillante :
            // une sélection commitée après la première lecture de cette transaction doit être vue.
            if ($payments->pendingCashPaymentFor($locked, lockingRead: true) !== null) {
                return response()->json(ErrorCodes::InvalidStatus->envelope(
                    'Le producteur est en train de payer sa sélection. Réessayez dans une heure.'
                ), 422);
            }

            // ugc-9-1 (D-9.1.j) : une candidature hybride Pending peut porter une entry escrow
            // Pending in-flight (paiement Producteur initié, webhook pas encore confirmé). On la
            // markFailed (supprime l'entry → libère le slot in-flight) AVANT le flip Cancelled.
            $locked->unsetRelation('paymentEntry');
            $entry = $locked->paymentEntry;
            if ($entry !== null && $entry->escrow_status === EscrowStatus::Pending) {
                $payments->markUgcMissionCandidatureFailed($entry, 'face_cancelled_pending');
            }

            $locked->update(['status' => CandidatureStatus::Cancelled]);

            return null;
        }, 3);

        if ($blocked !== null) {
            return $blocked;
        }

        return response()->json([
            'message' => 'Candidature annulée avec succès.',
        ]);
    }
}
