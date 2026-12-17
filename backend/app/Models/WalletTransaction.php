<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $booking_id
 * @property string $type
 * @property int $amount
 * @property string|null $reference
 * @property string|null $description
 * @property string $status
 * @property \Illuminate\Support\Carbon $created_at
 */
class WalletTransaction extends Model
{
    use HasFactory;

    /** Solde auquel la personne a renoncé en supprimant son compte : un débit, mais pas un retrait. */
    public const WAIVED_DESCRIPTION = 'Solde abandonné à la suppression du compte';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'booking_id',
        'type',
        'amount',
        'reference',
        'description',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /**
     * Retraits versés, sans les soldes abandonnés (SmallBalanceWaiver).
     *
     * @param  Builder<static>  $query
     */
    public function scopeCompletedWithdrawals(Builder $query): void
    {
        $query->where('type', 'debit')
            ->where('status', 'completed')
            ->where(fn (Builder $kept) => $kept
                ->whereNull('description')
                ->orWhere('description', '!=', self::WAIVED_DESCRIPTION));
    }
}
