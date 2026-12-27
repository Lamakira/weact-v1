<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Booking;
use App\Models\Candidature;
use App\Support\UgcPrestation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Suspension douce UGC vue par l'admin (file de revue des appels + réactivation,
 * story 5.3). Expose la Face en cause + le deal (booking/candidature) + le motif
 * et l'état de l'appel. Calque UgcSuspensionStatusResource::buildDeal (owner via
 * shipment.owner morphTo).
 *
 * @mixin \App\Models\UgcSuspension
 */
class AdminUgcSuspensionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'reason' => $this->reason->value,
            'reason_label' => $this->reason->label(UgcPrestation::is($this->shipment)),
            'suspended_at' => $this->suspended_at->toIso8601String(),
            'reactivated_at' => $this->reactivated_at?->toIso8601String(),
            'appeal_status' => $this->appeal_status->value,
            'appeal_status_label' => $this->appeal_status->label(),
            'face' => $this->face === null ? null : [
                'id' => $this->face->id,
                'prenom' => $this->face->prenom,
                'nom' => $this->face->nom,
            ],
            'deal' => $this->buildDeal(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildDeal(): ?array
    {
        $owner = $this->shipment?->owner;
        $closedByDispute = $this->shipment?->isClosedByDispute() === true;

        if ($owner instanceof Booking) {
            return [
                'owner_kind' => 'booking',
                'product_name' => (string) $owner->nom_produit,
                'nature' => $owner->isPrestation() ? 'prestation' : 'product',
                ...$this->period(),
                'closed_by_dispute' => $closedByDispute,
            ];
        }
        if ($owner instanceof Candidature) {
            $owner->loadMissing('mission');

            return [
                'owner_kind' => 'candidature',
                'product_name' => $owner->mission !== null ? (string) $owner->mission->nom_produit : '',
                'nature' => UgcPrestation::is($owner) ? 'prestation' : 'product',
                ...$this->period(),
                'closed_by_dispute' => $closedByDispute,
            ];
        }

        return null;
    }

    /**
     * Période de validité d'une prestation (#341) ; nulle pour un produit.
     *
     * @return array{validity_starts_on: string|null, validity_ends_on: string|null}
     */
    private function period(): array
    {
        $terms = UgcPrestation::is($this->shipment) ? UgcPrestation::terms($this->shipment?->owner) : null;

        return [
            'validity_starts_on' => $terms?->validity_starts_on?->toDateString(),
            'validity_ends_on' => $terms?->validity_ends_on?->toDateString(),
        ];
    }
}
