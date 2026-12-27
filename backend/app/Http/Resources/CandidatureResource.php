<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Services\Ugc\UgcFacePay;
use App\Support\ImageContractPayload;
use App\Support\PrestationPlaceClosure;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\Candidature
 */
class CandidatureResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'mission_id' => $this->mission_id,
            'face_id' => $this->face_id,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'display_status' => $this->displayStatus(),
            'display_status_label' => $this->displayStatusLabel(),
            'attendance_dispute' => $this->when(
                $this->relationLoaded('paymentEntry'),
                fn () => $this->attendanceDispute(),
            ),
            // Échéance de confirmation (lot B3) : non-null seulement pour une candidature cash `accepted`
            // non encore confirmée ; null si la mission n'est pas chargée (pas de lazy-load en liste).
            'confirmation_deadline' => $this->relationLoaded('mission') ? $this->confirmationDeadline()?->toIso8601String() : null,
            // Date-limite de reconfirmation UGC (source unique : config ugc.reconfirm_window_hours).
            'reconfirm_deadline' => $this->reconfirmDeadline()?->toIso8601String(),
            // Place prestation (#335) : dernier jour pour renoncer sans sanction, et s'il est encore temps. Clé
            // absente pour un produit, une place close, un passage confirmé ou sans les relations chargées.
            'renounce' => $this->when(
                $this->relationLoaded('mission') && $this->relationLoaded('shipment') && $this->renounceTerms() !== null,
                fn () => $this->renounceTerms(),
            ),
            // Adresse exacte d'une prestation (#335) : clé absente tant que la place n'est pas confirmée, et une fois
            // close. Jamais dans MissionResource pour une Face. Null à domicile.
            'prestation_address' => $this->when(
                $this->relationLoaded('mission') && $this->revealsPrestationAddress(),
                fn () => $this->mission?->prestation_address,
            ),
            // Place prestation close (#341) : pourquoi, dans les mots de la Face. Clé absente sinon, jamais la raison brute.
            'place_closed' => $this->when(
                $this->relationLoaded('mission') && PrestationPlaceClosure::forFace($this->resource) !== null,
                fn () => PrestationPlaceClosure::forFace($this->resource),
            ),
            // Net reçu par la Face une fois sa place payée (entrée d'escrow) ; null avant sélection payée.
            'montant_face_recoit' => $this->when(
                $this->relationLoaded('paymentEntry'),
                fn () => $this->paymentEntry?->montant_face_recoit !== null ? (int) $this->paymentEntry->montant_face_recoit : null,
            ),
            // Deal UGC : part de la Face rendue au Producteur, finir les vidéos ne paie plus rien.
            'face_pay_returned' => $this->when(
                UgcFacePay::isLoaded($this->resource),
                fn () => UgcFacePay::wasReturned($this->resource),
            ),
            'conversation_id' => $this->whenLoaded('conversation', fn () => $this->conversation?->uuid),
            // Notation côté Face (lot C8) : clés présentes seulement si `ratings` est préchargée.
            'can_rate' => $this->when(
                $this->relationLoaded('ratings'),
                fn () => $this->raterRatingPayload($request->user()?->id)['can_rate'],
            ),
            'my_rating' => $this->when(
                $this->relationLoaded('ratings'),
                fn () => $this->raterRatingPayload($request->user()?->id)['my_rating'],
            ),
            'message_motivation' => $this->message_motivation,
            'image_contract' => $this->imageContractPayload(),
            // La Face doit-elle signer pour confirmer ? Clé absente si la fonctionnalité est éteinte ou si
            // les relations ne sont pas chargées (pas de lazy-load en liste).
            'must_sign_image_contract' => $this->when(
                $this->mustSignImageContract() !== null,
                fn () => $this->mustSignImageContract(),
            ),
            'shipment' => new ShipmentResource($this->whenLoaded('shipment')),
            // Litige UGC : clé absente hors deal expédié, pour un tiers ou sans les relations préchargées.
            'ugc_dispute' => UgcDisputeContextResource::forViewer($this->resource, $request->user()),
            'deliverables' => DeliverableResource::collection($this->whenLoaded('deliverables')),
            'mission' => new MissionResource($this->whenLoaded('mission')),
            'face' => new FaceResource($this->whenLoaded('face')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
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
