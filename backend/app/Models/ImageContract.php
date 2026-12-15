<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasRouteUuid;
use App\Enums\CompensationType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Autorisation d'utilisation de l'image entre une Face et un Producteur (un contrat par booking ou par candidature).
 * WeAct archive ; les user agents ne sont jamais exposés.
 *
 * @property int $id
 * @property string $uuid
 * @property int|null $booking_id
 * @property int|null $candidature_id
 * @property string $template_version
 * @property string $finalite
 * @property list<string> $supports
 * @property string $territoire
 * @property int $duree_annees
 * @property array<string, mixed> $snapshot
 * @property string $producer_signed_name
 * @property \Illuminate\Support\Carbon $producer_signed_at
 * @property string $producer_signed_email_masked
 * @property string|null $face_signed_name
 * @property \Illuminate\Support\Carbon|null $face_signed_at
 * @property string|null $face_signed_email_masked
 * @property string|null $producer_user_agent
 * @property string|null $face_user_agent
 * @property string|null $guardian_name
 * @property string|null $guardian_relation
 * @property string|null $pdf_path
 * @property string|null $pdf_sha256
 * @property \Illuminate\Support\Carbon|null $effective_at
 * @property \Illuminate\Support\Carbon|null $voided_at
 * @property \Illuminate\Support\Carbon|null $copies_sent_at
 * @property-read Booking|null $booking
 * @property-read Candidature|null $candidature
 */
class ImageContract extends Model
{
    use HasRouteUuid;

    public const STATUS_AWAITING_FACE = 'awaiting_face';

    public const STATUS_SIGNED = 'signed';

    public const STATUS_EFFECTIVE = 'effective';

    public const STATUS_VOID = 'void';

    /** @var list<string> */
    protected $fillable = [
        'booking_id',
        'candidature_id',
        'template_version',
        'finalite',
        'supports',
        'territoire',
        'duree_annees',
        'snapshot',
        'producer_signed_name',
        'producer_signed_at',
        'producer_signed_email_masked',
        'face_signed_name',
        'face_signed_at',
        'face_signed_email_masked',
        'producer_user_agent',
        'face_user_agent',
        'guardian_name',
        'guardian_relation',
        'pdf_path',
        'pdf_sha256',
        'effective_at',
        'voided_at',
        'copies_sent_at',
    ];

    /** @var list<string> */
    protected $hidden = ['producer_user_agent', 'face_user_agent'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'supports' => 'array',
            'snapshot' => 'array',
            'duree_annees' => 'integer',
            'producer_signed_at' => 'datetime',
            'face_signed_at' => 'datetime',
            'effective_at' => 'datetime',
            'voided_at' => 'datetime',
            'copies_sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Booking, $this>
     */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /**
     * @return BelongsTo<Candidature, $this>
     */
    public function candidature(): BelongsTo
    {
        return $this->belongsTo(Candidature::class);
    }

    /**
     * Prise d'effet à la réception du produit, confirmée par la Face ou enregistrée sur décision de
     * l'admin : la contrepartie d'un deal « produit seul » est le produit. Sans effet sur un deal
     * payant (la Face y est payée en argent : prise d'effet à la complétion ou au versement).
     */
    public static function markEffectiveOnReception(Booking|Candidature $deal): void
    {
        $compensation = $deal instanceof Booking ? $deal->type_compensation : $deal->mission?->type_compensation;
        if ($compensation === CompensationType::Product) {
            self::markEffective($deal instanceof Booking ? 'booking_id' : 'candidature_id', $deal->id);
        }
    }

    /**
     * Prise d'effet du contrat d'une candidature : exige la signature de la Face, jamais sur un
     * contrat annulé. Écrite après le commit de la transaction appelante (un rollback l'annule avec le reste,
     * une erreur avalée ne laisse rien d'écrit hors transaction). Non fatale : l'événement métier est déjà acquis.
     */
    public static function markEffectiveForCandidature(int $candidatureId): void
    {
        self::markEffective('candidature_id', $candidatureId);
    }

    private static function markEffective(string $ownerColumn, int $ownerId): void
    {
        DB::afterCommit(function () use ($ownerColumn, $ownerId): void {
            try {
                self::query()
                    ->where($ownerColumn, $ownerId)
                    ->whereNotNull('face_signed_at')
                    ->whereNull('effective_at')
                    ->whereNull('voided_at')
                    ->update(['effective_at' => now()]);
            } catch (\Throwable $e) {
                Log::warning('Image contract effectiveness failed', [
                    $ownerColumn => $ownerId,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    /**
     * Annule le contrat d'une candidature qui n'a pas pris effet. Une prise d'effet acquise n'est
     * jamais annulée. Écrite après le commit de la transaction appelante (voir markEffectiveForCandidature).
     * Non fatale : l'événement métier est déjà acquis.
     */
    public static function voidForCandidature(int $candidatureId): void
    {
        self::voidNotEffective('candidature_id', $candidatureId);
    }

    /** Même règle que voidForCandidature, pour le contrat d'un booking. */
    public static function voidForBooking(int $bookingId): void
    {
        self::voidNotEffective('booking_id', $bookingId);
    }

    private static function voidNotEffective(string $ownerColumn, int $ownerId): void
    {
        // Les ids sont lus ICI (lecture seule) : une suppression de mission dans la même transaction met
        // candidature_id à null avant le commit, l'écriture différée cible donc les contrats par id.
        try {
            $ids = self::query()
                ->where($ownerColumn, $ownerId)
                ->whereNull('effective_at')
                ->whereNull('voided_at')
                ->pluck('id')
                ->all();
        } catch (\Throwable $e) {
            Log::warning('Image contract void failed', [
                $ownerColumn => $ownerId,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if ($ids === []) {
            return;
        }

        DB::afterCommit(function () use ($ids, $ownerColumn, $ownerId): void {
            try {
                self::query()
                    ->whereKey($ids)
                    ->whereNull('effective_at')
                    ->whereNull('voided_at')
                    ->update(['voided_at' => now()]);
            } catch (\Throwable $e) {
                Log::warning('Image contract void failed', [
                    $ownerColumn => $ownerId,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    public function isSignedByFace(): bool
    {
        return $this->face_signed_at !== null;
    }

    /** Une prise d'effet acquise ne repasse jamais à « annulé ». */
    public function status(): string
    {
        if ($this->effective_at !== null) {
            return self::STATUS_EFFECTIVE;
        }

        if ($this->voided_at !== null) {
            return self::STATUS_VOID;
        }

        return $this->isSignedByFace() ? self::STATUS_SIGNED : self::STATUS_AWAITING_FACE;
    }

    /** Référence lisible portée par le PDF et les e-mails. */
    public function reference(): string
    {
        return 'WEACT-IMG-'.strtoupper(substr(str_replace('-', '', $this->uuid), 0, 8));
    }
}
