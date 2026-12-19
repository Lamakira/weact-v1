<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\EscrowStatus;
use App\Enums\MissionType;
use App\Services\FaceEntitlementService;
use App\Services\Ugc\UgcDisputeAmounts;
use App\Support\ImageContractPayload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * Resource for Producer's candidature list view.
 *
 * Returns candidature with nested face summary data.
 * Motivation message is truncated for list display (150 chars).
 *
 * @mixin \App\Models\Candidature
 */
class ProducerCandidatureResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $firstCategory = data_get($this->face?->categoriesWithLabels(), '0.value');
        $firstCategoryLabel = data_get($this->face?->categoriesWithLabels(), '0.label');

        return [
            'id' => $this->uuid,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'message_motivation' => $this->message_motivation
                ? Str::limit($this->message_motivation, 150)
                : null,
            // Échéance de confirmation (lot B3) : non-null seulement pour une candidature cash `accepted`
            // non encore confirmée ; null si la mission n'est pas chargée (pas de lazy-load en liste).
            'confirmation_deadline' => $this->relationLoaded('mission') ? $this->confirmationDeadline()?->toIso8601String() : null,
            // Échéance de reconfirmation UGC (signature du contrat) : null hors mission UGC chargée.
            'reconfirm_deadline' => $this->relationLoaded('mission') && $this->mission?->type_mission === MissionType::Ugc
                ? $this->reconfirmDeadline()?->toIso8601String()
                : null,
            // Lot B4 : la candidature peut reprendre une place libérée (même prédicat que le serveur au remplacement).
            'can_replace_freed_place' => (bool) $this->resource->getAttribute('can_replace_freed_place'),
            // Mission UGC : la Face peut recevoir une mission UGC (abonnement et non suspendue) ; null hors UGC.
            'face_ugc_available' => $this->resource->getAttribute('face_ugc_available'),
            'created_at' => $this->created_at?->toIso8601String(),
            // Lot C8 : notation facultative de la Face par le Producteur authentifié. `ratings` est chargée
            // (filtrée sur son auteur) par la liste ; sans elle on n'expose rien plutôt que de lazy-loader.
            'can_rate' => $this->relationLoaded('ratings')
                && $this->canBeRated()
                && $this->ratings->isEmpty(),
            'my_rating' => $this->relationLoaded('ratings') && $this->ratings->isNotEmpty()
                ? [
                    'score' => (int) $this->ratings->first()->score,
                    'comment' => $this->ratings->first()->comment,
                    'created_at' => $this->ratings->first()->created_at?->toIso8601String(),
                ]
                : null,
            'conversation_id' => $this->whenLoaded('conversation', fn () => $this->conversation?->uuid),
            'image_contract' => $this->imageContractPayload(),
            'release' => $this->releasePayload(),
            'shipment' => new ShipmentResource($this->whenLoaded('shipment')),
            // Litige UGC : clé absente hors deal expédié, pour un tiers ou sans les relations préchargées.
            'ugc_dispute' => UgcDisputeContextResource::forViewer($this->resource, $request->user()),
            'deliverables' => DeliverableResource::collection($this->whenLoaded('deliverables')),
            'face' => $this->whenLoaded('face', fn () => [
                'id' => $this->face->uuid,
                'display_name' => trim($this->face->prenom.' '.$this->face->nom),
                'is_deleted' => $this->face->anonymized_at !== null,
                'profile_photo_url' => $this->face->profile_photo_url,
                'profile_photo_thumbnail_url' => $this->face->thumbnail_url,
                'category' => $firstCategory,
                'category_label' => $firstCategoryLabel,
                'city' => $this->face->ville,
                'tarif_horaire' => $this->face->tarif_horaire,
                'tarif_journalier' => $this->face->tarif_journalier,
                'has_elite_badge' => $this->face
                    ? app(FaceEntitlementService::class)->capabilities($this->face)->hasEliteBadge
                    : false,
            ]),
        ];
    }

    /**
     * Ce que « Libérer la place » ferait, ou null si le serveur refuserait. `amounts` : place payée
     * seulement ; une mission produit seul ne rend rien.
     *
     * @return array{reopens_mission: bool, amounts: array{paid: int|null, refunded: int, kept: int|null}|null}|null
     */
    private function releasePayload(): ?array
    {
        if (! $this->resource->relationLoaded('mission')
            || ! $this->resource->relationLoaded('shipment')
            || ! $this->resource->relationLoaded('paymentEntry')
            || ! $this->resource->canBeReleasedByProducer()) {
            return null;
        }

        $amounts = app(UgcDisputeAmounts::class);
        $escrow = $amounts->escrow($this->resource);

        return [
            'reopens_mission' => (bool) $this->resource->getAttribute('release_reopens_mission'),
            'amounts' => $escrow !== null && $escrow['status'] === EscrowStatus::Locked ? [
                'paid' => $amounts->paid($this->resource),
                'refunded' => $escrow['amount'],
                'kept' => $amounts->kept($this->resource, $escrow['amount']),
            ] : null,
        ];
    }

    /**
     * Null si la fonctionnalité est éteinte, si la relation n'est pas chargée (pas de N+1 en liste)
     * ou si la Face n'a pas (encore) signé.
     *
     * @return array<string, mixed>|null
     */
    private function imageContractPayload(): ?array
    {
        if (! config('image_contracts.enabled') || ! $this->resource->relationLoaded('imageContract')) {
            return null;
        }

        $contract = $this->resource->imageContract;

        return $contract === null ? null : ImageContractPayload::for($contract);
    }
}
