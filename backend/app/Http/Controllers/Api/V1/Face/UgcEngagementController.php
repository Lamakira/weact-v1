<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Face;

use App\Enums\ErrorCodes;
use App\Enums\PriceValueAnswer;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ugc\ConfirmReceiptRequest;
use App\Http\Resources\ShipmentResource;
use App\Models\Shipment;
use App\Services\Ugc\UgcDisputeEligibility;
use App\Services\Ugc\UgcShipmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class UgcEngagementController extends Controller
{
    private const VALUE_ANSWER_REQUIRED = 'Dites si la valeur annoncée correspond au produit reçu.';

    public function __construct(
        private readonly UgcShipmentService $shipmentService,
        private readonly UgcDisputeEligibility $eligibility,
    ) {}

    /**
     * « Produit reçu » (FR6 étape 4, story 3.3) : la Face confirme la
     * réception — recu_le est figé, le tunnel passe `received`, le chrono
     * Unboxing démarre (deadline dérivée, D-3.3.a). Pas de gate canAccessUgc :
     * une Face engagée continue son tunnel (D-3.3.e).
     *
     * Spec réception : 1-2 photos du produit reçu obligatoires (validées par
     * ConfirmReceiptRequest, puis stockées en privé kind='reception' DANS la
     * transaction de markReceived). Ordre des gardes : ConfirmReceiptRequest
     * authorize() vérifie « est une Face » ET l'ownership (403) AVANT la
     * validation des photos (422) — un non-owner ne persiste jamais rien et
     * n'apprend pas le contrat photos ; le Gate ci-dessous est une
     * défense-en-profondeur redondante.
     */
    public function confirmReceipt(ConfirmReceiptRequest $request, Shipment $shipment): JsonResponse
    {
        Gate::authorize('confirmReceipt', $shipment);

        $result = $this->shipmentService->markReceived(
            $shipment,
            array_values($request->file('reception_photos', [])),
            $request->enum('value_answer', PriceValueAnswer::class),
        );

        return match ($result['outcome']) {
            'received' => response()->json([
                'data' => new ShipmentResource($result['shipment']->load('receptionPhotos')),
                'message' => 'Réception confirmée — le chrono Unboxing démarre',
            ]),
            'already' => response()->json(
                ErrorCodes::AlreadyReceived->envelope($this->alreadyReceivedMessage($shipment)),
                422
            ),
            // Filet derrière ConfirmReceiptRequest : même forme qu'une erreur de champ.
            'value_answer_required' => response()->json([
                'message' => self::VALUE_ANSWER_REQUIRED,
                'errors' => ['value_answer' => [self::VALUE_ANSWER_REQUIRED]],
            ], 422),
            'refund_in_progress' => response()->json(
                ErrorCodes::InvalidStatus->envelope('La commission de ce deal est en cours de remboursement — action impossible.'),
                422
            ),
            default => response()->json(
                ErrorCodes::InvalidStatus->envelope(
                    $shipment->refresh()->isClosedByDispute()
                        ? "Ce deal est clos par un litige\u{00A0}: la réception ne peut plus être confirmée."
                        : "La réception ne peut pas être confirmée dans l'état actuel de ce deal.",
                ),
                422
            ),
        };
    }

    /** Réception déjà enregistrée : par elle, ou par un admin qui tranchait son signalement entre-temps. */
    private function alreadyReceivedMessage(Shipment $shipment): string
    {
        $deal = $shipment->owner?->load('ugcDisputes');

        return $deal !== null && $this->eligibility->receptionRecordedByAdmin($deal)
            ? 'Un administrateur a déjà enregistré la réception de ce produit. Vos photos n\'ont pas été ajoutées.'
            : 'La réception de ce produit a déjà été confirmée.';
    }
}
