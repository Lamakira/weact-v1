<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Face;

use App\Enums\ErrorCodes;
use App\Enums\PriceValueAnswer;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ugc\ConfirmReceiptRequest;
use App\Http\Requests\Ugc\ConfirmVisitRequest;
use App\Http\Resources\ShipmentResource;
use App\Http\Resources\UgcDisputeContextResource;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Ugc\UgcDisputeEligibility;
use App\Services\Ugc\UgcShipmentService;
use App\Support\FrenchText;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\MissingValue;
use Illuminate\Support\Facades\Gate;

class UgcEngagementController extends Controller
{
    private const VALUE_ANSWER_REQUIRED = 'Dites si la valeur annoncée correspond au produit reçu.';

    private const VISIT_VALUE_ANSWER_REQUIRED = 'Dites si la valeur annoncée correspond à la prestation reçue.';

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
                ...$this->disputeContext($result['shipment'], $request->user()),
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

    /**
     * Confirmation de passage d'une prestation, booking (#320) ou place de mission (#336) : 1 ou 2
     * photos, et la question de valeur sur un deal du nouveau régime. Remplace « Produit reçu » : recu_le ancre la vidéo sur
     * place. Refus nommés hors de la période de validité, sur un passage déjà confirmé, ou quand un
     * litige est ouvert.
     */
    public function confirmVisit(ConfirmVisitRequest $request, Shipment $shipment): JsonResponse
    {
        Gate::authorize('confirmReceipt', $shipment);

        $result = $this->shipmentService->confirmVisit(
            $shipment,
            array_values($request->file('visit_photos', [])),
            $request->enum('value_answer', PriceValueAnswer::class),
        );
        $terms = $result['terms'] ?? null;

        return match ($result['outcome']) {
            'visited' => response()->json([
                'data' => new ShipmentResource($result['shipment']->load('receptionPhotos')),
                'message' => "Passage confirmé\u{00A0}: la vidéo sur place est à livrer sous "
                    .(int) config('ugc.deliverable_days.prestation_on_site', 3)."\u{00A0}jours.",
                ...$this->disputeContext($result['shipment'], $request->user()),
            ]),
            'already' => response()->json(ErrorCodes::AlreadyVisited->envelope('Votre passage est déjà confirmé.'), 422),
            'too_early' => response()->json(ErrorCodes::VisitTooEarly->envelope(
                'Vous pourrez confirmer votre passage à partir du '.$this->day($terms?->validity_starts_on)
                .', premier jour de la période de validité.',
            ), 422),
            'too_late' => response()->json(ErrorCodes::VisitTooLate->envelope(
                'La période de validité s\'est terminée le '.$this->day($terms?->validity_ends_on)
                ."\u{00A0}: le passage ne peut plus être confirmé.",
            ), 422),
            'dispute_open' => response()->json(ErrorCodes::InvalidStatus->envelope(
                "Un litige est ouvert sur ce deal\u{00A0}: le passage ne peut pas être confirmé tant qu'il n'est pas tranché ou retiré.",
                ['blocked_reason' => UgcDisputeEligibility::OTHER_DISPUTE_OPEN],
            ), 422),
            'value_answer_required' => response()->json([
                'message' => self::VISIT_VALUE_ANSWER_REQUIRED,
                'errors' => ['value_answer' => [self::VISIT_VALUE_ANSWER_REQUIRED]],
            ], 422),
            'refund_in_progress' => response()->json(
                ErrorCodes::InvalidStatus->envelope('La commission de ce deal est en cours de remboursement — action impossible.'),
                422
            ),
            default => response()->json(
                ErrorCodes::InvalidStatus->envelope(
                    $shipment->refresh()->isClosedByDispute()
                        ? "Ce deal est clos par un litige\u{00A0}: le passage ne peut plus être confirmé."
                        : "Le passage ne peut pas être confirmé dans l'état actuel de ce deal.",
                ),
                422
            ),
        };
    }

    /**
     * Bloc `ugc_dispute` d'après la confirmation, comme sur la fiche : la page n'a pas à se recharger. Clé absente
     * quand le deal n'a pas ce bloc.
     *
     * @return array{ugc_dispute?: UgcDisputeContextResource}
     */
    private function disputeContext(Shipment $shipment, User $viewer): array
    {
        /** @var Booking|Candidature $deal */
        $deal = $shipment->owner()->firstOrFail();
        $deal->load($deal instanceof Candidature ? ['shipment', 'ugcDisputes', 'mission'] : ['shipment', 'ugcDisputes']);
        $context = UgcDisputeContextResource::forViewer($deal, $viewer);

        return $context instanceof MissingValue ? [] : ['ugc_dispute' => $context];
    }

    /** « 24 décembre 2026 » : un jour de la période de validité, déjà en date du Bénin. */
    private function day(?CarbonInterface $date): string
    {
        return $date === null ? '' : FrenchText::dayWithYear($date);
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
