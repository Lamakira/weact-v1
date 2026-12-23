<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionType;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\Mission;
use App\Services\FaceEntitlementService;
use App\Services\Ugc\UgcDisputeAmounts;
use App\Support\ImageContractPayload;
use App\Support\PrestationPlaceClosure;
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
            // Place prestation que le début de la période empêche de libérer (#337) ; clé absente pour un produit.
            'release_period_started' => $this->when($this->offersPrestation(), fn () => $this->releasePeriodStarted()),
            // Suivi d'une place prestation (#341) ; clé absente pour un produit.
            'place' => $this->when($this->offersPrestation(), fn () => $this->prestationPlace()),
            'shipment' => $this->producerShipment($request),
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
     * seulement ; une mission produit seul ne rend rien. `prestation` (#337), absente pour un produit : jusqu'à
     * quand la place serait ouverte aux candidatures, sinon la date limite passée, et le premier jour de la
     * période, à partir duquel plus aucune place ne se libère.
     *
     * @return array{reopens_mission: bool, amounts: array{paid: int|null, refunded: int, kept: int|null}|null, prestation?: array{name: string|null, open_until: string|null, closed_since: string|null, period_starts_on: string|null}}|null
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
            ...($this->offersPrestation() ? ['prestation' => $this->prestationRelease()] : []),
        ];
    }

    private function offersPrestation(): bool
    {
        return $this->resource->relationLoaded('mission') && $this->resource->mission?->isPrestation() === true;
    }

    /**
     * Le suivi, sans dire qu'une Face de place prestation est suspendue : l'étape devient « Délai dépassé ».
     *
     * @return ShipmentResource|array<string, mixed>
     */
    private function producerShipment(Request $request): ShipmentResource|array
    {
        $shipment = new ShipmentResource($this->whenLoaded('shipment'));
        if ($this->offersPrestation()
            && $this->resource->relationLoaded('shipment')
            && $this->resource->shipment?->tunnel_status === UgcTunnelStatus::Suspended) {
            return [
                ...$shipment->resolve($request),
                'tunnel_status' => UgcTunnelStatus::Overdue->value,
                'tunnel_status_label' => UgcTunnelStatus::Overdue->label(),
            ];
        }

        return $shipment;
    }

    /**
     * Les dates d'une place prestation, et pourquoi elle est close. `renounce_until` : dernier jour où la Face
     * peut encore renoncer sans sanction ; `visit_until` : dernier jour de la période.
     *
     * @return array{accepted_at: string|null, confirmed_at: string|null, renounce_until: string|null, visit_until: string|null, closed: array{kind: string, text: string|null, reopening: string|null, is_open: bool}|null}
     */
    private function prestationPlace(): array
    {
        $renounce = $this->resource->relationLoaded('shipment') && $this->resource->status === CandidatureStatus::Confirmed
            ? $this->resource->renounceTerms()
            : null;

        return [
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'renounce_until' => $renounce !== null && $renounce['without_penalty'] ? $renounce['until'] : null,
            'visit_until' => $this->resource->mission?->validity_ends_on?->toDateString(),
            'closed' => PrestationPlaceClosure::for($this->resource),
        ];
    }

    /** @return array{name: string|null, open_until: string|null, closed_since: string|null, period_starts_on: string|null} */
    private function prestationRelease(): array
    {
        $mission = $this->resource->mission;
        $openUntil = $this->resource->getAttribute('release_open_until');
        $deadline = $mission?->date_limite_candidature?->toDateString();

        return [
            'name' => $mission?->nom_produit,
            'open_until' => $openUntil,
            'closed_since' => $openUntil === null && $deadline !== null && $deadline < Mission::businessToday() ? $deadline : null,
            'period_starts_on' => $mission?->validity_starts_on?->toDateString(),
        ];
    }

    /**
     * `closes_on` : jour où une place confirmée sans passage est close (48 h après la période) ; null pour une
     * place que la Face n'a pas confirmée.
     *
     * @return array{starts_on: string|null, ends_on: string|null, closes_on: string|null}|null
     */
    private function releasePeriodStarted(): ?array
    {
        if (! $this->resource->relationLoaded('shipment') || $this->resource->producerReleaseBlocker() !== Candidature::RELEASE_PERIOD_STARTED) {
            return null;
        }

        $mission = $this->resource->mission;

        return [
            'starts_on' => $mission?->validity_starts_on?->toDateString(),
            'ends_on' => $mission?->validity_ends_on?->toDateString(),
            'closes_on' => $this->resource->status === CandidatureStatus::Confirmed
                ? $mission?->noShowClosesAt()?->setTimezone((string) config('app.business_timezone'))->toDateString()
                : null,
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
