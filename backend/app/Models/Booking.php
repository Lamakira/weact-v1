<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasRouteUuid;
use App\Concerns\ScopesBookingsToProcess;
use App\Enums\BookingStatus;
use App\Enums\CompensationType;
use App\Enums\ErrorCodes;
use App\Enums\PrestationLocation;
use App\Enums\PriceReviewStatus;
use App\Enums\UgcNature;
use App\Enums\UgcRefundReason;
use App\Enums\UgcTunnelStatus;
use App\Exceptions\CodedValidationException;
use App\Exceptions\MoneyColumnImmutableException;
use App\Policies\BookingPolicy;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * @property int $id
 * @property string $uuid
 * @property \App\Enums\BookingStatus $status
 * @property \Carbon\CarbonInterface|null $accepted_at
 * @property \Carbon\CarbonInterface|null $payment_reminder_sent_at
 * @property \Carbon\CarbonInterface|null $response_reminder_sent_at
 * @property \Carbon\CarbonInterface|null $shooting_reminder_sent_at
 * @property \Carbon\CarbonInterface|null $date_debut
 * @property \Carbon\CarbonInterface|null $date_fin
 * @property int $face_id
 * @property int $producer_id
 * @property int|null $duree_heures
 * @property string $type_contenu
 * @property \App\Enums\CompensationType|null $type_compensation
 * @property string|null $nom_produit
 * @property int|null $valeur_produit
 * @property int|null $nombre_videos
 * @property int|null $montant_remuneration
 * @property int|null $commission_ugc
 * @property \Carbon\CarbonInterface|null $commission_paid_at
 * @property \Carbon\CarbonInterface|null $commission_refund_requested_at
 * @property \Carbon\CarbonInterface|null $commission_refunded_at
 * @property \App\Enums\UgcRefundReason|null $commission_refund_reason
 * @property string|null $lieu
 * @property string|null $message
 * @property int $tarif_base
 * @property int $montant_total_producteur
 * @property int $montant_face_recoit
 * @property string|null $cancellation_reason
 * @property string|null $custom_cancellation_reason
 * @property int|null $fedapay_transaction_id
 * @property string|null $payment_mode
 * @property string|null $payment_initiation_key
 * @property \Carbon\CarbonInterface|null $settlement_due_at
 * @property \Carbon\CarbonInterface|null $disputed_at
 * @property string|null $dispute_message
 * @property \Carbon\CarbonInterface|null $dispute_resolved_at
 * @property string|null $dispute_outcome
 * @property int|null $dispute_resolved_by
 * @property string|null $dispute_admin_notes
 * @property \Carbon\CarbonInterface|null $completion_reminder_sent_at
 * @property \Carbon\CarbonInterface|null $face_confirmed_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\User|null $face
 * @property-read \App\Models\User|null $producer
 * @property-read \App\Models\BookingMessage|null $latestMessage
 * @property-read \App\Models\BookingRating|null $raterBookingRating
 * @property-read \App\Models\Shipment|null $shipment
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Deliverable> $deliverables
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\UgcDispute> $ugcDisputes
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\ProductPhoto> $productPhotos
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\PriceProof> $priceProofs
 * @property bool $price_proof_required
 * @property \App\Enums\UgcNature $ugc_nature
 * @property string|null $prestation_description
 * @property \App\Enums\PrestationLocation|null $prestation_location
 * @property string|null $prestation_address
 * @property \Illuminate\Support\Carbon|null $validity_starts_on
 * @property \Illuminate\Support\Carbon|null $validity_ends_on
 * @property \App\Enums\PriceReviewStatus|null $price_review_status
 * @property \Illuminate\Support\Carbon|null $price_reviewed_at
 * @property int|null $price_reviewed_by
 * @property string|null $price_review_note
 */
class Booking extends Model
{
    use HasFactory;
    use HasRouteUuid;
    use ScopesBookingsToProcess;

    /** Délai de réponse de la Face à une demande cash, compté depuis sa création (lot B10). */
    public const FACE_RESPONSE_WINDOW_HOURS = 72;

    /** Heure (fuseau métier) du jour de tournage à laquelle la Face ne peut plus répondre (PO 19/10). */
    public const FACE_RESPONSE_SHOOTING_DAY_HOUR = 8;

