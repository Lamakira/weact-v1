<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Face;

use App\Enums\ErrorCodes;
use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Mission\FilterMissionsRequest;
use App\Http\Resources\CandidatureResource;
use App\Http\Resources\MissionResource;
use App\Models\Candidature;
use App\Models\Mission;
use App\Services\FaceEntitlementService;
use App\Services\MissionEligibility;
use App\Support\DateChangePayload;
use App\Support\UgcPrestation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MissionController extends Controller
{
    public function __construct(
        private readonly FaceEntitlementService $entitlement,
        private readonly MissionEligibility $eligibility,
    ) {}

    /**
     * Display a specific published mission available for Faces.
     * Returns 404 if mission doesn't exist or is not published.
     * Also returns the Face's candidature for this mission if they have applied.
     */
    public function show(Request $request, Mission $mission): JsonResponse
    {
        $mission->load(['producer', 'productPhotos']);
        // Autorisation d'image : les conditions sont visibles avant de candidater.
        if (config('image_contracts.enabled')) {
            $mission->load('imageTerms');
        }

        $face = $request->user()->userable;
        $candidature = Candidature::where('face_id', $face->id)
            ->where('mission_id', $mission->id)
            ->first();

        // Preuve de prix (#315) : UGC seulement, et seulement quand le chat de la Face est ouvert (une
        // preuve peut porter un contact). Aucune requête de plus pour une mission standard.
        if ($mission->type_mission === MissionType::Ugc && $candidature?->canAccessChat()) {
            $mission->load('priceProofs');
        }

        // Allow viewing if mission is published OR if the face has a candidature on it
        if ($mission->status !== MissionStatus::Published && ! $candidature) {
            abort(404);
        }

        // is_active (3.0) : mission d'un producteur désactivé invisible — sauf
        // candidature existante (suivi d'engagement, parité exception ci-dessus).
        if (! $candidature && ! $mission->hasActiveProducer()) {
            abort(404);
        }

        // Gate UGC (FR5) : détail réservé aux Faces abonnées, sauf candidature existante
        $ugcDenial = ($mission->type_mission === MissionType::Ugc && ! $candidature)
            ? $this->entitlement->ugcDenialReason($face)
            : null;
        if ($ugcDenial === FaceEntitlementService::UGC_DENIAL_SUSPENDED) {
            return response()->json(ErrorCodes::UgcSuspended->envelope(
                'Votre accès aux missions UGC est suspendu. Consultez la page Suspension UGC pour régulariser ou faire appel.'
            ), 403);
        }
        if ($ugcDenial !== null) {
            return response()->json(
                ErrorCodes::UgcSubscriptionRequired->envelope(
                    "L'accès aux missions UGC est réservé aux Faces abonnées Pro ou Élite."
                ),
                403
            );
        }

        // 3.3 (AC8) : la Face engagée voit son tracking — CandidatureResource
        // expose `shipment` via whenLoaded depuis 3.1, il suffit de le charger.
        // Page mission Face (lot C5) : `conversation` pour le bouton chat ; la mission déjà chargée est
        // rattachée à la candidature (confirmation_deadline en dépend, sans requête supplémentaire).
        // Lot C8 : sa propre notation du producteur (can_rate / my_rating), contrainte au rater.
        $candidature?->loadMissing([
            'shipment.receptionPhotos',
            'ugcDisputes',
            'deliverables',
            'paymentEntry',
            'conversation',
            'ratings' => fn ($q) => $q->where('rater_id', $request->user()->id),
        ]);
        if (config('image_contracts.enabled')) {
            $candidature?->loadMissing('imageContract');
        }
        $candidature?->setRelation('mission', $mission);
        if ($candidature !== null) {
            UgcPrestation::shareDealWithFollowUp($candidature);
        }
        // Changement de date : null sans ligne de réponse pour sa candidature.
        $mission->setAttribute('date_change', $candidature !== null
            ? DateChangePayload::forFace($mission, $candidature, $request->user())
            : null);

        return response()->json([
            'data' => new MissionResource($mission),
            'candidature' => $candidature ? new CandidatureResource($candidature) : null,
        ]);
    }

    /**
     * Display a paginated listing of published missions available for Faces.
     * Shows only published missions, ordered by most recent first.
     * Paginated with 12 missions per page.
     * Supports optional filtering by lieu, budget, date_tournage, and type_mission.
     */
    public function index(FilterMissionsRequest $request): JsonResponse
    {
        $face = $request->user()->userable;

        $missions = Mission::where('status', MissionStatus::Published)
            ->where('type_mission', '!=', MissionType::Ugc->value)
            ->whereProducerActive()
            ->notExpired() // exclut les missions obsolètes (date limite candidature / tournage passée)
            ->when($request->lieu, function ($q, $lieu) {
                // Escape LIKE wildcards to prevent pattern injection
                $escaped = str_replace(['%', '_'], ['\%', '\_'], $lieu);

                return $q->where('lieu', 'like', "%{$escaped}%");
            })
            ->when($request->budget_min, fn ($q, $min) => $q->where('budget', '>=', $min))
            ->when($request->budget_max, fn ($q, $max) => $q->where('budget', '<=', $max))
            ->when($request->date_tournage, fn ($q, $date) => $q->where('date_tournage', '>=', $date))
            ->when($request->type_mission, fn ($q, $type) => $q->where('type_mission', $type))
            ->with(['producer' => fn ($q) => $q->withRatingAggregates()])
            ->withPaidPaymentFlag()
            ->withCount('candidatures');

        // Lot D8 : genre incompatible en fin de liste (tri SQL → pagination juste), ordre existant conservé par groupe.
        $missions = $this->eligibility->orderGenderMismatchLast($missions, $face)
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->paginate(12);

        // Lot D8 : « déjà candidaté » + éligibilité par mission, une seule requête pour la page.
        $this->eligibility->annotate($face, $missions->getCollection());

        $response = MissionResource::collection($missions)->response()->getData(true);

        // Add message for empty state
        if ($missions->isEmpty()) {
            // Different message when filters are applied
            $hasFilters = $request->lieu || $request->budget_min || $request->budget_max
                || $request->date_tournage || $request->type_mission;

            $response['message'] = $hasFilters
                ? 'Aucune mission ne correspond à vos critères'
                : 'Aucune mission disponible pour le moment';
        }

        return response()->json($response);
    }
}
