<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasRouteUuid;
use App\Enums\ReliabilityReportStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Signalement de fiabilité (#317, contrat C7) : une Face a répondu « Non » à la question de valeur.
 * Distinct du litige UGC : il ne touche jamais à l'argent du deal ni à son tunnel. Créé par
 * ReliabilityReportService, classé par l'admin. Réservé au back-office : jamais dans une réponse
 * destinée au Producteur.
 *
 * @property int $id
 * @property string $uuid
 * @property int|null $shipment_id
 * @property class-string<Booking|Candidature> $owner_type
 * @property int $owner_id
 * @property int $producer_user_id
 * @property int|null $declared_value
 * @property int|null $actual_value
 * @property ReliabilityReportStatus $status
 * @property \Illuminate\Support\Carbon|null $decided_at
 * @property int|null $decided_by
 * @property string|null $admin_note
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Booking|Candidature|null $owner
 * @property-read Shipment|null $shipment
 * @property-read User|null $producerUser
 * @property-read Admin|null $decidedBy
 * @property-read CommissionSupplement|null $commissionSupplement
 */
class ReliabilityReport extends Model
{
    use HasRouteUuid;

    /**
     * Clés morph volontairement HORS fillable : posées par ReliabilityReportService.
     *
     * @var list<string>
     */
    protected $fillable = [
        'shipment_id',
        'producer_user_id',
        'declared_value',
        'actual_value',
        'status',
        'decided_at',
        'decided_by',
        'admin_note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'declared_value' => 'integer',
            'actual_value' => 'integer',
            'status' => ReliabilityReportStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<Shipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function producerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'producer_user_id');
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'decided_by');
    }

    /**
     * @return HasOne<CommissionSupplement, $this>
     */
    public function commissionSupplement(): HasOne
    {
        return $this->hasOne(CommissionSupplement::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', ReliabilityReportStatus::Open);
    }
}
