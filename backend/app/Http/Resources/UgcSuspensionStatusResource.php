<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\UgcSuspensionReason;
use App\Models\Booking;
use App\Services\Ugc\UgcDeadlineService;
use App\Services\Ugc\UgcFacePay;
use App\Support\UgcPrestation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * État de suspension UGC d'une Face (écran 10A, story 5.2). Le contrôleur n'instancie
 * cette Resource que pour une suspension ACTIVE (reactivated_at IS NULL).
 *
 * @mixin \App\Models\UgcSuspension
 */
class UgcSuspensionStatusResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'reason' => $this->reason->value,
            'reason_label' => $this->reason->label(UgcPrestation::is($this->shipment)),
            'suspended_at' => $this->suspended_at->toIso8601String(),
            'reactivation_deadline' => $this->suspended_at
                ->copy()
                ->addDays((int) config('ugc.suspension_days', 7))
                ->toIso8601String(),
            'appeal_status' => $this->appeal_status->value,
            'deal' => $this->buildDeal(),
        ];
    }

    /**
     * Contexte du deal en cause : null si shipment supprimé (shipment_id nullOnDelete)
     * ou owner introuvable. owner_uuid = cible de routage front (Booking ou Mission).
     *
     * @return array<string, mixed>|null
     */
    private function buildDeal(): ?array
    {
        $shipment = $this->shipment;
        $owner = $shipment?->owner;

        if ($shipment === null || $owner === null) {
            return null;
        }

        // Prestation sans passage (#322) : l'échéance manquée est la fin de la période de validité.
        $deadline = match ($this->reason) {
            UgcSuspensionReason::UnboxingDeadlineMissed => app(UgcDeadlineService::class)->unboxingDeadlineFor($shipment),
            UgcSuspensionReason::AvisDeadlineMissed => app(UgcDeadlineService::class)->avisDeadlineFor($shipment),
            UgcSuspensionReason::VisitNotConfirmed => UgcPrestation::terms($shipment)?->validityEndsAt(),
        };

        // Deal clos par litige : la page ne doit plus proposer de le terminer en retard.
        $closedByDispute = $shipment->isClosedByDispute();

        if ($owner instanceof Booking) {
            return [
                'owner_kind' => 'booking',
                'owner_uuid' => $owner->uuid,
                'product_name' => (string) $owner->nom_produit,
                'missed_deadline_at' => $deadline?->toIso8601String(),
                'closed_by_dispute' => $closedByDispute,
                'face_pay_returned' => UgcFacePay::wasReturned($owner),
            ];
        }

        // Candidature : la cible de routage front est la Mission (owner_uuid).
        $owner->loadMissing('mission.producer');
        $mission = $owner->mission;

        return [
            'owner_kind' => 'candidature',
            'owner_uuid' => $mission?->uuid,
            'product_name' => $mission !== null ? (string) $mission->nom_produit : '',
            'missed_deadline_at' => $deadline?->toIso8601String(),
            'closed_by_dispute' => $closedByDispute,
            'face_pay_returned' => UgcFacePay::wasReturned($owner),
            // Mission prestation (#338) : chez qui et avant quel jour la Face devait passer.
            'producer_name' => (string) $mission?->producer?->display_name,
            'validity_ends_on' => $mission?->validity_ends_on?->toDateString(),
            'prestation_location' => $mission?->prestation_location?->value,
        ];
    }
}
