<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\LoadsBookingDetail;
use App\Http\Controllers\Api\V1\Concerns\LoadsProducerMissionDetail;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ugc\ResubmitPriceReviewRequest;
use App\Http\Resources\BookingResource;
use App\Http\Resources\MissionResource;
use App\Models\Booking;
use App\Models\Mission;
use App\Services\FreedPlaceService;
use App\Services\MissionSummaryService;
use App\Services\Ugc\PriceReviewService;
use Illuminate\Http\JsonResponse;

/**
 * Le Producteur corrige et renvoie une demande UGC retenue par la vérification de prix (#316).
 */
class UgcPriceReviewController extends Controller
{
    use LoadsBookingDetail;
    use LoadsProducerMissionDetail;

    public function __construct(
        private readonly PriceReviewService $priceReviews,
        private readonly FreedPlaceService $freedPlaces,
        private readonly MissionSummaryService $summaries,
    ) {}

    public function resubmitBooking(ResubmitPriceReviewRequest $request, Booking $booking): JsonResponse
    {
        /** @var Booking $booking */
        $booking = $this->priceReviews->resubmit($booking, $this->changes($request), $request->priceProofs());

        return response()->json([
            'data' => new BookingResource($this->withFullDetail($booking, $request->user())),
            'message' => $this->message($booking),
        ]);
    }

    public function resubmitMission(ResubmitPriceReviewRequest $request, Mission $mission): JsonResponse
    {
        /** @var Mission $mission */
        $mission = $this->priceReviews->resubmit($mission, $this->changes($request), $request->priceProofs());

        $this->loadDetailAttributes($mission, $this->freedPlaces, $this->summaries);

        return response()->json([
            'data' => new MissionResource($mission),
            'message' => $this->message($mission),
        ]);
    }

    /**
     * @return array{valeur_produit?: int|null, description?: string|null, prestation_description?: string|null}
     */
    private function changes(ResubmitPriceReviewRequest $request): array
    {
        $value = $request->validated('valeur_produit');
        $description = $request->validated('description');
        $prestation = $request->validated('prestation_description');

        return [
            'valeur_produit' => $value === null ? null : (int) $value,
            'description' => $description === null ? null : (string) $description,
            'prestation_description' => $prestation === null ? null : (string) $prestation,
        ];
    }

    private function message(Booking|Mission $owner): string
    {
        return $owner->isHeldForPriceReview()
            ? "Demande renvoyée\u{00A0}: un administrateur la vérifie."
            : 'Demande renvoyée.';
    }
}
