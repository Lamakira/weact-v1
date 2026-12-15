<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\DisputeResolutionOutcome;
use App\Enums\EscrowStatus;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Producer;
use App\Models\Shipment;
use App\Models\UgcDispute;
use App\Services\Ugc\UgcDeadlineService;
use App\Services\Ugc\UgcDisputeAmounts;
use App\Services\Ugc\UgcDisputeOptions;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Litige UGC vu par l'admin : preuves, deal, montants, choix possibles et décision prise.
 * Contient le message du signalement : réservé au back-office.
 *
 * @mixin UgcDispute
 *
 * @property UgcDispute $resource
 */
class AdminUgcDisputeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $dispute = $this->resource;
        $deal = $dispute->owner;
        $face = $this->face($deal);
        $producer = $this->producer($deal);
        $openedBy = $dispute->type->openedBy();

        return [
            'id' => $dispute->uuid,
            'type' => $dispute->type->value,
            'type_label' => $dispute->type->label(),
            'status' => $dispute->status->value,
            'status_label' => $dispute->status->label(),
            'opened_at' => $dispute->opened_at->toIso8601String(),
            'opened_by' => $openedBy,
            'opened_by_name' => $openedBy === 'producer' ? $producer['display_name'] : $face['display_name'],
            'reason_label' => $dispute->reasonLabel(),
            'message' => $dispute->message,
            // Le message est obligatoire à l'ouverture : null veut dire effacé (compte de l'auteur supprimé).
            'message_erased' => $dispute->message === null,
            'face' => $face,
            'producer' => $producer,
            'deal' => $deal === null ? null : $this->deal($deal),
            'amounts' => $deal === null ? null : $this->amounts($deal),
            'shipment' => $deal?->shipment === null ? null : $this->shipment($deal->shipment),
            'product_photos' => ProductPhotoResource::collection(
                ($deal instanceof Candidature ? $deal->mission?->productPhotos : $deal?->productPhotos) ?? []
            ),
            'reception_photos' => ProductPhotoResource::collection($deal?->shipment->receptionPhotos ?? []),
            'options' => app(UgcDisputeOptions::class)->for($dispute),
            'outcome' => $dispute->outcome?->value,
            'outcome_label' => match ($dispute->outcome) {
                DisputeResolutionOutcome::FavorFace => 'La Face a raison',
                DisputeResolutionOutcome::FavorProducer => 'Le Producteur a raison',
                null => null,
            },
            'admin_note' => $dispute->admin_note,
            'resolved_by_name' => $dispute->resolvedBy?->name,
            'resolved_at' => $dispute->resolved_at?->toIso8601String(),
            'withdrawn_at' => $dispute->withdrawn_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{id: string|null, display_name: string}
     */
    private function face(Booking|Candidature|null $deal): array
    {
        /** @var Face|null $face */
        $face = $deal instanceof Booking ? $deal->face?->userable : $deal?->face;

        return ['id' => $face?->uuid, 'display_name' => $face->display_name ?? 'Face'];
    }

    /**
     * @return array{id: string|null, display_name: string}
     */
    private function producer(Booking|Candidature|null $deal): array
    {
        /** @var Producer|null $producer */
        $producer = $deal instanceof Booking ? $deal->producer?->userable : $deal?->mission?->producer;

        return ['id' => $producer?->uuid, 'display_name' => $producer->display_name ?? 'Producteur'];
    }

    /**
     * `id` ouvre la fiche admin du booking, ou celle de la mission pour une candidature.
     *
     * @return array<string, mixed>
     */
    private function deal(Booking|Candidature $deal): array
    {
        $isBooking = $deal instanceof Booking;
        $source = $isBooking ? $deal : $deal->mission;

        return [
            'kind' => $isBooking ? 'booking' : 'mission',
            'kind_label' => $isBooking ? 'Booking' : 'Mission',
            'formula_label' => $this->resource->formulaLabel(),
            'id' => $source?->uuid,
            'product_name' => $source?->nom_produit,
            'product_value' => $source?->valeur_produit,
        ];
    }

    /**
     * @return array{paid: int|null, paid_note: string|null, held: int|null, held_note: string|null}
     */
    private function amounts(Booking|Candidature $deal): array
    {
        $amounts = app(UgcDisputeAmounts::class);
        $paid = $amounts->paid($deal);
        $escrow = $amounts->escrow($deal);

        $settled = match ($escrow['status'] ?? null) {
            EscrowStatus::Refunded => 'rendus au Producteur',
            EscrowStatus::Released => 'versés à la Face',
            default => null,
        };

        return [
            'paid' => $paid,
            'paid_note' => $paid === null && $deal instanceof Candidature
                ? Money::format($deal->mission?->commission_ugc).' de commission pour toute la mission'
                : null,
            'held' => $escrow === null ? null : ($escrow['status'] === EscrowStatus::Locked ? $escrow['amount'] : 0),
            'held_note' => $settled === null ? null : sprintf(
                '%s déjà %s%s',
                Money::format($escrow['amount']),
                $settled,
                $escrow['settled_at'] === null ? '' : ' le '.Booking::formatForBusiness($escrow['settled_at'], 'd/m/Y'),
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function shipment(Shipment $shipment): array
    {
        return [
            'transporteur' => $shipment->transporteur,
            'numero_suivi' => $shipment->numero_suivi,
            'note_envoi' => $shipment->note_envoi,
            'shipped_at' => $shipment->shipped_at->toIso8601String(),
            'recu_le' => $shipment->recu_le?->toIso8601String(),
            'step_label' => $shipment->tunnel_status === UgcTunnelStatus::Received
                ? 'Unboxing attendu'
                : $shipment->tunnel_status->label(),
            'face_deadline_at' => (app(UgcDeadlineService::class)->chronoWindowFor($shipment)['deadline'] ?? null)?->toIso8601String(),
        ];
    }
}
