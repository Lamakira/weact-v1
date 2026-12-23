<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FinancialEventType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property FinancialEventType $type
 * @property int|null $booking_id
 * @property int $amount
 * @property string|null $fedapay_ref
 * @property string|null $idempotency_key
 * @property string|null $status
 * @property array<string, mixed>|null $metadata
 */
class FinancialEvent extends Model
{
    use HasFactory;

    /**
     * Prevent update and delete operations — FinancialEvent is an immutable audit trail.
     */
    protected static function booted(): void
    {
        static::updating(function () {
            throw new \RuntimeException('FinancialEvent records are immutable and cannot be updated.');
        });

        static::deleting(function () {
            throw new \RuntimeException('FinancialEvent records are immutable and cannot be deleted.');
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'type',
        'booking_id',
        'amount',
        'fedapay_ref',
        'idempotency_key',
        'status',
        'metadata',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => FinancialEventType::class,
            'metadata' => 'array',
            'amount' => 'integer',
        ];
    }

    /**
     * Début de la clé d'idempotence d'un versement ou remboursement de place de mission ; l'id de la
     * place suit. Partagé entre l'écriture et les lectures qui relient l'événement à sa place.
     */
    public static function missionPlaceKeyPrefix(FinancialEventType $type): string
    {
        return "mission_attendance_{$type->value}:";
    }

    /**
     * Clé du remboursement du reste (part de WeAct) d'une place UGC dont le séquestre est déjà rendu.
     * Distincte de celle du séquestre : les lectures qui relient un seul événement à la place l'ignorent.
     */
    public static function missionPlaceFeeRefundKey(int $entryId): string
    {
        return "mission_place_fee_refund:{$entryId}";
    }

    /** Clé du remboursement de la commission de publication d'une mission prestation (#339) : un seul par mission. */
    public static function missionCommissionRefundKey(int $missionId): string
    {
        return "mission_commission_refund:{$missionId}";
    }

    /**
     * Get the booking for this financial event.
     */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /**
     * Scope: filter by booking ID.
     */
    public function scopeForBooking(Builder $query, int $bookingId): Builder
    {
        return $query->where('booking_id', $bookingId);
    }

    /**
     * Scope: filter by event type.
     */
    public function scopeOfType(Builder $query, FinancialEventType $type): Builder
    {
        return $query->where('type', $type);
    }

    /**
     * Scope: filter by idempotency key.
     */
    public function scopeWithIdempotencyKey(Builder $query, string $key): Builder
    {
        return $query->where('idempotency_key', $key);
    }

    /**
     * Check if a FinancialEvent with the given idempotency key exists.
     */
    public static function existsForKey(string $idempotencyKey): bool
    {
        return static::withIdempotencyKey($idempotencyKey)->exists();
    }
}
