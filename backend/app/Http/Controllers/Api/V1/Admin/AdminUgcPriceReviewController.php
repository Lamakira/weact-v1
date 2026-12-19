<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\BookingStatus;
use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Enums\PriceReviewStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DecideUgcPriceReviewRequest;
use App\Http\Requests\Admin\RefuseUgcPriceReviewRequest;
use App\Http\Resources\AdminUgcPriceReviewResource;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Mission;
use App\Services\Ugc\PriceReviewService;
use App\Services\Ugc\UgcCreationGate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Demandes UGC envoyées sans preuve de prix, à vérifier (#316). Accès superadmin et admin (groupe
 * admin.role). Une décision sur une demande déjà tranchée, annulée ou supprimée est refusée
 * (PRICE_REVIEW_ALREADY_DECIDED) ; une décision sur une demande qui a changé depuis l'affichage
 * aussi (PRICE_REVIEW_STALE, 409).
 */
class AdminUgcPriceReviewController extends Controller
{
    public function __construct(
        private readonly PriceReviewService $priceReviews,
    ) {}

    /**
     * Bookings et missions en attente, de la plus récente à la plus ancienne. Pas de pagination : la
     * file est courte et la page passe d'une demande à l'autre sans requête.
     */
    public function index(Request $request): JsonResponse
    {
        $bookings = $this->pendingBookings()
            ->with(['producer.userable', 'face.userable', 'priceProofs'])
            ->get();

        $missions = $this->pendingMissions()
            ->with(['producer.user', 'priceProofs'])
            ->get();

        /** @var list<Booking|Mission> $requests */
        $requests = [...$bookings->all(), ...$missions->all()];
        usort($requests, fn (Booking|Mission $a, Booking|Mission $b): int => [$b->updated_at, $b->id] <=> [$a->updated_at, $a->id]);

        $this->withProvenGaps($requests);

        return response()->json([
            'data' => AdminUgcPriceReviewResource::collection(new Collection($requests))->resolve($request),
            'meta' => ['total' => count($requests)],
        ]);
    }

    /** Compteur du menu : appelé à chaque chargement du back-office, sans charger les demandes. */
    public function count(): JsonResponse
    {
        return response()->json(['data' => ['open' => $this->pendingBookings()->count() + $this->pendingMissions()->count()]]);
    }

    public function showBooking(Request $request, Booking $booking): JsonResponse
    {
        return $this->detail($request, $booking->load(['producer.userable', 'face.userable', 'priceProofs']));
    }

    public function showMission(Request $request, Mission $mission): JsonResponse
    {
        return $this->detail($request, $mission->load(['producer.user', 'priceProofs']));
    }

    public function approveBooking(DecideUgcPriceReviewRequest $request, Booking $booking): JsonResponse
    {
        return $this->approve($request, $booking);
    }

    public function approveMission(DecideUgcPriceReviewRequest $request, Mission $mission): JsonResponse
    {
        return $this->approve($request, $mission);
    }

    public function refuseBooking(RefuseUgcPriceReviewRequest $request, Booking $booking): JsonResponse
    {
        return $this->refuse($request, $booking);
    }

    public function refuseMission(RefuseUgcPriceReviewRequest $request, Mission $mission): JsonResponse
    {
        return $this->refuse($request, $mission);
    }

    /** @return Builder<Booking> */
    private function pendingBookings(): Builder
    {
        return Booking::query()
            ->where('price_review_status', PriceReviewStatus::Pending->value)
            ->where('status', BookingStatus::Pending->value)
            ->whereNull('commission_paid_at');
    }

    /** @return Builder<Mission> */
    private function pendingMissions(): Builder
    {
        return Mission::query()
            ->where('price_review_status', PriceReviewStatus::Pending->value)
            ->where('type_mission', MissionType::Ugc->value)
            ->whereIn('status', [MissionStatus::Draft->value, MissionStatus::PendingPayment->value])
            ->whereNull('commission_paid_at');
    }

    private function approve(DecideUgcPriceReviewRequest $request, Booking|Mission $owner): JsonResponse
    {
        /** @var Admin $admin */
        $admin = $request->user();
        $approved = $this->priceReviews->approve($owner, $admin, $request->string('version')->toString());

        return response()->json([
            'data' => ['id' => $approved->uuid, 'price_review_status' => $approved->price_review_status?->value],
            'message' => 'Demande validée.',
        ]);
    }

    private function refuse(RefuseUgcPriceReviewRequest $request, Booking|Mission $owner): JsonResponse
    {
        /** @var Admin $admin */
        $admin = $request->user();
        $refused = $this->priceReviews->refuse($owner, $admin, $request->string('note')->toString(), $request->string('version')->toString());

        return response()->json([
            'data' => ['id' => $refused->uuid, 'price_review_status' => $refused->price_review_status?->value],
            'message' => 'Demande refusée. Le Producteur a reçu le motif.',
        ]);
    }

    private function detail(Request $request, Booking|Mission $owner): JsonResponse
    {
        if (! $owner->price_proof_required || $owner->price_review_status === null) {
            abort(404);
        }

        $this->withProvenGaps([$owner]);

        return response()->json([
            'data' => (new AdminUgcPriceReviewResource($owner))->resolve($request),
        ]);
    }

    /**
     * Écarts prouvés du Producteur sur les 12 derniers mois (signalements de fiabilité classés
     * « prouvé » par l'admin, #317).
     *
     * @param  list<Booking|Mission>  $requests
     */
    private function withProvenGaps(array $requests): void
    {
        $userIds = [];
        foreach ($requests as $owner) {
            $userIds[$owner->id.$owner::class] = $this->producerUserId($owner);
        }

        $counts = [];
        $known = array_values(array_unique(array_filter($userIds)));
        if ($known !== []) {
            $counts = UgcCreationGate::countedGapsQuery()
                ->whereIn('producer_user_id', $known)
                ->groupBy('producer_user_id')
                ->selectRaw('producer_user_id, COUNT(*) as total')
                ->pluck('total', 'producer_user_id')
                ->all();
        }

        foreach ($requests as $owner) {
            $userId = $userIds[$owner->id.$owner::class];
            $owner->setAttribute('proven_gaps', $userId === null ? 0 : (int) ($counts[$userId] ?? 0));
        }
    }

    private function producerUserId(Booking|Mission $owner): ?int
    {
        return $owner instanceof Booking ? $owner->producer_id : $owner->producer?->user?->id;
    }
}
