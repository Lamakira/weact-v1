<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\BookingStatus;
use App\Models\Admin;
use App\Models\Face;
use App\Models\User;
use App\Policies\BookingPolicy;
use App\Services\Ugc\PriceReviewService;
use App\Services\Ugc\UgcFacePay;
use App\Support\ImageContractPayload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Auth;

/**
 * @mixin \App\Models\Booking
 */
class BookingResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = Auth::user();

        return [
            'id' => $this->uuid,
            'realtime_channel_key' => $this->id,
            'face_id' => $this->face_id,
            'producer_id' => $this->producer_id,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'date_debut' => $this->date_debut?->toIso8601String(),
            'face_cancellation_deadline' => $this->faceCancellationDeadline()?->toIso8601String(),
            // Lot B10 : échéances tant que la demande attend (réponse de la Face / commission UGC).
            'face_response_deadline' => $this->status === BookingStatus::Pending
                ? $this->faceResponseDeadline()?->toIso8601String()
                : null,
            'ugc_commission_payment_deadline' => $this->status === BookingStatus::Pending && $this->commission_paid_at === null
                ? $this->ugcCommissionPaymentDeadline()?->toIso8601String()
                : null,
            // Lot C6 : date de clôture automatique, là où elle existe (payé relancé / confirmé par la Face seule).
            'auto_completion_at' => match ($this->status) {
                BookingStatus::Paid => $this->silentAutoCompleteDueAt()?->toIso8601String(),
                BookingStatus::ConfirmedByFace => $this->faceConfirmedAutoCompleteDueAt()?->toIso8601String(),
                default => null,
            },
            'date_fin' => $this->date_fin?->toIso8601String(),
            'duree_heures' => $this->duree_heures,
            'type_contenu' => $this->type_contenu,
            'type_compensation' => $this->type_compensation?->value,
            'type_compensation_label' => $this->type_compensation?->label($this->resource->isPrestation()),
            // Nature (#319) : `product` pour tout booking d'avant la prestation. Les champs de la
            // prestation sont nuls pour un produit ; son nom et sa valeur sont nom_produit et valeur_produit.
            'ugc_nature' => $this->type_contenu === 'UGC' ? $this->ugc_nature->value : null,
            'prestation_description' => $this->prestation_description,
            'prestation_location' => $this->prestation_location?->value,
            'prestation_location_label' => $this->prestation_location?->label(),
            'prestation_address' => $this->prestation_address,
            'validity_starts_on' => $this->validity_starts_on?->toDateString(),
            'validity_ends_on' => $this->validity_ends_on?->toDateString(),
            // Prestation acceptée, passage pas encore confirmé : clôture automatique à cet instant (#322), et fin
            // du droit de la signaler non assurée. Null dans tous les autres cas.
            'no_show_closes_at' => $this->noShowClosesAtWhileAwaited()?->toIso8601String(),
            'nom_produit' => $this->nom_produit,
            'valeur_produit' => $this->valeur_produit,
            'nombre_videos' => $this->nombre_videos,
            'montant_remuneration' => $this->montant_remuneration,
            'commission_ugc' => $this->commission_ugc,
            'lieu' => $this->lieu,
            'message' => $this->message,
            'tarif_base' => $this->tarif_base,
            'montant_total_producteur' => $this->montant_total_producteur,
            'montant_face_recoit' => $this->montant_face_recoit,
            // Deal UGC : part de la Face rendue au Producteur, finir les vidéos ne paie plus rien.
            'face_pay_returned' => $this->when(
                UgcFacePay::isLoaded($this->resource),
                fn () => UgcFacePay::wasReturned($this->resource),
            ),
            'cancellation_reason' => $this->cancellation_reason,
            'custom_cancellation_reason' => $this->custom_cancellation_reason,
            'fedapay_transaction_id' => $user && $user->id === $this->producer_id ? $this->fedapay_transaction_id : null,
            'payment_mode' => $this->payment_mode,
            'accepted_at' => $this->accepted_at?->toISOString(),
            // Lot B11 : échéance de paiement (accepted_at + 24 h) tant que le booking attend son paiement.
            'payment_deadline' => $this->status === BookingStatus::Accepted
                ? $this->paymentDeadline()?->toIso8601String()
                : null,
            // Présent uniquement quand le contrôleur a fait loadExists('escrowTransaction') (show).
            'was_paid' => $this->when(
                array_key_exists('escrow_transaction_exists', $this->resource->getAttributes()),
                fn () => (bool) $this->resource->getAttribute('escrow_transaction_exists'),
            ),
            'settlement_due_at' => $this->settlement_due_at?->toIso8601String(),
            'disputed_at' => $this->disputed_at?->toIso8601String(),
            'dispute_resolved_at' => $this->dispute_resolved_at?->toIso8601String(),
            'dispute_outcome' => $this->dispute_outcome,
            'completion_reminder_sent_at' => $this->completion_reminder_sent_at?->toIso8601String(),
            // Message de contestation : visible de la Face concernée et des admins uniquement.
            'dispute_message' => $user instanceof Admin || ($user && $user->id === $this->face_id)
                ? $this->dispute_message
                : null,
            'shipment' => new ShipmentResource($this->whenLoaded('shipment')),
            // Litige UGC : clé absente hors deal expédié, pour un tiers ou sans les relations préchargées.
            'ugc_dispute' => UgcDisputeContextResource::forViewer($this->resource, $user),
            'deliverables' => DeliverableResource::collection($this->whenLoaded('deliverables')),
            // Photos produit UGC (spec photos produit) — whenLoaded : la clé est OMISE
            // sur les listes (pas de photo sur les teasers), chargée sur show/store.
            'product_photos' => ProductPhotoResource::collection($this->whenLoaded('productPhotos')),
            // Preuve de prix (#315) : nouveau régime (C1), et preuves sur le détail seulement (whenLoaded).
            'price_proof_required' => (bool) $this->price_proof_required,
            // Chat fermé jusqu'au début du deal : la Face ne reçoit les preuves (liens, fichiers) qu'à son ouverture,
            // pour qu'un contact qu'elles portent ne contourne pas ce verrou. Producteur et admin : toujours.
            'price_proofs' => $this->when(
                $this->priceProofsVisibleTo($user),
                fn () => PriceProofResource::collection($this->whenLoaded('priceProofs')),
            ),
            // Vérification par l'admin d'une demande sans preuve (#316) : la Face ne voit jamais une
            // demande retenue ; le motif d'un refus est pour le Producteur seul.
            'price_review_status' => $this->price_review_status?->value,
            'price_review_note' => $user && $user->id === $this->producer_id ? $this->price_review_note : null,
            'price_review_expires_at' => (PriceReviewService::expiry($this->resource)['at'] ?? null)?->toIso8601String(),
            // Autorisation d'image : null si la fonctionnalité est désactivée, si le booking n'en
            // porte pas, ou sur les listes (relation non chargée : pas de N+1).
            'image_contract' => $this->imageContractPayload($user),
            // Changement de date : détail et réponses des actions seulement (posé par BookingController).
            'date_change' => $this->when(
                array_key_exists('date_change', $this->resource->getAttributes()),
                fn () => $this->resource->getAttribute('date_change'),
            ),
            'face' => new UserResource($this->whenLoaded('face')),
            'producer' => new UserResource($this->whenLoaded('producer')),
            'can_accept' => $user && $user->can('accept', $this->resource),
            'can_refuse' => $user && $user->can('refuse', $this->resource),
            'can_pay' => $user && $user->can('pay', $this->resource),
            // Short-circuit: skip the DB exists() check for non-completed bookings
            // to avoid N+1 on list endpoints.
            // Liste uniquement (BookingController::index) : « faut-il agir maintenant ? » = Booking::toProcess.
            'requires_my_action' => $this->when(
                array_key_exists('requires_my_action', $this->resource->getAttributes()),
                fn () => (bool) $this->resource->getAttribute('requires_my_action'),
            ),
            'can_rate' => $user && $this->status === BookingStatus::Completed && $this->canRate($user),
            'my_rating' => $this->when(
                $this->resource->relationLoaded('raterBookingRating'),
                fn () => $this->raterBookingRating ? new BookingRatingResource($this->raterBookingRating) : null,
                null,
            ),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Lecteurs nommés seulement, tout autre lecteur n'a rien : l'admin, le Producteur du booking, et la
     * Face une fois le chat ouvert. Un admin n'est jamais la Face, même si son identifiant (autre table)
     * tombe sur le sien.
     */
    private function priceProofsVisibleTo(?object $user): bool
    {
        if ($user instanceof Admin) {
            return true;
        }
        if (! $user instanceof User) {
            return false;
        }
        if ($user->id === $this->producer_id) {
            return true;
        }

        return $user->id === $this->face_id
            && in_array($this->status, BookingPolicy::chatReadableStatuses($this->type_contenu === 'UGC'), true);
    }

    /**
     * Jamais d'e-mail complet ni de user agent : seulement les noms, dates et conditions.
     *
     * @return array<string, mixed>|null
     */
    private function imageContractPayload(?object $user): ?array
    {
        if (! config('image_contracts.enabled') || ! $this->resource->relationLoaded('imageContract')) {
            return null;
        }

        $contract = $this->resource->imageContract;
        if ($contract === null) {
            return null;
        }

        $payload = ImageContractPayload::for($contract);

        if ($user !== null && $user->id === $this->face_id) {
            $profile = $user->userable;
            $payload['requires_guardian'] = ! $contract->isSignedByFace()
                && $profile instanceof Face
                && $profile->isMinor();
        }

        return $payload;
    }

    /**
     * The policy (the real gate for POST rate) always runs its own query. The list
     * pre-loads `viewer_has_rated` for the authenticated viewer (BookingController::index):
     * only this resource trusts it, to avoid one exists() per completed booking.
     */
    private function canRate(object $user): bool
    {
        if (! array_key_exists('viewer_has_rated', $this->resource->getAttributes())) {
            return $user->can('rate', $this->resource);
        }

        $isParty = $user->id === $this->face_id || $user->id === $this->producer_id;

        return $isParty && ! (bool) $this->resource->getAttribute('viewer_has_rated');
    }
}
