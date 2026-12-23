<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Booking;
use App\Models\Mission;
use App\Services\Ugc\PriceReviewService;
use App\Support\UgcPrestation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Une demande UGC sans preuve de prix à vérifier (#316) : booking ou mission, avec ce qu'il faut pour
 * décider. `proven_gaps` (écarts prouvés du Producteur sur 12 mois) est posé par le contrôleur.
 *
 * @mixin Booking|Mission
 */
class AdminUgcPriceReviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Booking|Mission $owner */
        $owner = $this->resource;
        $isBooking = $owner instanceof Booking;

        return [
            'id' => $owner->uuid,
            // À renvoyer avec la décision : elle porte sur ce que l'admin a lu.
            'version' => PriceReviewService::versionOf($owner),
            'kind' => $isBooking ? 'booking' : 'mission',
            'nature' => UgcPrestation::is($owner) ? 'prestation' : 'product',
            'title' => $isBooking ? (string) $owner->nom_produit : (string) $owner->titre,
            'product_name' => (string) $owner->nom_produit,
            'description' => PriceReviewService::descriptionOf($owner),
            'declared_value' => (int) $owner->valeur_produit,
            'type_compensation' => $owner->type_compensation?->value,
            'montant_remuneration' => $owner->montant_remuneration,
            'commission_ugc' => $owner->commission_ugc,
            'producer' => [
                'name' => $isBooking
                    ? (string) data_get($owner, 'producer.userable.display_name', 'Le Producteur')
                    : (string) ($owner->producer->display_name ?? 'Le Producteur'),
            ],
            'face' => $isBooking ? ['name' => (string) data_get($owner, 'face.userable.display_name', 'La Face')] : null,
            'places' => $isBooking ? null : (int) $owner->nombre_faces_voulu,
            // Dernier jour pour candidater, encore permis : passé, la mission ne se valide plus.
            'candidature_deadline' => $isBooking ? null : $owner->date_limite_candidature?->toDateString(),
            'prestation' => UgcPrestation::is($owner) ? [
                // Une mission a deux descriptions : celle de l'appel, au-dessus, et celle de la prestation.
                'description' => $owner->prestation_description,
                'location' => $owner->prestation_location?->value,
                'location_label' => $owner->prestation_location?->label(),
                'address' => $owner->prestation_address,
                'validity_starts_on' => $owner->validity_starts_on?->toDateString(),
                'validity_ends_on' => $owner->validity_ends_on?->toDateString(),
            ] : null,
            'price_proofs' => PriceProofResource::collection($this->whenLoaded('priceProofs')),
            'price_review_status' => $owner->price_review_status?->value,
            'submitted_at' => ($owner->updated_at ?? $owner->created_at)?->toIso8601String(),
            'created_at' => $owner->created_at?->toIso8601String(),
            'acceptance_window_days' => (int) config('ugc.acceptance_window_days', 7),
            // Booking validé : délai du Producteur pour régler la commission avant que la demande parte vers la Face.
            'payment_window_hours' => Booking::UGC_COMMISSION_PAYMENT_WINDOW_HOURS,
            'proven_gaps' => (int) ($owner->getAttribute('proven_gaps') ?? 0),
        ];
    }
}
