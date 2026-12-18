<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Face;

use App\Enums\ErrorCodes;
use App\Enums\UgcDisputeType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ugc\ReportNotReceivedRequest;
use App\Http\Resources\UgcDisputeContextResource;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\UgcDispute;
use App\Services\Ugc\UgcDisputeEligibility;
use App\Services\Ugc\UgcDisputeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Litige UGC ouvert par la Face du deal : produit non reçu. Il n'a pas de retrait manuel, il se
 * ferme quand elle confirme la réception.
 */
class UgcDisputeController extends Controller
{
    public function __construct(
        private readonly UgcDisputeService $disputes,
        private readonly UgcDisputeEligibility $eligibility,
    ) {}

    public function storeForBooking(ReportNotReceivedRequest $request, Booking $booking): JsonResponse
    {
        return $this->report($request, $booking);
    }

    public function storeForCandidature(ReportNotReceivedRequest $request, Candidature $candidature): JsonResponse
    {
        return $this->report($request, $candidature);
    }

    private function report(ReportNotReceivedRequest $request, Booking|Candidature $deal): JsonResponse
    {
        Gate::authorize('report', [UgcDispute::class, $deal]);

        $result = $this->disputes->open(
            $deal,
            UgcDisputeType::ProductNotReceived,
            $request->user(),
            null,
            $request->string('message')->toString(),
        );
        $deal->load(['shipment', 'ugcDisputes']);

        if ($result['dispute'] === null) {
            return response()->json(
                ErrorCodes::InvalidStatus->envelope(
                    $this->refusalMessage($result['outcome'], $deal),
                    ['blocked_reason' => $result['outcome']],
                ),
                422
            );
        }

        return response()->json([
            'data' => UgcDisputeContextResource::forViewer($deal, $request->user()),
            'message' => 'Votre signalement est envoyé.',
        ], 201);
    }

    private function refusalMessage(string $blockedReason, Booking|Candidature $deal): string
    {
        return match ($blockedReason) {
            UgcDisputeEligibility::TOO_EARLY => sprintf(
                'Vous pourrez signaler un produit non reçu à partir du %s.',
                $this->reportableFrom($deal),
            ),
            UgcDisputeEligibility::ALREADY_USED => 'Vous avez déjà signalé ce produit comme non reçu. Un seul signalement est possible par deal.',
            UgcDisputeEligibility::OTHER_DISPUTE_OPEN => UgcDisputeEligibility::OTHER_DISPUTE_OPEN_MESSAGE,
            UgcDisputeEligibility::ALREADY_RECEIVED => "La réception de ce produit est déjà enregistrée\u{00A0}: il ne peut plus être signalé comme non reçu.",
            default => $deal->shipment?->shipped_at === null
                ? 'Aucun produit n\'a encore été expédié pour ce deal.'
                : "Ce deal est terminé\u{00A0}: son produit ne peut plus être signalé comme non reçu.",
        };
    }

    private function reportableFrom(Booking|Candidature $deal): string
    {
        return (string) $this->eligibility->report($deal)['available_at']
            ?->copy()
            ->setTimezone((string) config('app.business_timezone'))
            ->locale('fr')
            ->isoFormat('D MMMM YYYY [à] HH:mm');
    }
}
