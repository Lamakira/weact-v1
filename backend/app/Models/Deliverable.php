<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasRouteUuid;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\UgcTunnelStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Livrable vidéo d'un deal UGC (tunnel étape 5, FR6/FR7) — owner polymorphe :
 * Booking (deal direct) | Candidature (Face engagée sur mission UGC). Le tunnel
 * porte 2 livrables canoniques fixes : unboxing (7 j) + avis (14 j). La ligne
 * naît À L'UPLOAD en in_review (D-4.1.b), jamais à la réception ; 4.1 n'écrit
 * que l'unboxing. La validation Producteur (validated/rejected/retouche,
 * validated_at, review_note) et l'avis arrivent en 4.3.
 *
 * @property int $id
 * @property string $uuid
 * @property string $owner_type
 * @property int $owner_id
 * @property \App\Enums\DeliverableKind $kind
 * @property \App\Enums\DeliverableValidationStatus $validation_status
 * @property \Illuminate\Support\Carbon $chrono_started_at
 * @property \Illuminate\Support\Carbon $deadline_at
 * @property string $video_path
 * @property string|null $thumbnail_path
 * @property int|null $duree_seconds
 * @property string|null $review_note
 * @property \Illuminate\Support\Carbon|null $validated_at
 * @property \Illuminate\Support\Carbon|null $withdrawn_at Retirée au Producteur par un litige qui a clos le deal
 * @property \Illuminate\Support\Carbon|null $submitted_at
 * @property int $review_paused_seconds Temps de pause d'un signalement « produit abîmé » (#314), ajouté à l'échéance de revue
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Booking|Candidature|null $owner
 */
class Deliverable extends Model
{
    use HasFactory;
    use HasRouteUuid;

    /**
     * Clés morph volontairement HORS fillable : posées par la relation
     * $owner->deliverables()->create(), jamais mass-assignées depuis l'input
     * (calque Shipment).
     *
     * @var list<string>
     */
    protected $fillable = [
        'kind',
        'validation_status',
        'chrono_started_at',
        'deadline_at',
        'video_path',
        'thumbnail_path',
        'duree_seconds',
        'review_note',
        'validated_at',
        'submitted_at',
        'review_paused_seconds',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => DeliverableKind::class,
            'validation_status' => DeliverableValidationStatus::class,
            'chrono_started_at' => 'datetime',
            'deadline_at' => 'datetime',
            'duree_seconds' => 'integer',
            'validated_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'submitted_at' => 'datetime',
            'review_paused_seconds' => 'integer',
        ];
    }

    /**
     * Livrables en revue (in_review) d'un Producteur, sur les deux types d'owner. Asymétrie FK :
     * booking via users.id, candidature via producers.id (mission.producer_id). Même règle que
     * l'inbox de validation (UgcDeliverableValidationController::index), utilisable en COUNT.
     *
     * @param  Builder<Deliverable>  $query
     */
    public function scopeInReviewForProducer(Builder $query, User $user): void
    {
        $query->where('validation_status', DeliverableValidationStatus::InReview->value)
            ->notClosedByDispute()
            ->notPausedByDispute()
            ->where(function (Builder $q) use ($user): void {
                $q->whereHasMorph('owner', [Booking::class], fn (Builder $b) => $b->where('producer_id', $user->id))
                    ->orWhereHasMorph('owner', [Candidature::class], fn (Builder $c) => $c
                        ->whereHas('mission', fn (Builder $m) => $m->where('producer_id', $user->userable_id)));
            });
    }

    /**
     * Écarte les livrables d'un deal clos par litige : une vidéo déposée pendant le litige reste
     * `in_review`, mais le service refuse toute décision dessus. À poser sur chaque requête qui
     * PROPOSE une vidéo à valider. Filtre négatif : les autres états d'envoi ne changent pas.
     *
     * @param  Builder<Deliverable>  $query
     */
    public function scopeNotClosedByDispute(Builder $query): void
    {
        $query->whereNotExists(fn (QueryBuilder $shipment) => $shipment
            ->selectRaw('1')
            ->from('shipments')
            ->whereColumn('shipments.owner_type', 'deliverables.owner_type')
            ->whereColumn('shipments.owner_id', 'deliverables.owner_id')
            ->where('shipments.tunnel_status', UgcTunnelStatus::ClosedByDispute->value));
    }

    /**
     * Écarte les livrables d'un deal dont les délais sont arrêtés par un signalement « produit abîmé »
     * (#314) : aucune décision n'est possible avant celle de l'administrateur.
     *
     * @param  Builder<Deliverable>  $query
     */
    public function scopeNotPausedByDispute(Builder $query): void
    {
        $query->whereNotExists(fn (QueryBuilder $shipment) => $shipment
            ->selectRaw('1')
            ->from('shipments')
            ->whereColumn('shipments.owner_type', 'deliverables.owner_type')
            ->whereColumn('shipments.owner_id', 'deliverables.owner_id')
            ->whereNotNull('shipments.deadlines_paused_at'));
    }

    /** Échéance indicative de revue du Producteur, décalée du temps de pause (#314). */
    public function reviewDueAt(): ?CarbonInterface
    {
        return $this->submitted_at?->copy()
            ->addHours((int) config('ugc.deliverable_review_sla_hours', 48))
            ->addSeconds((int) $this->review_paused_seconds);
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }
}
