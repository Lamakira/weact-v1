<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\DisputeResolutionOutcome;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Producer;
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
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $dispute = $this->resource;
        $deal = $dispute->owner;
        $face = $this->face($deal);
        $producer = $this->producer($deal);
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
            'decision_label' => $isWithdrawn ? 'Retiré' : $this->outcomeLabel($dispute->outcome),
            'decision_detail' => $isWithdrawn ? $this->withdrawalDetail($dispute->type) : $dispute->admin_note,
            // Rendu PAR la décision, 0 compris ; un retrait ne rend rien et n'affiche pas de montant.
            'refunded_amount' => $isWithdrawn ? null : $dispute->refunded_amount,
            'closed_at' => ($dispute->resolved_at ?? $dispute->withdrawn_at)?->toIso8601String(),
            'closed_by' => $this->closedBy($dispute, $face, $producer),
        ];
    }

    /**
     * @return array{id: string|null, display_name: string}|null
     */
    private function face(Booking|Candidature|null $deal): ?array
    {
        if ($deal === null) {
            return null;
        }

        /** @var Face|null $face */
        $face = $deal instanceof Booking ? $deal->face?->userable : $deal->face;

        return ['id' => $face?->uuid, 'display_name' => $face->display_name ?? 'Face'];
    }

    /**
     * @return array{id: string|null, display_name: string}|null
     */
    private function producer(Booking|Candidature|null $deal): ?array
    {
        if ($deal === null) {
            return null;
        }

        /** @var Producer|null $producer */
        $producer = $deal instanceof Booking ? $deal->producer?->userable : $deal->mission?->producer;

        return ['id' => $producer?->uuid, 'display_name' => $producer->display_name ?? 'Producteur'];
    }

    private function outcomeLabel(?DisputeResolutionOutcome $outcome): string
    {
        return match ($outcome) {
            DisputeResolutionOutcome::FavorFace => 'Raison à la Face',
            DisputeResolutionOutcome::FavorProducer => 'Raison au Producteur',
            null => 'Tranché',
        };
    }

    /** Le retrait d'une contestation est le fait du Producteur ; un signalement se ferme quand la Face confirme la réception. */
    private function withdrawalDetail(UgcDisputeType $type): string
    {
        return match ($type) {
            UgcDisputeType::ReceptionContested => 'Contestation retirée par le Producteur.',
            UgcDisputeType::ProductNotReceived => 'Réception confirmée par la Face.',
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
