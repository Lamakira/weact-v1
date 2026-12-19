<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Http\Resources\Concerns\DescribesUgcDealParties;
use App\Models\Booking;
use App\Models\UgcDispute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ligne de l'historique admin d'un litige UGC tranché ou retiré. Volontairement légère : ni
 * message du signalement, ni preuves, ni choix possibles. Le deal peut avoir disparu : parties
 * et formule sont alors null, la décision et le montant restent.
 *
 * @mixin UgcDispute
 *
 * @property UgcDispute $resource
 */
class AdminUgcDisputeHistoryResource extends JsonResource
{
    use DescribesUgcDealParties;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $dispute = $this->resource;
        $deal = $dispute->owner;
        $face = $deal === null ? null : $this->face($deal);
        $producer = $deal === null ? null : $this->producer($deal);
        $isWithdrawn = $dispute->status === UgcDisputeStatus::Withdrawn;

        return [
            'id' => $dispute->uuid,
            'type' => $dispute->type->value,
            'type_label' => $dispute->type->label(),
            'deal_kind_label' => $deal === null ? null : ($deal instanceof Booking ? 'Booking' : 'Mission'),
            'formula_label' => $deal === null ? null : $dispute->formulaLabel(),
            'face' => $face,
            'producer' => $producer,
            'status' => $dispute->status->value,
            'status_label' => $dispute->status->label(),
            'decision_label' => $isWithdrawn ? $this->withdrawalLabel($dispute->type) : ($dispute->outcome?->shortLabel() ?? 'Tranché'),
            'admin_note' => $isWithdrawn ? null : $dispute->admin_note,
            // Rendu PAR la décision, 0 compris ; un retrait ne rend rien, sauf s'il clôt le booking d'une Face au compte supprimé.
            'refunded_amount' => (int) $dispute->refunded_amount,
            'closed_at' => ($dispute->resolved_at ?? $dispute->withdrawn_at)?->toIso8601String(),
            'closed_by' => $this->closedBy($dispute, $face, $producer),
        ];
    }

    /**
     * Le retrait d'une contestation est le fait du Producteur ; un signalement de produit non reçu se
     * ferme quand la Face confirme la réception ; celui d'un produit abîmé, quand elle le retire.
     */
    private function withdrawalLabel(UgcDisputeType $type): string
    {
        return match ($type) {
            UgcDisputeType::ReceptionContested => "Retiré\u{00A0}: contestation abandonnée",
            UgcDisputeType::ProductNotReceived => "Retiré\u{00A0}: réception confirmée",
            UgcDisputeType::ProductDamaged,
            UgcDisputeType::FalseVisitConfirmation,
            UgcDisputeType::PrestationNotProvided => "Retiré\u{00A0}: signalement abandonné",
        };
    }

    /**
     * Qui a clos le litige : l'admin qui a tranché, ou l'auteur qui l'a retiré (jamais un tiers).
     *
     * @param  array{id: string|null, display_name: string}|null  $face
     * @param  array{id: string|null, display_name: string}|null  $producer
     * @return array{role: 'admin'|'producer'|'face', name: string|null}
     */
    private function closedBy(UgcDispute $dispute, ?array $face, ?array $producer): array
    {
        if ($dispute->status !== UgcDisputeStatus::Withdrawn) {
            return ['role' => 'admin', 'name' => $dispute->resolvedBy?->name];
        }

        $role = $dispute->type->openedBy();

        return [
            'role' => $role,
            'name' => ($role === 'producer' ? $producer : $face)['display_name'] ?? null,
        ];
    }
}
