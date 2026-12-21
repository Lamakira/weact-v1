<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasRouteUuid;
use App\Enums\UgcSuspensionAppealStatus;
use App\Enums\UgcSuspensionReason;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Suspension douce UGC d'une Face (épic 5, story 5.1) — coupe l'accès UGC + gèle
 * le premium (via FaceEntitlementService::isUgcSuspended) SANS bloquer le login.
 * Une seule ligne active par Face (reactivated_at IS NULL), garantie
 * applicativement par UgcSuspensionService (lockForUpdate + garde).
 *
 * @property int $id
 * @property string $uuid
 * @property int $face_id
 * @property int|null $shipment_id
 * @property \App\Enums\UgcSuspensionReason $reason
 * @property \App\Enums\UgcSuspensionAppealStatus $appeal_status
 * @property \Illuminate\Support\Carbon $suspended_at
 * @property \Illuminate\Support\Carbon|null $reactivated_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Face|null $face
 * @property-read \App\Models\Shipment|null $shipment
 */
class UgcSuspension extends Model
{
    use HasRouteUuid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'face_id',
        'shipment_id',
        'reason',
        'appeal_status',
        'suspended_at',
        'reactivated_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => UgcSuspensionReason::class,
            'appeal_status' => UgcSuspensionAppealStatus::class,
            'suspended_at' => 'datetime',
            'reactivated_at' => 'datetime',
        ];
    }

    /** Dernier instant pour « Terminer en retard ». Au-delà, une place de mission jamais reprise est libérée. */
    public function resumeDeadline(): Carbon
    {
        return $this->suspended_at->copy()->addDays((int) config('ugc.suspension_days', 7));
    }

    /**
     * Fenêtre de « Terminer en retard » dépassée pour ce deal, que la suspension soit levée ou non. La plus
     * récente compte, entre celles du deal et celles de la Face : le deuxième deal d'une Face déjà suspendue
     * n'a pas de suspension à lui, et un deal qui a continué après la levée de la sienne suit la suspension
     * en cours de la Face (revue de #325).
     *
     * @param  int  $faceId  faces.id
     */
    public static function resumeWindowPassed(Shipment $shipment, int $faceId): bool
    {
        $suspension = self::query()
            ->where(fn ($query) => $query->where('shipment_id', $shipment->id)->orWhere('face_id', $faceId))
            ->latest('suspended_at')
            ->latest('id')
            ->first();

        return $suspension !== null && now()->greaterThan($suspension->resumeDeadline());
    }

    public function face(): BelongsTo
    {
        return $this->belongsTo(Face::class);
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }
}
