<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AttendanceStatus;
use App\Enums\EscrowStatus;
use App\Exceptions\MoneyColumnImmutableException;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int|null $mission_payment_id
 * @property string|null $fedapay_transaction_id
 * @property int $candidature_id
 * @property int $face_id
 * @property int $montant_face_recoit
 * @property int|null $refunded_total Total rendu au Producteur, part de WeAct comprise. Null : ancienne règle, séquestre seul.
 * @property \App\Enums\EscrowStatus $escrow_status
 * @property \App\Enums\AttendanceStatus $attendance_status
 * @property \Carbon\Carbon|null $notified_at
 * @property \Carbon\Carbon|null $locked_at
 * @property string|null $attendance_dispute_message
 * @property \Carbon\Carbon|null $released_at
 * @property \Carbon\Carbon|null $refunded_at
 * @property \Carbon\Carbon|null $freed_at
 * @property int|null $replacement_of_entry_id
 * @property-read \App\Models\MissionPayment|null $missionPayment
 * @property-read \App\Models\Candidature|null $candidature
 * @property-read \App\Models\Face|null $face
 */
class MissionPaymentCandidature extends Model
{
    protected $fillable = [
        'mission_payment_id',
        'fedapay_transaction_id',
        'candidature_id',
        'face_id',
        'montant_face_recoit',
        'refunded_total',
        'escrow_status',
        'attendance_status',
        'locked_at',
        'released_at',
        'refunded_at',
        'notified_at',
        'attendance_dispute_message',
        'freed_at',
        'replacement_of_entry_id',
    ];

    /**
     * Colonnes de montant immuables après création (durcissement ugc-3-5).
     *
     * @var list<string>
     */
    private const IMMUTABLE_MONEY_COLUMNS = [
        'montant_face_recoit',
    ];

    protected static function booted(): void
    {
        static::updating(function (MissionPaymentCandidature $model): void {
            if ($model->isDirty(self::IMMUTABLE_MONEY_COLUMNS)) {
                throw new MoneyColumnImmutableException(
                    $model::class.' : colonnes de montant immuables après création ('
                    .implode(', ', array_keys(array_intersect_key(
                        $model->getDirty(),
                        array_flip(self::IMMUTABLE_MONEY_COLUMNS)
                    ))).')'
                );
            }
        });
    }

    protected function casts(): array
    {
        return [
            'escrow_status' => EscrowStatus::class,
            'attendance_status' => AttendanceStatus::class,
            'notified_at' => 'datetime',
            'montant_face_recoit' => 'integer',
            'refunded_total' => 'integer',
            'locked_at' => 'datetime',
            'released_at' => 'datetime',
            'refunded_at' => 'datetime',
            'freed_at' => 'datetime',
            'replacement_of_entry_id' => 'integer',
        ];
    }

    /** Fenêtre de contestation d'une absence par la Face (heures après notified_at). */
    public const DISPUTE_WINDOW_HOURS = 72;

    /**
     * Échéance de contestation = notified_at + 72 h (même règle que
     * Face\MissionAttendanceController et missions:settle-disputed-attendance).
     */
    public function contestDeadline(): ?CarbonInterface
    {
        return $this->notified_at?->copy()->addHours(self::DISPUTE_WINDOW_HOURS);
    }

    /**
     * @return BelongsTo<MissionPayment, $this>
     */
    public function missionPayment(): BelongsTo
    {
        return $this->belongsTo(MissionPayment::class);
    }

    /**
     * @return BelongsTo<Candidature, $this>
     */
    public function candidature(): BelongsTo
    {
        return $this->belongsTo(Candidature::class);
    }

    /**
     * @return BelongsTo<Face, $this>
     */
    public function face(): BelongsTo
    {
        return $this->belongsTo(Face::class);
    }
}
