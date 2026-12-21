<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasRouteUuid;
use App\Enums\CommissionSupplementStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Complément de commission (#318, contrat C10) : commission sur la valeur réelle moins celle déjà
 * payée, enregistré quand l'admin classe une sous-déclaration en écart prouvé. Payé par FedaPay comme
 * une commission (CommissionSupplementPaymentService) ; impayé, il bloque tout nouvel UGC ; annulé si la
 * commission du deal est rendue avant, ou par l'admin ; rendu sur le portefeuille si elle est rendue après.
 *
 * @property int $id
 * @property string $uuid
 * @property int $reliability_report_id
 * @property int $producer_user_id
 * @property int $amount
 * @property CommissionSupplementStatus $status
 * @property string|null $fedapay_transaction_id
 * @property \Illuminate\Support\Carbon|null $paid_at
 * @property \Illuminate\Support\Carbon|null $cancelled_at
 * @property \Illuminate\Support\Carbon|null $refunded_at Complément payé rendu avec la commission du deal
 * @property int|null $cancelled_by
 * @property string|null $cancel_note Réservée au back-office, jamais montrée au Producteur
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read ReliabilityReport $reliabilityReport
 * @property-read User|null $producerUser
 */
class CommissionSupplement extends Model
{
    use HasRouteUuid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'reliability_report_id',
        'producer_user_id',
        'amount',
        'status',
        'fedapay_transaction_id',
        'paid_at',
        'cancelled_at',
        'refunded_at',
        'cancelled_by',
        'cancel_note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'status' => CommissionSupplementStatus::class,
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ReliabilityReport, $this>
     */
    public function reliabilityReport(): BelongsTo
    {
        return $this->belongsTo(ReliabilityReport::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function producerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'producer_user_id');
    }

    /** Seul un complément encore dû s'annule. */
    public function canBeCancelled(): bool
    {
        return $this->status === CommissionSupplementStatus::Pending;
    }

    /**
     * Annulé par l'admin, et non par le remboursement de la commission. Lu sur la note, obligatoire :
     * `cancelled_by` redevient nul si le compte de l'admin est supprimé.
     */
    public function cancelledByAdmin(): bool
    {
        return $this->cancel_note !== null;
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->where('status', CommissionSupplementStatus::Pending);
    }
}