    /** La Face est relancée une fois quand il reste au plus ce délai pour répondre. */
    public const FACE_RESPONSE_REMINDER_BEFORE_HOURS = 24;

    /** Délai de paiement d'un booking cash accepté, compté depuis l'acceptation (lot B11). */
    public const PAYMENT_WINDOW_HOURS = 24;

    /** Plancher des échéances cash (réponse Face, paiement) : une demande de dernière minute laisse toujours au moins ce délai. */
    public const SHORT_NOTICE_MIN_HOURS = 2;

    /** Délai de règlement de la commission d'une demande UGC, compté depuis sa création (lot B10). */
    public const UGC_COMMISSION_PAYMENT_WINDOW_HOURS = 48;

    /** Motif (`cancellation_reason`) d'un booking annulé par la suppression du compte d'une partie. */
    public const ACCOUNT_DELETED_REASON = 'Compte supprimé';

    /**
     * Motif (`cancellation_reason`) d'un booking UGC clos parce que la Face est partie sans livrer ses
     * vidéos (UgcRefundService::closeBookingOfGoneFace). Lu par les deux parties : jamais la cause.
     */
    public const FACE_GONE_CLOSURE_REASON = 'Vidéos non livrées';

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
        'ugc_nature' => 'product',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'face_id',
        'producer_id',
        'status',
        'accepted_at',
        'payment_reminder_sent_at',
        'response_reminder_sent_at',
        'shooting_reminder_sent_at',
        'date_debut',
        'date_fin',
        'duree_heures',
        'type_contenu',
        'type_compensation',
        'nom_produit',
        'valeur_produit',
        'nombre_videos',
        'montant_remuneration',
        'commission_ugc',
        'commission_paid_at',
        'commission_refund_requested_at',
        'commission_refunded_at',
        'commission_refund_reason',
        'lieu',
        'message',
        'tarif_base',
        'montant_total_producteur',
        'montant_face_recoit',
        'cancellation_reason',
        'custom_cancellation_reason',
        'fedapay_transaction_id',
        'payment_mode',
        'payment_initiation_key',
        'settlement_due_at',
        'disputed_at',
        'dispute_message',
        'dispute_resolved_at',
        'dispute_outcome',
        'dispute_resolved_by',
        'dispute_admin_notes',
        'completion_reminder_sent_at',
        'face_confirmed_at',
        'price_proof_required',
        'ugc_nature',
        'prestation_description',
        'prestation_location',
        'prestation_address',
        'validity_starts_on',
        'validity_ends_on',
        'price_review_status',
        'price_reviewed_at',
        'price_reviewed_by',
        'price_review_note',
    ];

    /**
     * Colonnes de montant immuables après création (durcissement ugc-3-5).
     *
     * @var list<string>
     */
    private const IMMUTABLE_MONEY_COLUMNS = [
        'tarif_base',
        'montant_total_producteur',
        'montant_face_recoit',
        'commission_ugc',
        'valeur_produit',
        'montant_remuneration',
    ];

    /**
     * Seules colonnes de montant que le renvoi d'une demande retenue peut changer (#316) : la valeur
     * déclarée et la commission qui en découle. Ce que reçoit la Face ne bouge jamais.
     *
     * @var list<string>
     */
    private const PRICE_CORRECTION_COLUMNS = [
        'valeur_produit',
        'commission_ugc',
        'montant_total_producteur',
    ];

    /** Posé seulement pendant correctDeclaredValueBeforeReview(), jamais lu ailleurs. */
    private bool $priceCorrectionAllowed = false;

    /**
     * Empêche toute mutation d'une colonne de montant après création.
     */
    protected static function booted(): void
    {
        static::updating(function (Booking $model): void {
            $dirty = array_keys(array_intersect_key($model->getDirty(), array_flip(self::IMMUTABLE_MONEY_COLUMNS)));
            $allowed = $model->priceCorrectionAllowed && $model->moneyCorrectableBeforeReview()
                ? self::PRICE_CORRECTION_COLUMNS
                : [];
            $refused = array_values(array_diff($dirty, $allowed));

            if ($refused !== []) {
                throw new MoneyColumnImmutableException(
                    $model::class.' : colonnes de montant immuables après création ('.implode(', ', $refused).')'
                );
            }
        });
    }

    /**
     * Renvoi d'une demande retenue par la vérification de prix (#316), appelé par PriceReviewService
     * seulement : la nouvelle valeur déclarée recalcule la commission tant que rien n'est payé. Toute
     * autre colonne de montant reste refusée.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function correctDeclaredValueBeforeReview(array $attributes): void
    {
        $this->priceCorrectionAllowed = true;

        try {
            $this->update($attributes);
        } finally {
            $this->priceCorrectionAllowed = false;
        }
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => BookingStatus::class,
            'accepted_at' => 'datetime',
            'payment_reminder_sent_at' => 'datetime',
            'response_reminder_sent_at' => 'datetime',
            'shooting_reminder_sent_at' => 'datetime',
            'date_debut' => 'datetime',
            'date_fin' => 'datetime',
            'duree_heures' => 'integer',
            'type_compensation' => CompensationType::class,
            'valeur_produit' => 'integer',
            'nombre_videos' => 'integer',
            'montant_remuneration' => 'integer',
            'commission_ugc' => 'integer',
            'commission_paid_at' => 'datetime',
            'commission_refund_requested_at' => 'datetime',
            'commission_refunded_at' => 'datetime',
            'commission_refund_reason' => UgcRefundReason::class,
            'tarif_base' => 'integer',
            'montant_total_producteur' => 'integer',
            'montant_face_recoit' => 'integer',
            'settlement_due_at' => 'datetime',
            'disputed_at' => 'datetime',
            'dispute_resolved_at' => 'datetime',
            'completion_reminder_sent_at' => 'datetime',
            'face_confirmed_at' => 'datetime',
            'price_proof_required' => 'boolean',
            'ugc_nature' => UgcNature::class,
            'prestation_location' => PrestationLocation::class,
            'validity_starts_on' => 'date',
            'validity_ends_on' => 'date',
            'price_review_status' => PriceReviewStatus::class,
            'price_reviewed_at' => 'datetime',
        ];
    }

    /**
     * Début du jour de tournage en fuseau métier (exprimé en UTC), null sans date de début.
     * Calqué sur Mission::shootingDayStartsAt().
     */
    public function shootingDayStartsAt(): ?CarbonInterface
    {
        if ($this->date_debut === null) {
            return null;
        }

        return Carbon::parse($this->date_debut->toDateString(), (string) config('app.business_timezone'))
            ->startOfDay()
            ->utc();
    }

    /**
     * Échéance du paiement automatique d'un booking payé sans suite : le plus tardif de
     * « fin du jour de tournage + 8 jours » et « relance + 6 jours » (la Face n'est jamais
     * payée moins de 6 jours après que le Producteur a été prévenu). Null tant que
     * la relance n'est pas partie.
     */
    public function silentAutoCompleteDueAt(): ?CarbonInterface
    {
        if ($this->completion_reminder_sent_at === null || $this->date_fin === null) {
            return null;
        }

        $byShootDay = $this->date_fin->copy()->startOfDay()->addDays(8);
        $byReminder = $this->completion_reminder_sent_at->copy()->addDays(6);

        return $byShootDay->greaterThan($byReminder) ? $byShootDay : $byReminder;
    }

    /**
     * Échéance du paiement automatique d'un booking confirmé par la Face seule : le plus
     * tardif de date_fin + 72 h, confirmation Face + 72 h et, si une relance est partie,
     * l'échéance silencieuse — le Producteur garde toujours son délai pour signaler une absence.
     */
    public function faceConfirmedAutoCompleteDueAt(): ?CarbonInterface
    {
        if ($this->date_fin === null) {
            return null;
        }

        // Legacy à la confirmation de la Face : aucun paiement automatique, donc aucune échéance à annoncer.
        if ($this->face_confirmed_at !== null && $this->isLegacyForAutoPayment($this->face_confirmed_at)) {
            return null;
        }

        $due = $this->date_fin->copy()->addHours(72);

        $candidates = [
            $this->face_confirmed_at?->copy()->addHours(72),
            $this->silentAutoCompleteDueAt(),
        ];

        foreach ($candidates as $candidate) {
            if ($candidate !== null && $candidate->greaterThan($due)) {
                $due = $candidate;
            }
        }

        return $due;
    }

    /**
     * « Legacy » : booking dont personne n'a été relancé et dont la fin remonte à plus de 30 jours
     * (relativement à $at, par défaut maintenant). Jamais payé automatiquement — seule une
     * confirmation explicite du Producteur (ou un admin) le règle. Une fois la relance envoyée,
     * celle-ci tient lieu d'avertissement et l'âge ne compte plus.
     */
    public function isLegacyForAutoPayment(?CarbonInterface $at = null): bool
    {
        return $this->completion_reminder_sent_at === null
            && $this->date_fin !== null
            && $this->date_fin->lt(($at ?? now())->copy()->subDays(30));
    }

    /**
     * Absence / annulation tardive en cours de règlement (fenêtre de 72 h non tranchée).
     */
    public function isPendingSettlement(): bool
    {
        return in_array($this->status, [BookingStatus::NoShow, BookingStatus::CancelledByProducer], true)
            && $this->settlement_due_at !== null
            && $this->dispute_resolved_at === null;
    }

    /**
     * Bookings actifs d'une Face dont la plage chevauche [$start, $end] (bornes incluses).
     * Source unique de la règle de non-chevauchement (création ET acceptation).
     * `$faceUserId` = users.id de la Face (bookings.face_id), pas faces.id.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Booking>  $query
     */
    public function scopeOverlappingActiveForFace($query, int $faceUserId, CarbonInterface $start, CarbonInterface $end, ?int $exceptBookingId = null): void
    {
        $query->whereIn('status', [
            BookingStatus::Accepted->value,
            BookingStatus::Paid->value,
            BookingStatus::ConfirmedByFace->value,
            BookingStatus::ConfirmedByProducer->value,
        ])
            ->overlappingRangeForFace($faceUserId, $start, $end, $exceptBookingId);
    }

    /**
     * Demandes en attente (Pending) d'une Face dont la plage chevauche [$start, $end] :
     * celles qu'on refuse automatiquement quand la Face accepte une demande sur ces dates.
     * Même règle de chevauchement que scopeOverlappingActiveForFace.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Booking>  $query
     */
    public function scopePendingOverlappingForFace($query, int $faceUserId, CarbonInterface $start, CarbonInterface $end, ?int $exceptBookingId = null): void
    {
        $query->where('status', BookingStatus::Pending->value)
            ->overlappingRangeForFace($faceUserId, $start, $end, $exceptBookingId);
    }

    /**
     * Plage [date_debut, date_fin] d'une Face qui chevauche [$start, $end] (bornes incluses).
     * Les bookings sans dates (dotations UGC) ne chevauchent jamais rien.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Booking>  $query
     */
    public function scopeOverlappingRangeForFace($query, int $faceUserId, CarbonInterface $start, CarbonInterface $end, ?int $exceptBookingId = null): void
    {
        $query->where('face_id', $faceUserId)
            ->where('date_debut', '<=', $end)
            ->where('date_fin', '>=', $start)
            ->when($exceptBookingId !== null, fn ($q) => $q->where('id', '!=', $exceptBookingId));
    }

    /**
     * Même règle que isPendingSettlement(), côté requête.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Booking>  $query
     */
    public function scopePendingSettlement($query): void
    {
        $query->whereIn('status', [BookingStatus::NoShow->value, BookingStatus::CancelledByProducer->value])
            ->whereNotNull('settlement_due_at')
            ->whereNull('dispute_resolved_at')
            // Condition de la spec : le règlement automatique n'agit que sur un escrow encore bloqué.
            ->whereHas('escrowTransaction', fn ($escrow) => $escrow->where('status', 'locked'));
    }

    /**
     * Date affichée aux utilisateurs : fuseau métier (la base stocke en UTC).
     */
    public static function formatForBusiness(CarbonInterface $date, string $format = 'd/m/Y H:i'): string
    {
        return $date->copy()->setTimezone((string) config('app.business_timezone'))->format($format);
    }

    /**
     * Eager-load map for the two parties rendered by BookingResource (UserResource
     * -> FaceResource / ProducerResource): everything those resources read
     * (subscription tier, UGC suspension, rating aggregates, acting-video flag) comes in bulk,
     * so rendering a booking costs no per-row query.
     *
     * @return array<string, \Closure(MorphTo<\Illuminate\Database\Eloquent\Model, User>): mixed>
     */
    public static function partiesEagerLoad(): array
    {
        $constrain = fn (MorphTo $morph) => $morph->constrain([
            Face::class => fn ($q) => $q->with(['activeSubscription', 'activeUgcSuspension'])->withRatingAggregates()->withActingVideoFlag(),
            Producer::class => fn ($q) => $q->withRatingAggregates(),
        ]);

        return ['face.userable' => $constrain, 'producer.userable' => $constrain];
    }

    /**
     * Get the Face (user) for this booking.
     */
    public function face(): BelongsTo
    {
        return $this->belongsTo(User::class, 'face_id');
    }

    /**
     * Get the Producer (user) for this booking.
     */
    public function producer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'producer_id');
    }

    /**
     * Demandes de changement de date du booking (toutes, quel que soit leur statut).
     *
     * @return HasMany<DateChangeRequest, $this>
     */
    public function dateChangeRequests(): HasMany
    {
        return $this->hasMany(DateChangeRequest::class);
    }

    /** Une des deux parties a supprimé son compte : le booking ne peut plus être accepté ni payé. */
    public function hasDeletedParty(): bool
    {
        return User::isDeletedAccount($this->face_id) || User::isDeletedAccount($this->producer_id);
    }

    /**
     * Get the escrow transaction for this booking.
     *
     * @return HasOne<EscrowTransaction, $this>
     */
    public function escrowTransaction(): HasOne
    {
        return $this->hasOne(EscrowTransaction::class);
    }

    /**
     * Autorisation d'utilisation de l'image rattachée à ce booking (absente tant que le
     * drapeau image_contracts est désactivé ou pour un booking créé avant son activation).
     *
     * @return HasOne<ImageContract, $this>
     */
    public function imageContract(): HasOne
    {
        return $this->hasOne(ImageContract::class);
    }

    /**
     * 08 h le jour du tournage (fuseau métier, en UTC), null sans date de début.
     */
    private function shootingDayMorning(): ?CarbonInterface
    {
        if ($this->date_debut === null) {
            return null;
        }

        return Carbon::parse(
            $this->date_debut->toDateString(),
            (string) config('app.business_timezone'),
        )->setTime(self::FACE_RESPONSE_SHOOTING_DAY_HOUR, 0)->utc();
    }

    /**
     * Échéance de réponse de la Face à une demande cash (lot B10) : création + 72 h, ou 08 h
     * le jour du tournage (fuseau métier) si cette heure arrive plus tôt, mais jamais moins de
     * SHORT_NOTICE_MIN_HOURS après la création (demande de dernière minute). Null pour une dotation UGC
     * (la Face ne peut répondre qu'après le règlement de la commission, fenêtre UGC dédiée).
     */
    public function faceResponseDeadline(): ?CarbonInterface
    {
        if ($this->type_contenu === 'UGC' || $this->created_at === null) {
            return null;
        }

        $deadline = $this->created_at->copy()->utc()->addHours(self::FACE_RESPONSE_WINDOW_HOURS);

        $shootingStart = $this->shootingDayMorning();
        if ($shootingStart !== null && $shootingStart->lessThan($deadline)) {
            $deadline = $shootingStart;
        }

        $floor = $this->created_at->copy()->utc()->addHours(self::SHORT_NOTICE_MIN_HOURS);
        if ($deadline->lessThan($floor)) {
            $deadline = $floor;
        }

        return $deadline;
    }

    /**
     * Le délai de réponse de la Face est-il écoulé (now >= échéance) ? Faux sans échéance (UGC).
     * Source unique de la garde d'acceptation (policy + service), avant même le passage du cron.
     */
    public function faceResponseWindowElapsed(): bool
    {
        $deadline = $this->faceResponseDeadline();

        return $deadline !== null && now()->greaterThanOrEqualTo($deadline);
    }

    /**
     * Échéance de réponse au format affiché (« 23/10 à 13:00 », fuseau métier), null sans échéance.
     */
    public function faceResponseDeadlineLabel(): ?string
    {
        $deadline = $this->faceResponseDeadline();

        if ($deadline === null) {
            return null;
        }

        return self::formatForBusiness($deadline, 'd/m').' à '.self::formatForBusiness($deadline, 'H:i');
    }

    /**
     * Échéance de paiement d'un booking cash accepté (lot B11) : accepted_at + 24 h, mais au plus
     * tard 08 h le jour du tournage (fuseau métier), et jamais moins de SHORT_NOTICE_MIN_HOURS après
     * l'acceptation. Source unique (policy, initiation du paiement, cron d'expiration, API). Null pour
     * l'UGC (pas de paiement cash après acceptation) ou sans accepted_at.
     */
    public function paymentDeadline(): ?CarbonInterface
    {
        if ($this->type_contenu === 'UGC' || $this->accepted_at === null) {
            return null;
        }

        $deadline = $this->accepted_at->copy()->utc()->addHours(self::PAYMENT_WINDOW_HOURS);

        $shootingStart = $this->shootingDayMorning();
        if ($shootingStart !== null && $shootingStart->lessThan($deadline)) {
            $deadline = $shootingStart;
        }

        $floor = $this->accepted_at->copy()->utc()->addHours(self::SHORT_NOTICE_MIN_HOURS);
        if ($deadline->lessThan($floor)) {
            $deadline = $floor;
        }

        return $deadline;
    }

    /**
     * Fenêtre de paiement encore ouverte : maintenant strictement avant l'échéance.
     */
    public function isPaymentWindowOpen(): bool
    {
        $deadline = $this->paymentDeadline();

        return $deadline !== null && now()->lt($deadline);
    }

    /**
     * Échéance de paiement au format affiché (« 21/10 à 13:00 », fuseau métier).
     */
    public function paymentDeadlineLabel(): ?string
    {
        $deadline = $this->paymentDeadline();

        if ($deadline === null) {
            return null;
        }

        return self::formatForBusiness($deadline, 'd/m').' à '.self::formatForBusiness($deadline, 'H:i');
    }

    /**
     * Échéance de règlement de la commission d'une demande UGC (lot B10) : création + 48 h, ou fin de
     * la vérification de prix + 48 h quand la demande a été vérifiée (#316). Null hors UGC, et tant que
     * la demande attend l'admin ou a été refusée : la commission ne s'attend pas pendant la vérification
     * (son expiration propre : PriceReviewService::expiry).
     * Même règle en SQL : ExpireUnpaidUgcBookingsCommand.
     */
    public function ugcCommissionPaymentDeadline(): ?CarbonInterface
    {
        if ($this->type_contenu !== 'UGC' || $this->created_at === null || $this->isHeldForPriceReview()) {
            return null;
        }

        $anchor = $this->price_reviewed_at ?? $this->created_at;

        return $anchor->copy()->utc()->addHours(self::UGC_COMMISSION_PAYMENT_WINDOW_HOURS);
    }

    /**
     * Demande UGC sans preuve de prix, en attente de l'admin ou refusée (#316) : la Face ne la voit
     * pas, la commission ne se paie pas.
     */
    public function isHeldForPriceReview(): bool
    {
        return $this->price_review_status?->holdsRequest() ?? false;
    }

    /**
     * Bookings qu'une Face peut voir : tous, sauf une demande retenue par la vérification de prix (#316).
     *
     * @param  Builder<static>  $query
     */
    public function scopeNotHeldForPriceReview(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q
            ->whereNull('bookings.price_review_status')
            ->orWhere('bookings.price_review_status', PriceReviewStatus::Approved->value));
    }

    /**
     * Demande retenue par la vérification de prix (#316) et encore impayée : le renvoi peut en corriger la
     * valeur déclarée. Lu sur l'état d'avant la modification.
     */
    private function moneyCorrectableBeforeReview(): bool
    {
        $review = PriceReviewStatus::tryFrom((string) $this->getRawOriginal('price_review_status'));

        return $review !== null
            && $review->holdsRequest()
            && $this->getRawOriginal('commission_paid_at') === null
            && $this->getRawOriginal('fedapay_transaction_id') === null;
    }

    /**
     * Last instant at which the Face may still cancel: 24 h before the shoot day
     * (bookings carry no shoot time — date_debut is a date at 00:00 UTC).
     */
    public function faceCancellationDeadline(): ?CarbonInterface
    {
        return $this->date_debut?->copy()->startOfDay()->subDay();
    }

    /**
     * Whether the Face is still within the cancellation window (now < deadline).
     */
    public function faceCancellationWindowOpen(): bool
    {
        $deadline = $this->faceCancellationDeadline();

        return $deadline !== null && now()->lt($deadline);
    }

    /**
     * Get the chat messages for this booking.
     */
    public function messages(): HasMany
    {
        return $this->hasMany(BookingMessage::class)->orderBy('created_at');
    }

    /**
     * Dernier message du chat (aperçu dans la liste « Messages »).
     */
    public function latestMessage(): HasOne
    {
        return $this->hasOne(BookingMessage::class)->latestOfMany();
    }

    /**
     * Pre-load `unread_count` (messages de l'autre partie non lus) pour un utilisateur.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWithUnreadCountFor(Builder $query, User $user): void
    {
        $query->withCount([
            'messages as unread_count' => fn ($q) => $q->whereNull('read_at')->where('sender_id', '!=', $user->id),
        ]);
    }

    /**
     * Bookings dont $user est partie ET dont le chat est lisible selon BookingPolicy::viewMessages
     * (statuts via BookingPolicy::chatReadableStatuses : une seule source de vérité).
     *
     * @param  Builder<static>  $query
     */
    public function scopeChatReadableBy(Builder $query, User $user): void
    {
        $query->where(fn ($q) => $q->where('bookings.face_id', $user->id)->orWhere('bookings.producer_id', $user->id))
            ->where(function ($q): void {
                // BINARY : comparaison sensible à la casse, identique au `=== 'UGC'` strict de BookingPolicy
                // (la collation _ci de la colonne confondrait « ugc » et « UGC »).
                $q->where(fn ($ugc) => $ugc->whereRaw("BINARY bookings.type_contenu = 'UGC'")
                    ->whereIn('bookings.status', BookingPolicy::chatReadableStatuses(true)))
                    ->orWhere(fn ($cash) => $cash->whereRaw("NOT (BINARY bookings.type_contenu <=> 'UGC')")
                        ->whereIn('bookings.status', BookingPolicy::chatReadableStatuses(false)));
            });
    }

    /**
     * Get all ratings for this booking.
     */
    public function bookingRatings(): HasMany
    {
        return $this->hasMany(BookingRating::class);
    }

    /**
     * Get the UGC shipment attached to this booking (tunnel étape 3).
     *
     * @return MorphOne<Shipment, $this>
     */
    public function shipment(): MorphOne
    {
        return $this->morphOne(Shipment::class, 'owner');
    }

    /** Booking UGC dont la contrepartie est une prestation (#319) : rien n'est jamais expédié. */
    public function isPrestation(): bool
    {
        return $this->type_contenu === 'UGC' && $this->ugc_nature === UgcNature::Prestation;
    }

    /** Booking UGC avec rémunération : le Producteur règle le total, pas la seule commission. */
    public function hasUgcPay(): bool
    {
        return $this->type_contenu === 'UGC'
            && $this->type_compensation === CompensationType::Hybrid
            && (int) $this->montant_remuneration > 0;
    }

    /** Ce que le Producteur règle pour lancer une demande UGC, tel que les textes le nomment. */
    public function ugcDueLabel(): string
    {
        return $this->hasUgcPay() ? 'le paiement' : 'la commission';
    }

    /** Heures laissées à la Face après la période de validité pour signaler une prestation non assurée (#322). */
    public const PRESTATION_NO_SHOW_GRACE_HOURS = 48;

    /**
     * Fin de la période de validité d'une prestation : minuit au Bénin, au soir de son dernier jour.
     * Null sans période.
     */
    public function validityEndsAt(): ?CarbonInterface
    {
        if ($this->validity_ends_on === null) {
            return null;
        }

        return Carbon::createFromFormat('!Y-m-d', $this->validity_ends_on->toDateString(), (string) config('app.business_timezone'))
            ?->addDay()
            ->utc();
    }

    /**
     * Période de validité d'une prestation finie : le jour métier du Bénin est après son dernier jour.
     * Plus d'acceptation, de paiement de la commission, de validation ni de renvoi de la demande.
     */
    public function prestationPeriodIsOver(): bool
    {
        return $this->isPrestation()
            && $this->validity_ends_on !== null
            && Mission::businessToday() > $this->validity_ends_on->toDateString();
    }

    /**
     * Refus d'une action sur une prestation dont la période est finie, avec la suite de la phrase.
     *
     * @throws CodedValidationException
     */
    public function assertPrestationPeriodNotOver(string $consequence): void
    {
        if ($this->prestationPeriodIsOver()) {
            throw CodedValidationException::withCode(ErrorCodes::PrestationPeriodOver, [
                'status' => ["La période de validité de cette prestation est terminée\u{00A0}: {$consequence}"],
            ]);
        }
    }

    /** Instant où une prestation sans passage confirmé est close, Face suspendue (#322). Null sans période. */
    public function noShowClosesAt(): ?CarbonInterface
    {
        return $this->validityEndsAt()?->copy()->addHours(self::PRESTATION_NO_SHOW_GRACE_HOURS);
    }

    /**
     * Clôture automatique à venir d'une prestation acceptée dont le passage n'est pas confirmé ; null sinon.
     * Lit l'envoi déjà chargé seulement : une liste ne coûte aucune requête par ligne.
     */
    public function noShowClosesAtWhileAwaited(): ?CarbonInterface
    {
        $awaited = $this->isPrestation()
            && $this->status === BookingStatus::Accepted
            && $this->relationLoaded('shipment')
            && $this->shipment?->tunnel_status === UgcTunnelStatus::AwaitingVisit;

        return $awaited ? $this->noShowClosesAt() : null;
    }

    /**
     * Le deal d'un envoi ou d'un livrable est-il une prestation (#320) ? Une place de mission ne
     * l'est jamais (aucune lecture) ; un booking est lu une fois puis gardé dans la relation `owner`.
     */
    public static function ownsPrestation(Shipment|Deliverable $carrier): bool
    {
        if ($carrier->owner_type !== (new self)->getMorphClass()) {
            return false;
        }

        $owner = $carrier->owner;

        return $owner instanceof self && $owner->isPrestation();
    }

    /**
     * Get the UGC video deliverables uploaded for this booking (tunnel étape 5).
     * Ordonné par chrono_started_at (ordre stable par kind, AC8 4.1 / defer 4.3) :
     * l'Unboxing (chrono = recu_le) précède toujours l'Avis (chrono =
     * unboxing.validated_at, postérieur). N'ajoute aucune requête (ORDER BY).
     *
     * @return MorphMany<Deliverable, $this>
     */
    public function deliverables(): MorphMany
    {
        return $this->morphMany(Deliverable::class, 'owner')->orderBy('chrono_started_at');
    }

    /**
     * Litiges UGC du deal, du plus récent au plus ancien (au plus un par type).
     *
     * @return MorphMany<UgcDispute, $this>
     */
    public function ugcDisputes(): MorphMany
    {
        return $this->morphMany(UgcDispute::class, 'owner')->latest('opened_at')->latest('id');
    }

    /**
     * Photos produit de la dotation UGC (0-2, uploadées à la création — spec
     * photos produit). Rows sur disque PRIVÉ (colonne `disk`) : URLs signées
     * réservées aux deux parties, minées par ProductPhotoResource.
     *
     * @return MorphMany<ProductPhoto, $this>
     */
    public function productPhotos(): MorphMany
    {
        return $this->morphMany(ProductPhoto::class, 'owner')->orderBy('position');
    }

    /**
     * Preuves de prix jointes à la création (#315) : fichiers sur le disque UGC privé, servis
     * par URL signée (PriceProofResource), ou liens publics.
     *
     * @return MorphMany<PriceProof, $this>
     */
    public function priceProofs(): MorphMany
    {
        return $this->morphMany(PriceProof::class, 'owner')->orderBy('id');
    }

    /**
     * Get one rating for this booking constrained to the authenticated rater.
     *
     * IMPORTANT: This relation has no built-in WHERE clause. It MUST be loaded
     * via an eager-load closure that constrains by rater_id, e.g.:
     *   ->load(['raterBookingRating' => fn($q) => $q->where('rater_id', auth()->id())])
     * Accessing it without that closure returns the first BookingRating found,
     * regardless of who the rater is.
     */
    public function raterBookingRating(): HasOne
    {
        $relation = $this->hasOne(BookingRating::class);
        $userId = Auth::id();

        if ($userId === null) {
            return $relation->whereRaw('1 = 0');
        }

        return $relation->where('rater_id', $userId);
    }
}
