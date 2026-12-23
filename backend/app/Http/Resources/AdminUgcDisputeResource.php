<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\EscrowStatus;
use App\Enums\UgcTunnelStatus;
use App\Http\Resources\Concerns\DescribesUgcDealParties;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\Shipment;
use App\Models\UgcDispute;
use App\Services\Ugc\UgcDeadlineService;
use App\Services\Ugc\UgcDisputeAmounts;
use App\Services\Ugc\UgcDisputeOptions;
use App\Support\Money;
use App\Support\UgcPrestation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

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
    use DescribesUgcDealParties;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $dispute = $this->resource;
        $deal = $dispute->owner;
        if ($deal !== null) {
            UgcPrestation::shareDealWithFollowUp($deal);
        }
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
            'shipment' => $deal?->shipment === null ? null : $this->shipment($deal->shipment, UgcPrestation::is($deal)),
            'product_photos' => ProductPhotoResource::collection(
                ($deal instanceof Candidature ? $deal->mission?->productPhotos : $deal?->productPhotos) ?? []
            ),
            'reception_photos' => ProductPhotoResource::collection($deal?->shipment->receptionPhotos ?? []),
            // Photos jointes par la Face à un signalement de produit abîmé (#314) : l'admin seul les voit.
            'damage_photos' => ProductPhotoResource::collection($dispute->damagePhotos),
            // Preuve de prix (#315) : celle du booking, ou celle de la mission pour une place.
            'price_proofs' => PriceProofResource::collection(
                ($deal instanceof Candidature ? $deal->mission?->priceProofs : $deal?->priceProofs) ?? []
            ),
            // Toutes les vidéos du deal, retirées au Producteur comprises : l'admin garde la preuve (#313).
            'videos' => $deal === null ? [] : $deal->deliverables->map(fn (Deliverable $video): array => $this->video($video))->values()->all(),
            'options' => app(UgcDisputeOptions::class)->for($dispute),
            'outcome' => $dispute->outcome?->value,
            'outcome_label' => $dispute->outcome?->label(),
            'admin_note' => $dispute->admin_note,
            'resolved_by_name' => $dispute->resolvedBy?->name,
            'resolved_at' => $dispute->resolved_at?->toIso8601String(),
            'withdrawn_at' => $dispute->withdrawn_at?->toIso8601String(),
        ];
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
            // Prestation (#321, #332) : nature et période de validité, à la place d'un colis.
            'nature' => UgcPrestation::is($deal) ? 'prestation' : 'product',
            'validity_starts_on' => $source?->validity_starts_on?->toDateString(),
            'validity_ends_on' => $source?->validity_ends_on?->toDateString(),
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
                // Place rendue en entier (#330) : part de WeAct comprise, pas le seul séquestre.
                Money::format($escrow['status'] === EscrowStatus::Refunded && $deal instanceof Candidature ? $amounts->returned($deal) : $escrow['amount']),
                $settled,
                $escrow['settled_at'] === null ? '' : ' le '.Booking::formatForBusiness($escrow['settled_at'], 'd/m/Y'),
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function video(Deliverable $video): array
    {
        $ttl = (int) config('ugc.video_url_ttl_minutes', 30);

        return [
            'id' => $video->uuid,
            'kind_label' => $video->kind->labelFor(UgcPrestation::is($video)),
            'validation_status_label' => $video->validation_status->label(),
            'validated_at' => $video->validated_at?->toIso8601String(),
            'withdrawn_at' => $video->withdrawn_at?->toIso8601String(),
            'video_url' => URL::temporarySignedRoute('admin.ugc-deliverables.video', now()->addMinutes($ttl), ['deliverable' => $video->uuid]),
            'thumbnail_url' => $video->thumbnail_path === null ? null
                : URL::temporarySignedRoute('admin.ugc-deliverables.thumbnail', now()->addMinutes($ttl), ['deliverable' => $video->uuid]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function shipment(Shipment $shipment, bool $prestation): array
    {
        return [
            'transporteur' => $shipment->transporteur,
            'numero_suivi' => $shipment->numero_suivi,
            'note_envoi' => $shipment->note_envoi,
            'shipped_at' => $shipment->shipped_at?->toIso8601String(),
            'recu_le' => $shipment->recu_le?->toIso8601String(),
            'step_label' => $shipment->tunnel_status === UgcTunnelStatus::Received
                ? ($prestation ? 'Vidéo sur place attendue' : 'Unboxing attendu')
                : $shipment->tunnel_status->labelFor($prestation),
            // Délais arrêtés par un signalement « produit abîmé » ouvert (#314) : aucune échéance ne court.
            'face_deadline_at' => $shipment->deadlinesArePaused()
                ? null
                : (app(UgcDeadlineService::class)->chronoWindowFor($shipment)['deadline'] ?? null)?->toIso8601String(),
        ];
    }
}
