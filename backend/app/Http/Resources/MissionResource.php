<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\ImageContractSupport;
use App\Enums\ImageContractTerritoire;
use App\Enums\MissionType;
use App\Models\Admin;
use App\Models\Face;
use App\Models\Producer;
use App\Services\Ugc\PriceReviewService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\Mission
 */
class MissionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Internals de facturation Producer (commission plateforme) : jamais
        // exposés aux Faces (UGC 2.1 review) — surfaces Producer/Admin inchangées.
        $requesterIsFace = $request->user()?->userable instanceof Face;

        $hasPaidPayment = array_key_exists('has_paid_payment', $this->resource->getAttributes())
            ? (bool) $this->resource->getAttribute('has_paid_payment')
            : \App\Models\MissionPayment::where('mission_id', $this->id)->where('status', 'paid')->exists();
        $displayStatus = $this->resource->displayStatus($hasPaidPayment);

        // Producteur de cette mission, ou admin : motif d'un refus de l'admin, adresse exacte d'une prestation.
        $isOwnerOrAdmin = $request->user() instanceof Admin
            || ($request->user()?->userable instanceof Producer && $request->user()->userable->id === $this->producer_id);

        $hasProducerFacts = ! $requesterIsFace && $this->resource->hasProducerFacts();

        return [
            'id' => $this->uuid,
            'titre' => $this->titre,
            'description' => $this->description,
            'date_tournage' => $this->date_tournage?->toIso8601String(),
            'profil_recherche' => $this->profil_recherche,
            'budget' => $this->budget,
            'date_limite_candidature' => $this->date_limite_candidature?->toIso8601String(),
            'nombre_faces_voulu' => $this->nombre_faces_voulu,
            'type_mission' => $this->type_mission?->value,
            'type_mission_label' => $this->type_mission?->label(),
            'type_mission_autre' => $this->type_mission_autre,
            'genre_voulu' => $this->genre_voulu?->value,
            'genre_voulu_label' => $this->genre_voulu?->label(),
            'lieu' => $this->lieu,
            'duree' => $this->duree,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            // Champs UGC (null pour les missions non-UGC)
            'type_compensation' => $this->type_compensation?->value,
            'type_compensation_label' => $this->type_compensation?->label($this->resource->isPrestation()),
            // Nature (#333) : `product` pour toute mission UGC d'avant la prestation, null hors UGC. Nom et valeur
            // d'une prestation : nom_produit et valeur_produit ; sa ville et son quartier : lieu.
            'ugc_nature' => $this->type_mission === MissionType::Ugc ? $this->ugc_nature->value : null,
            'prestation_description' => $this->prestation_description,
            'prestation_location' => $this->prestation_location?->value,
            'prestation_location_label' => $this->prestation_location?->label(),
            'validity_starts_on' => $this->validity_starts_on?->toDateString(),
            'validity_ends_on' => $this->validity_ends_on?->toDateString(),
            // Adresse exacte : clé absente pour tout autre lecteur.
            'prestation_address' => $this->when($isOwnerOrAdmin, fn () => $this->prestation_address),
            'nom_produit' => $this->nom_produit,
            'valeur_produit' => $this->valeur_produit,
            'nombre_videos' => $this->nombre_videos,
            'montant_remuneration' => $this->montant_remuneration,
            'commission_ugc' => $this->when(! $requesterIsFace, $this->commission_ugc),
            'commission_paid_at' => $this->when(! $requesterIsFace, fn () => $this->commission_paid_at?->toIso8601String()),
            'commission_refund' => $this->when(! $requesterIsFace, fn () => match (true) {
                $this->commission_refunded_at !== null => 'done',
                $this->commission_refund_requested_at !== null => 'requested',
                default => null,
            }),
            // Photos produit UGC (spec photos produit) — whenLoaded : la clé est OMISE
            // sur les listes qui ne chargent pas la relation, présente sur les détails
            // et sur la découverte UGC (vitrine des cartes, écran 6A).
            'product_photos' => ProductPhotoResource::collection($this->whenLoaded('productPhotos')),
            // Preuve de prix (#315) : nouveau régime (C1), et preuves sur les détails seulement
            // (whenLoaded) : jamais sur la découverte ni les listes.
            'price_proof_required' => (bool) $this->price_proof_required,
            'price_proofs' => PriceProofResource::collection($this->whenLoaded('priceProofs')),
            // Vérification par l'admin d'une mission sans preuve (#316) : jamais publiée avant validation ;
            // le motif d'un refus est pour son Producteur et l'admin.
            'price_review_status' => $this->price_review_status?->value,
            'price_review_note' => $isOwnerOrAdmin ? $this->price_review_note : null,
            'price_review_expires_at' => (PriceReviewService::expiry($this->resource)['at'] ?? null)?->toIso8601String(),
            // Autorisation d'image : conditions signées à la publication. Null si la fonctionnalité est
            // éteinte, si la relation n'est pas chargée (listes : pas de N+1) ou si la mission n'en porte pas.
            'image_terms' => $this->imageTermsPayload($request, $requesterIsFace),
            'is_accepting_candidatures' => $this->isAcceptingCandidatures(),
            // Listings pre-load the flag (Mission::scopeWithPaidPaymentFlag); the query is the fallback.
            'has_paid_payment' => $hasPaidPayment,
            // Lot C3 : statut affiché, dérivé de status + type + has_paid_payment (aucune requête de plus).
            'display_status' => $displayStatus->value,
            'display_status_label' => $displayStatus->label(),
            // Owner-only: mirrors the exact rules of POST /producer/missions/{mission}/complete.
            'can_complete' => $this->when(! $requesterIsFace, fn () => array_key_exists('can_complete', $this->resource->getAttributes())
                ? (bool) $this->resource->getAttribute('can_complete')
                : $this->resource->canBeCompleted()),
            // Espace Producteur (faits posés par Mission::withProducerFacts / loadProducerFacts).
            'can_delete' => $this->when($hasProducerFacts, fn () => $this->resource->deletionBlocker() === null),
            'can_reopen' => $this->when($hasProducerFacts, fn () => $this->resource->canReopen()),
            'publication_commission' => $this->when($hasProducerFacts, fn () => $this->resource->refundablePublicationCommission()),
            // Lot B4 : places libérées (détail Producer uniquement, posé par MissionController::show).
            'freed_places_count' => $this->when(
                ! $requesterIsFace && array_key_exists('freed_places_count', $this->resource->getAttributes()),
                fn () => (int) $this->resource->getAttribute('freed_places_count'),
            ),
            'can_replace_freed_place' => $this->when(
                ! $requesterIsFace && array_key_exists('can_replace_freed_place', $this->resource->getAttributes()),
                fn () => (bool) $this->resource->getAttribute('can_replace_freed_place'),
            ),
            'can_add_places' => $this->when(
                ! $requesterIsFace && array_key_exists('can_add_places', $this->resource->getAttributes()),
                fn () => (bool) $this->resource->getAttribute('can_add_places'),
            ),
            // Changement de date : détail Producteur (posé par loadDetailAttributes) ou page mission Face
            // (posé par Face\MissionController::show, null sans demande). Omis ailleurs.
            'date_change' => $this->when(
                array_key_exists('date_change', $this->resource->getAttributes()),
                fn () => $this->resource->getAttribute('date_change'),
            ),
            'freed_places_refund_at' => $this->when(
                ! $requesterIsFace && array_key_exists('freed_places_count', $this->resource->getAttributes()),
                fn () => (int) $this->resource->getAttribute('freed_places_count') > 0
                    ? $this->resource->shootingDayStartsAt()?->toIso8601String()
                    : null,
            ),
            // Lot C1 : résumé du cycle de vie (détail Producer uniquement, posé par MissionController::show).
            'summary' => $this->when(
                ! $requesterIsFace && array_key_exists('summary', $this->resource->getAttributes()),
                fn () => $this->resource->getAttribute('summary'),
            ),
            // Lot D8 : marques des cartes côté Face (posées par MissionEligibility::annotate, listes Face).
            'my_candidature' => $this->when(
                $requesterIsFace && array_key_exists('eligibility', $this->resource->getAttributes()),
                fn () => $this->resource->getAttribute('my_candidature'),
            ),
            'my_candidature_label' => $this->when(
                $requesterIsFace && array_key_exists('eligibility', $this->resource->getAttributes()),
                fn () => $this->resource->getAttribute('my_candidature_label'),
            ),
            'eligibility' => $this->when(
                $requesterIsFace && array_key_exists('eligibility', $this->resource->getAttributes()),
                fn () => $this->resource->getAttribute('eligibility'),
            ),
            'candidatures_count' => $this->candidatures_count ?? ($this->whenLoaded('candidatures') ? $this->candidatures->count() : 0),
            'producer' => new ProducerResource($this->whenLoaded('producer')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Jamais d'e-mail ni de user agent. `requires_guardian` n'existe que pour une Face connectée.
     *
     * @return array<string, mixed>|null
     */
    private function imageTermsPayload(Request $request, bool $requesterIsFace): ?array
    {
        if (! config('image_contracts.enabled') || ! $this->resource->relationLoaded('imageTerms')) {
            return null;
        }

        $terms = $this->resource->imageTerms;
        if ($terms === null) {
            return null;
        }

        $payload = [
            'finalite' => $terms->finalite,
            'supports' => array_map(
                fn (string $value): array => ['value' => $value, 'label' => ImageContractSupport::from($value)->label()],
                $terms->supports,
            ),
            'territoire' => [
                'value' => $terms->territoire,
                'label' => ImageContractTerritoire::from($terms->territoire)->label(),
            ],
            'duree_annees' => $terms->duree_annees,
            'producer_signed_at' => $terms->producer_signed_at->toIso8601String(),
        ];

        // Le nom signé peut être le nom personnel du Producteur: le chat reste fermé avant paiement,
        // donc jamais à une Face (elle l'obtient après sa signature via `image_contract`).
        if (! $requesterIsFace) {
            $payload['producer_signed_name'] = $terms->producer_signed_name;
        }

        if ($requesterIsFace) {
            /** @var Face $face */
            $face = $request->user()->userable;
            $payload['requires_guardian'] = $face->isMinor();
        }

        return $payload;
    }
}
