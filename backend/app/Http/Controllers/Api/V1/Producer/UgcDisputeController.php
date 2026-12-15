<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Producer;

use App\Enums\ErrorCodes;
use App\Enums\UgcDisputeReason;
use App\Enums\UgcDisputeType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ugc\ContestReceptionRequest;
use App\Http\Resources\UgcDisputeContextResource;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\UgcDispute;
use App\Services\Ugc\UgcDisputeEligibility;
use App\Services\Ugc\UgcDisputeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Litiges UGC ouverts par le Producteur du deal : contestation de la réception.
 */
class UgcDisputeController extends Controller
{
    public function __construct(
        private readonly UgcDisputeService $disputes,
    ) {}

    public function storeForBooking(ContestReceptionRequest $request, Booking $booking): JsonResponse
    {
        return $this->contest($request, $booking);
    }

    public function storeForCandidature(ContestReceptionRequest $request, Candidature $candidature): JsonResponse
    {
        return $this->contest($request, $candidature);
    }

    private function contest(ContestReceptionRequest $request, Booking|Candidature $deal): JsonResponse
    {
        Gate::authorize('contest', [UgcDispute::class, $deal]);

        $result = $this->disputes->open(
            $deal,
            UgcDisputeType::ReceptionContested,
            $request->user(),
            UgcDisputeReason::from($request->string('reason')->toString()),
            $request->string('message')->toString(),
        );

        if ($result['dispute'] === null) {
            return response()->json(
                ErrorCodes::InvalidStatus->envelope(
                    $this->refusalMessage($result['outcome']),
                    ['blocked_reason' => $result['outcome']],
                ),
                422
            );
        }

        return response()->json([
            'data' => UgcDisputeContextResource::forViewer($deal->load(['shipment', 'ugcDisputes']), $request->user()),
            'message' => 'Votre contestation est envoyée.',
        ], 201);
    }

    private function refusalMessage(string $blockedReason): string
    {
        return match ($blockedReason) {
            UgcDisputeEligibility::WINDOW_EXPIRED => sprintf(
                'Le délai de %d h pour contester cette réception est passé.',
                (int) config('ugc.reception_contest_hours', 72),
            ),
            UgcDisputeEligibility::ALREADY_USED => 'Vous avez déjà contesté cette réception. Une seule contestation est possible par deal.',
            UgcDisputeEligibility::RECORDED_BY_ADMIN => 'Un administrateur a enregistré cette réception : elle ne peut pas être contestée.',
            UgcDisputeEligibility::NOT_RECEIVED_YET => 'La Face n\'a pas encore confirmé la réception du produit.',
            default => 'Ce deal est terminé : sa réception ne peut plus être contestée.',
        };
    }
}
