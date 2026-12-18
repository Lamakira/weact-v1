<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasRouteUuid;
use App\Enums\DisputeResolutionOutcome;
use App\Enums\UgcDisputeReason;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Litige UGC : désaccord sur la réception du produit, signalé par une partie du deal et
 * tranché par l'admin. Écrit par UgcDisputeService ; UgcDisputeErasure en efface le message.
 *
 * `message` est réservé à son auteur et à l'admin : jamais dans une réponse, une
 * notification ou un e-mail destinés à l'autre partie.
 *
 * @property int $id
 * @property string $uuid
 * @property class-string<Booking|Candidature> $owner_type
 * @property int $owner_id
 * @property \App\Enums\UgcDisputeType $type
 * @property int|null $opened_by_user_id
 * @property \App\Enums\UgcDisputeReason|null $reason
 * @property string|null $message
 * @property \App\Enums\UgcDisputeStatus $status
 * @property \App\Enums\DisputeResolutionOutcome|null $outcome
 * @property string|null $admin_note
 * @property int|null $resolved_by_admin_id
 * @property int|null $refunded_amount
 * @property \Illuminate\Support\Carbon|null $place_reopened_until
 * @property \Illuminate\Support\Carbon $opened_at
 * @property \Illuminate\Support\Carbon|null $withdrawn_at
 * @property \Illuminate\Support\Carbon|null $resolved_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Booking|Candidature|null $owner
 * @property-read User|null $openedBy
 * @property-read Admin|null $resolvedBy
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ProductPhoto> $damagePhotos
 */
class UgcDispute extends Model
{
    use HasRouteUuid;

    /**
     * Clés morph volontairement HORS fillable : posées par $deal->ugcDisputes()->create().
     *
     * @var list<string>
     */
    protected $fillable = [
        'type',
        'opened_by_user_id',
        'reason',
        'message',
        'status',
        'outcome',
        'admin_note',
        'resolved_by_admin_id',
        'refunded_amount',
        'place_reopened_until',
        'opened_at',
        'withdrawn_at',
        'resolved_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => UgcDisputeType::class,
            'reason' => UgcDisputeReason::class,
            'status' => UgcDisputeStatus::class,
            'outcome' => DisputeResolutionOutcome::class,
            'refunded_amount' => 'integer',
            'place_reopened_until' => 'date',
            'opened_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by_user_id');
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'resolved_by_admin_id');
    }

    /**
     * Relation générique de ProductPhotoService::attach() ($owner->productPhotos()->create()).
     */
    public function productPhotos(): MorphMany
    {
        return $this->morphMany(ProductPhoto::class, 'owner')->orderBy('position');
    }

    /**
     * Photos d'un produit abîmé ou différent, jointes par la Face à son signalement (#314), sur le
     * disque privé. Réservées à l'admin : jamais dans une réponse destinée au Producteur.
     */
    public function damagePhotos(): MorphMany
    {
        return $this->morphMany(ProductPhoto::class, 'owner')
            ->where('kind', ProductPhoto::KIND_DAMAGE)
            ->orderBy('position');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', UgcDisputeStatus::Open);
    }

    /**
     * Litiges des deals dont la personne est partie, quel que soit leur auteur.
     *
     * @param  Builder<self>  $query
     */
    public function scopeInvolving(Builder $query, User $user): void
    {
        $query->where(function (Builder $query) use ($user): void {
            // bookings.face_id / producer_id = users.id.
            $query->whereHasMorph('owner', [Booking::class], fn (Builder $deal) => $deal
                ->where(fn (Builder $parties) => $parties->where('face_id', $user->id)->orWhere('producer_id', $user->id)));

            // candidatures.face_id = faces.id ; missions.producer_id = producers.id.
            match ($user->userable_type) {
                Face::class => $query->orWhereHasMorph('owner', [Candidature::class], fn (Builder $deal) => $deal
                    ->where('face_id', $user->userable_id)),
                Producer::class => $query->orWhereHasMorph('owner', [Candidature::class], fn (Builder $deal) => $deal
                    ->whereRelation('mission', 'producer_id', $user->userable_id)),
                default => null,
            };
        });
    }

    /**
     * Seul l'auteur d'une contestation, d'un signalement de produit abîmé ou d'un litige de prestation
     * (#321) le retire. Un « produit non reçu » n'a pas de retrait manuel : la Face confirme la réception.
     */
    public function canBeWithdrawnBy(User $user): bool
    {
        return in_array($this->type, [
            UgcDisputeType::ReceptionContested,
            UgcDisputeType::ProductDamaged,
            UgcDisputeType::FalseVisitConfirmation,
            UgcDisputeType::PrestationNotProvided,
        ], true)
            && $this->opened_by_user_id === $user->id;
    }

    /** Cette décision a clos le deal (une autre décision le laisse continuer). */
    public function hasClosed(Booking|Candidature $deal): bool
    {
        return $this->status === UgcDisputeStatus::Resolved
            && $deal->shipment?->isClosedByDispute() === true;
    }

    /** Motif affiché : celui de l'auteur, ou le libellé du type pour un produit non reçu. */
    public function reasonLabel(): string
    {
        return $this->reason?->label() ?? $this->type->label();
    }

    /** Formule du deal en litige : un deal payant porte une rémunération. */
    public function formulaLabel(): string
    {
        $source = $this->owner instanceof Candidature ? $this->owner->mission : $this->owner;
        if ($source?->montant_remuneration !== null) {
            return 'UGC payant';
        }

        return $source instanceof Booking && $source->isPrestation() ? 'UGC prestation seule' : 'UGC produit seul';
    }
}
