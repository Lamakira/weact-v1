<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasPrestationTerms;
use App\Concerns\HasRouteUuid;
use App\Enums\AttendanceStatus;
use App\Enums\CandidatureStatus;
use App\Enums\CompensationType;
use App\Enums\DeliverableValidationStatus;
use App\Enums\ErrorCodes;
use App\Enums\EscrowStatus;
use App\Enums\MissionDisplayStatus;
use App\Enums\MissionGender;
use App\Enums\MissionPaymentStatus;
use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Enums\PrestationLocation;
use App\Enums\PriceReviewStatus;
use App\Enums\UgcNature;
use App\Enums\UgcRefundReason;
use App\Enums\UgcTunnelStatus;
use App\Exceptions\CodedValidationException;
use App\Services\MissionPaymentService;
use App\Support\BusinessTimeSql;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property string $uuid
 * @property string $slug
 * @property string $titre
 * @property string $description
 * @property \Carbon\CarbonInterface|null $date_tournage
 * @property \Carbon\CarbonInterface|null $shooting_reminder_sent_at
 * @property \Carbon\CarbonInterface|null $date_limite_candidature
 * @property \Carbon\CarbonInterface|null $candidature_response_reminder_sent_at
 * @property \Carbon\CarbonInterface|null $candidature_digest_sent_at
 * @property string|null $profil_recherche
 * @property int $budget
 * @property int $nombre_faces_voulu
 * @property string|null $type_mission_autre
 * @property string|null $lieu
 * @property string|null $duree
 * @property \App\Enums\MissionStatus $status
 * @property \App\Enums\MissionType|null $type_mission
 * @property \App\Enums\MissionGender|null $genre_voulu
 * @property \App\Enums\CompensationType|null $type_compensation
 * @property string|null $nom_produit
 * @property int|null $valeur_produit
 * @property int|null $nombre_videos
 * @property int|null $montant_remuneration
 * @property int|null $commission_ugc
 * @property int|null $fedapay_transaction_id
 * @property string|null $payment_initiation_key
 * @property \Carbon\CarbonInterface|null $published_at First publication (set once by MissionObserver; drives new-mission notifications)
 * @property \Carbon\CarbonInterface|null $commission_paid_at
 * @property \Carbon\CarbonInterface|null $commission_refund_requested_at
 * @property \Carbon\CarbonInterface|null $commission_refunded_at
 * @property \Carbon\CarbonInterface|null $closed_by_producer_at Clôturée par le Producteur lui-même (effacé par MissionObserver à la remise en ligne)
 * @property \App\Enums\UgcRefundReason|null $commission_refund_reason
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property int|null $candidatures_count
 * @property int|null $new_candidatures_count Candidatures created in the last 24 h (ProducerDashboardService::activeMissions)
 * @property int|null $confirmed_count Confirmed / in-progress / completed candidatures (ProducerDashboardService::activeMissions)
 * @property bool|null $has_engaged_candidature Pre-loaded by scopeWithPaidPaymentFlag (displayStatus)
 * @property bool|null $has_paid_payment Pre-loaded by scopeWithPaidPaymentFlag (MissionResource, ProducerDashboardService::activeMissions)
 * @property-read \App\Models\Producer|null $producer
 * @property-read \App\Models\MissionPayment|null $payment
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Candidature> $candidatures
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\ProductPhoto> $productPhotos
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\PriceProof> $priceProofs
 * @property bool $price_proof_required
 * @property \App\Enums\PriceReviewStatus|null $price_review_status
 * @property \Illuminate\Support\Carbon|null $price_reviewed_at
 * @property int|null $price_reviewed_by
 * @property string|null $price_review_note
 * @property \App\Enums\UgcNature $ugc_nature Produit par défaut ; seule une mission UGC peut être une prestation
 * @property string|null $prestation_description
 * @property \App\Enums\PrestationLocation|null $prestation_location
 * @property string|null $prestation_address Adresse exacte, cachée : `lieu` porte la ville et le quartier
 * @property \Carbon\CarbonInterface|null $validity_starts_on Premier jour de la période de validité
 * @property \Carbon\CarbonInterface|null $validity_ends_on Dernier jour de la période de validité, inclus
 */
class Mission extends Model
{
    use HasFactory;
    use HasPrestationTerms;
    use HasRouteUuid;

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Mission $mission): void {
            if (empty($mission->slug)) {
                $mission->slug = self::generateUniqueSlug($mission->titre);
            }
        });

        static::updating(function (Mission $mission): void {
            if (
                $mission->isDirty('titre')
                && (
                    $mission->status === MissionStatus::Draft
                    || $mission->getOriginal('status') === MissionStatus::Draft->value
                )
            ) {
                $mission->slug = self::generateUniqueSlug($mission->titre, $mission->id);
            }
        });
    }

    /**
     * Generate a unique slug from the given title.
     */
    public static function generateUniqueSlug(string $title, ?int $excludeId = null): string
    {
        $slug = Str::slug($title);

        if ($slug === '') {
            $slug = 'mission';
        }

        $original = $slug;
        $counter = 2;

        while (static::query()
            ->where('slug', $slug)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->exists()
        ) {
            $slug = "{$original}-{$counter}";
            $counter++;
        }

        return $slug;
    }

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'draft',
        'ugc_nature' => 'product',
    ];

    /**
     * L'adresse exacte d'une prestation ne sort que par une ressource qui la donne exprès (#332) :
     * Producteur, admin, Face dont la place est confirmée.
     *
     * @var list<string>
     */
    protected $hidden = [
        'prestation_address',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'candidature_response_reminder_sent_at',
        'candidature_digest_sent_at',
        'producer_id',
        'titre',
        'description',
        'date_tournage',
        'shooting_reminder_sent_at',
        'profil_recherche',
        'budget',
        'date_limite_candidature',
        'nombre_faces_voulu',
        'type_mission',
        'type_mission_autre',
        'genre_voulu',
        'lieu',
        'duree',
        'status',
        'type_compensation',
        'nom_produit',
        'valeur_produit',
        'nombre_videos',
        'montant_remuneration',
        'commission_ugc',
        'fedapay_transaction_id',
        'payment_initiation_key',
        'commission_paid_at',
        'commission_refund_requested_at',
        'commission_refunded_at',
        'closed_by_producer_at',
        'commission_refund_reason',
        'price_proof_required',
        'price_review_status',
        'price_reviewed_at',
        'price_reviewed_by',
        'price_review_note',
        'ugc_nature',
        'prestation_description',
        'prestation_location',
        'prestation_address',
        'validity_starts_on',
        'validity_ends_on',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date_tournage' => 'date',
            'shooting_reminder_sent_at' => 'datetime',
            'date_limite_candidature' => 'date',
            'candidature_response_reminder_sent_at' => 'datetime',
            'candidature_digest_sent_at' => 'datetime',
            'budget' => 'integer',
            'nombre_faces_voulu' => 'integer',
            'status' => MissionStatus::class,
            'type_mission' => MissionType::class,
            'genre_voulu' => MissionGender::class,
            'type_compensation' => CompensationType::class,
            'valeur_produit' => 'integer',
            'nombre_videos' => 'integer',
            'montant_remuneration' => 'integer',
            'commission_ugc' => 'integer',
            'fedapay_transaction_id' => 'integer',
            'published_at' => 'datetime',
            'commission_paid_at' => 'datetime',
            'commission_refund_requested_at' => 'datetime',
            'commission_refunded_at' => 'datetime',
            'closed_by_producer_at' => 'datetime',
            'commission_refund_reason' => UgcRefundReason::class,
            'price_proof_required' => 'boolean',
            'price_review_status' => PriceReviewStatus::class,
            'price_reviewed_at' => 'datetime',
            'ugc_nature' => UgcNature::class,
            'prestation_location' => PrestationLocation::class,
            'validity_starts_on' => 'date',
            'validity_ends_on' => 'date',
        ];
    }

    /** Seule une mission UGC a une nature (HasPrestationTerms). */
    protected function isUgcDeal(): bool
    {
        return $this->type_mission === MissionType::Ugc;
    }

    /**
     * Get the producer that owns this mission.
     */
    public function producer(): BelongsTo
    {
        return $this->belongsTo(Producer::class);
    }

    /**
     * Get the candidatures for this mission.
     */
    public function candidatures(): HasMany
    {
        return $this->hasMany(Candidature::class);
    }

    /**
     * Demandes de changement de date de la mission (toutes, quel que soit leur statut).
     *
     * @return HasMany<DateChangeRequest, $this>
     */
    public function dateChangeRequests(): HasMany
    {
        return $this->hasMany(DateChangeRequest::class);
    }

    /**
     * Get the payment record for this mission.
     */
    public function payment(): HasOne
    {
        return $this->hasOne(MissionPayment::class);
    }

    /**
     * Conditions d'image signées par le Producteur à la publication (absentes avant l'activation).
     *
     * @return HasOne<MissionImageTerms, $this>
     */
    public function imageTerms(): HasOne
    {
        return $this->hasOne(MissionImageTerms::class);
    }

    /**
     * Photos produit de la dotation UGC (0-2, uploadées à la création — spec
     * photos produit). Rows sur disque `public` (colonne `disk`) : vitrine
     * visible des candidates, URLs asset directes.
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
     * Scope a query to only include missions with a specific status.
     */
    public function scopeStatus(Builder $query, MissionStatus $status): Builder
    {
        return $query->where('status', $status);
    }

    /**
     * Scope a query to only include draft missions.
     */
    public function scopeDraft(Builder $query): Builder
    {
        return $query->where('status', MissionStatus::Draft);
    }

    /**
     * Scope a query to only include published missions.
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', MissionStatus::Published);
    }

    /**
     * Pre-load the flags read by MissionResource and displayStatus (no per-row query).
     */
    public function scopeWithPaidPaymentFlag(Builder $query): Builder
    {
        return $query->withExists([
            'payment as has_paid_payment' => fn ($q) => $q->where('status', MissionPaymentStatus::Paid),
            'candidatures as has_engaged_candidature' => fn ($q) => $q->whereIn('status', CandidatureStatus::engaged()),
        ]);
    }

    /** Une Face au moins est engagée ou a terminé. Sans requête après scopeWithPaidPaymentFlag. */
    private function hasEngagedCandidature(): bool
    {
        return (bool) ($this->getAttributes()['has_engaged_candidature'] ?? $this->engagedCandidaturesCount() > 0);
    }

    /**
     * Scope a query to only include missions pending payment.
     */
    public function scopePendingPayment(Builder $query): Builder
    {
        return $query->where('status', MissionStatus::PendingPayment);
    }

    /**
     * Scope a query to only include closed missions.
     */
    public function scopeClosed(Builder $query): Builder
    {
        return $query->where('status', MissionStatus::Closed);
    }

    /**
     * Scope a query to exclude « obsolete » missions from browse listings: those
     * whose candidature deadline is passed OR whose shooting date is passed.
     *
     * The candidature-deadline part mirrors isAcceptingCandidatures() (>= today,
     * so a mission closing today is still listed ; « today » = date métier, fuseau
     * `app.business_timezone`, pas UTC) ; the shooting-date part hides
     * missions whose shoot has already happened. `date_tournage` is nullable
     * (UGC dotations have none) — a null shooting date never expires here.
     */
    public function scopeNotExpired(Builder $query): Builder
    {
        $today = self::businessToday();

        return $query
            ->whereDate('date_limite_candidature', '>=', $today)
            ->where(function (Builder $inner) use ($today) {
                $inner->whereNull('date_tournage')
                    ->orWhereDate('date_tournage', '>=', $today);
            });
    }

    /**
     * Scope a query to only include completed missions.
     */
    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', MissionStatus::Completed);
    }

    /**
     * Scope a query to only include missions accepting candidatures
     * (deadline inclusive, jour calculé dans le fuseau métier `app.business_timezone`).
     */
    public function scopeAcceptingCandidatures(Builder $query): Builder
    {
        return $query->where('status', MissionStatus::Published)
            ->where('date_limite_candidature', '>=', self::businessToday());
    }

    /**
     * Filtre « À traiter » de la liste des missions d'un Producteur (lot D7) : missions où il doit
     * agir maintenant. `$producerId` = producers.id (missions.producer_id). Cas :
     *  - candidatures en attente de réponse, échéance de réponse (producerResponseDeadline) non écoulée ;
     *  - sélection à payer (mission standard en attente de paiement, délai de 24 h non écoulé) ;
     *  - commission UGC à payer (mission UGC en attente de paiement) ;
     *  - présences à valider (mission standard payée, jour de tournage atteint, présence encore en attente) ;
     *  - livrables UGC à valider (au moins une vidéo en revue) ;
     *  - envoi de produit à confirmer sur une mission UGC (une Face confirmée sans colis, paiement réglé).
     *
     * @param  Builder<Mission>  $query
     */
    public function scopeToProcessForProducer(Builder $query, int $producerId): void
    {
        $now = now();
        $ugc = MissionType::Ugc->value;

        $query->where('producer_id', $producerId)->where(function (Builder $cases) use ($now, $ugc): void {
            $cases
                ->orWhere(fn (Builder $b) => $b
                    ->where('status', MissionStatus::Published->value)
                    ->whereHas('candidatures', fn (Builder $c) => $c->where('status', CandidatureStatus::Pending->value))
                    // Clôture des candidatures (fin du dernier jour, heure métier) + 72 h, ou début du tournage s'il est plus tôt.
                    ->whereRaw(BusinessTimeSql::localInstant('date_limite_candidature', 24 + self::PRODUCER_RESPONSE_WINDOW_HOURS).' > ?', [$now])
                    ->where(fn (Builder $d) => $d
                        ->whereNull('date_tournage')
                        ->orWhereRaw(BusinessTimeSql::localInstant('date_tournage').' > ?', [$now])))
                ->orWhere(fn (Builder $b) => $b
                    ->where('status', MissionStatus::PendingPayment->value)
                    ->where('type_mission', '!=', $ugc)
                    ->whereHas('payment', fn (Builder $p) => $p
                        ->where('status', MissionPaymentStatus::Pending->value)
                        ->where('created_at', '>', $now->copy()->subHours(MissionPaymentService::SELECTION_PAYMENT_WINDOW_HOURS))))
                // Commission UGC à payer ; une mission en attente de l'admin ne se paie pas encore (#316).
                ->orWhere(fn (Builder $b) => $b
                    ->where('status', MissionStatus::PendingPayment->value)
                    ->where('type_mission', $ugc)
                    ->where(fn (Builder $r) => $r
                        ->whereNull('price_review_status')
                        ->orWhere('price_review_status', '!=', PriceReviewStatus::Pending->value)))
                // Mission UGC hybride refusée par l'admin, retenue en brouillon : à corriger et renvoyer.
                ->orWhere(fn (Builder $b) => $b
                    ->where('status', MissionStatus::Draft->value)
                    ->where('type_mission', $ugc)
                    ->where('price_review_status', PriceReviewStatus::Refused->value))
                ->orWhere(fn (Builder $b) => $b
                    ->whereIn('status', [MissionStatus::Closed->value, MissionStatus::PendingAttendanceValidation->value])
                    ->where('type_mission', '!=', $ugc)
                    ->where(fn (Builder $d) => $d
                        ->whereNull('date_tournage')
                        ->orWhereRaw(BusinessTimeSql::localInstant('date_tournage').' <= ?', [$now]))
                    ->whereHas('payment', fn (Builder $p) => $p
                        ->where('status', MissionPaymentStatus::Paid->value)
                        ->whereHas('entries', fn (Builder $e) => $e
                            ->where('escrow_status', EscrowStatus::Locked->value)
                            ->where('attendance_status', AttendanceStatus::Pending->value)
                            ->whereHas('candidature', fn (Builder $c) => $c->where('status', '!=', CandidatureStatus::Expired->value)))))
                ->orWhere(fn (Builder $b) => $b
                    ->whereIn('status', [MissionStatus::Published->value, MissionStatus::Closed->value])
                    ->where('type_mission', $ugc)
                    ->whereHas('candidatures', fn (Builder $c) => $c
                        ->whereHas('deliverables', fn (Builder $d) => $d
                            ->where('validation_status', DeliverableValidationStatus::InReview->value))
                        // Même règle que Deliverable::notClosedByDispute : deal clos par litige, plus rien à valider.
                        ->whereDoesntHave('shipment', fn (Builder $s) => $s
                            ->where('tunnel_status', UgcTunnelStatus::ClosedByDispute->value))))
                // Envoi du produit à confirmer (to-do Producteur `ugc_shipment`) : mission UGC sans remboursement
                // de commission, au moins une Face confirmée sans colis, paiement réglé (hybride = escrow Locked
                // de cette Face, produit seul = commission payée).
                ->orWhere(fn (Builder $b) => $b->whereHas('candidatures', fn (Builder $c) => $c->scopes('awaitingProducerShipment')));
        });
    }

    /**
     * Début du jour de tournage en fuseau métier (exprimé en UTC), null sans date de tournage.
     */
    public function shootingDayStartsAt(): ?CarbonInterface
    {
        if ($this->date_tournage === null) {
            return null;
        }

        return Carbon::parse($this->date_tournage->toDateString(), (string) config('app.business_timezone'))
            ->startOfDay()
            ->utc();
    }

    /** Lot B6 (D3) : délai de réponse du Producer aux candidatures, après leur clôture. */
    public const PRODUCER_RESPONSE_WINDOW_HOURS = 72;

    /** Lot B6 : le Producer est relancé une fois quand il reste au plus ce délai. */
    public const PRODUCER_RESPONSE_REMINDER_BEFORE_HOURS = 24;

    /**
     * Fin du dernier jour de candidature (date_limite_candidature incluse), fuseau métier,
     * exprimée en UTC. Null sans date limite.
     */
    public function candidaturesCloseAt(): ?CarbonInterface
    {
        if ($this->date_limite_candidature === null) {
            return null;
        }

        return Carbon::parse($this->date_limite_candidature->toDateString(), (string) config('app.business_timezone'))
            ->addDay()
            ->startOfDay()
            ->utc();
    }

    /**
     * Lot B6 (D3) : échéance de réponse du Producer aux candidatures en attente =
     * clôture des candidatures + 72 h, ou début du jour de tournage s'il arrive plus tôt.
     * Source unique (relance, expiration). Null sans date limite.
     */
    public function producerResponseDeadline(): ?CarbonInterface
    {
        $closeAt = $this->candidaturesCloseAt();

        if ($closeAt === null) {
            return null;
        }

        $deadline = $closeAt->copy()->addHours(self::PRODUCER_RESPONSE_WINDOW_HOURS);
        $shootingStart = $this->shootingDayStartsAt();

        return $shootingStart !== null && $shootingStart->lessThan($deadline) ? $shootingStart : $deadline;
    }

    /**
     * Échéance de réponse au format affiché (« 24/10 à 00:00 », fuseau métier).
     */
    public function producerResponseDeadlineLabel(): ?string
    {
        $deadline = $this->producerResponseDeadline();

        if ($deadline === null) {
            return null;
        }

        $local = $deadline->copy()->setTimezone((string) config('app.business_timezone'));

        return $local->format('d/m').' à '.$local->format('H:i');
    }

    /**
     * Lot B5 : les présences se pointent à partir du jour du tournage (fuseau métier).
     * Sans date de tournage (données anciennes), rien ne permet de bloquer : ouvert.
     */
    public function isAttendanceOpen(): bool
    {
        $start = $this->shootingDayStartsAt();

        return $start === null || now()->gte($start);
    }

    /**
     * Raison affichée quand les présences ne sont pas encore ouvertes, null sinon.
     */
    public function attendanceBlockedReason(): ?string
    {
        if ($this->isAttendanceOpen()) {
            return null;
        }

        return 'Les présences se valident à partir du jour du tournage (le '
            .$this->date_tournage?->format('d/m/Y').').';
    }

    /**
     * Date du jour (Y-m-d) dans le fuseau métier (Bénin), pas en UTC : la date
     * limite est un jour calendaire béninois.
     */
    public static function businessToday(): string
    {
        return Carbon::now((string) config('app.business_timezone'))->toDateString();
    }

    /**
     * Scope : missions dont le Producteur a un compte User actif.
     * Symbole partagé UNIQUE du filtre is_active (story 3.0) — toute surface
     * de découverte Face/Public passe par ce scope, jamais de whereHas inline.
     */
    public function scopeWhereProducerActive(Builder $query): Builder
    {
        return $query->whereHas('producer', fn ($q) => $q
            ->whereHas('user', fn ($u) => $u->where('is_active', true))
        );
    }

    /**
     * Check if the mission is currently accepting candidatures
     * (deadline inclusive, jour calculé dans le fuseau métier `app.business_timezone`).
     */
    public function isAcceptingCandidatures(): bool
    {
        return $this->status === MissionStatus::Published
            && $this->date_limite_candidature !== null
            && $this->date_limite_candidature->toDateString() >= self::businessToday();
    }

    /**
     * Refus d'une action sur une mission dont la date limite de candidature est passée, avec la suite de
     * la phrase.
     *
     * @throws CodedValidationException
     */
    public function assertCandidatureDeadlineNotPassed(string $consequence): void
    {
        if ($this->candidatureDeadlinePassed()) {
            throw CodedValidationException::withCode(ErrorCodes::MissionDeadlinePassed, [
                'status' => ["La date limite de candidature de cette mission est passée\u{00A0}: {$consequence}"],
            ]);
        }
    }

    /** Jours laissés entre la clôture des candidatures et le dernier jour d'une prestation (#333). */
    public static function prestationApplicationMarginDays(): int
    {
        return (int) config('ugc.mission_prestation.application_margin_days', 7);
    }

    /** Dernière date limite de candidature possible pour une prestation qui finit ce jour-là (Y-m-d), incluse. */
    public static function latestPrestationDeadline(string $validityEndsOn): CarbonImmutable
    {
        return CarbonImmutable::parse($validityEndsOn)->startOfDay()->subDays(self::prestationApplicationMarginDays());
    }

    /**
     * Date limite de candidature trop proche de la fin de la période : la phrase à montrer sous le champ, avec
     * la date la plus tardive possible. Null si la date convient. Seule règle de cette borne, à la création
     * comme partout où la mission repart en ligne avec sa date.
     */
    public static function prestationDeadlineError(string $deadline, string $validityEndsOn): ?string
    {
        $latest = self::latestPrestationDeadline($validityEndsOn);

        if (CarbonImmutable::parse($deadline)->toDateString() <= $latest->toDateString()) {
            return null;
        }

        return "Choisissez une date au plus tard le {$latest->format('d/m/Y')}, "
            .self::prestationApplicationMarginDays()."\u{00A0}jours avant la fin de la période.";
    }

    /** La date limite de cette mission prestation laisse trop peu de temps pour venir. Faux pour un produit. */
    public function prestationDeadlineIsTooLate(): bool
    {
        return $this->isPrestation()
            && $this->date_limite_candidature !== null
            && $this->validity_ends_on !== null
            && self::prestationDeadlineError($this->date_limite_candidature->toDateString(), $this->validity_ends_on->toDateString()) !== null;
    }

    /**
     * Dernier jour, inclus, où une Face renonce à sa place sans sanction (#335) : dernier jour de validité moins
     * la marge réglée. Fin le 9 février : le 2 février. Null pour un produit. Seule règle de cette date.
     */
    public function lastRenounceDay(): ?CarbonImmutable
    {
        if (! $this->isPrestation() || $this->validity_ends_on === null) {
            return null;
        }

        return CarbonImmutable::parse($this->validity_ends_on->toDateString())
            ->subDays((int) config('ugc.mission_prestation.renounce_margin_days', 7));
    }

    /** Aujourd'hui, au jour du Bénin, une Face peut-elle encore renoncer sans sanction ? Faux pour un produit. */
    public function canStillBeRenounced(): bool
    {
        $lastDay = $this->lastRenounceDay();

        return $lastDay !== null && self::businessToday() <= $lastDay->toDateString();
    }

    /** Refus de remettre en ligne une telle mission, avec la suite de la phrase. */
    public static function prestationDeadlineTooLateMessage(string $consequence): string
    {
        return 'Les candidatures de cette mission se clôturent moins de '.self::prestationApplicationMarginDays()
            ."\u{00A0}jours avant la fin de la période\u{00A0}: {$consequence}";
    }

    /**
     * Peut-on ajouter des places ? UGC publiée ou fermée (pleine), jamais remboursée ni retenue par la vérification de prix.
     */
    public function canAddPlaces(): bool
    {
        return $this->type_mission === MissionType::Ugc
            && in_array($this->status, [MissionStatus::Published, MissionStatus::Closed], true)
            // Close sans avoir passé la vérification de prix : jamais remise en ligne.
            && ! $this->isHeldForPriceReview()
            && ! $this->commissionGivenBack()
            && ! $this->prestationDeadlineIsTooLate();
    }

    public const COMMISSION_GIVEN_BACK_MESSAGE = "La commission de cette mission a été rendue ou est en cours de remboursement\u{00A0}: elle ne peut pas être rouverte. Créez une nouvelle mission pour recruter d'autres Faces.";

    /** Suite du refus de retenir une Face quand la période de la prestation est finie (#335). */
    public const PERIOD_OVER_ACCEPT_CONSEQUENCE = "cette mission n'accepte plus de Face.";

    public const COMMISSION_GIVEN_BACK_ACCEPT_MESSAGE = "La commission de cette mission a été rendue ou est en cours de remboursement\u{00A0}: elle n'accepte plus de Face. Créez une nouvelle mission pour recruter.";

    /**
     * Commission de publication rendue, ou en cours de remboursement : WeAct ne gagne plus rien sur
     * cette mission UGC, qui ne recrute donc plus.
     */
    public function commissionGivenBack(): bool
    {
        return $this->type_mission === MissionType::Ugc
            && ($this->commission_refund_requested_at !== null || $this->commission_refunded_at !== null);
    }

    /**
     * Le Producteur peut-il rouvrir cette mission ? Mêmes règles que ReopenMissionRequest.
     *
     * Sans requête si la mission vient de withProducerFacts, ou si son paiement chargé répond déjà.
     */
    public function canReopen(): bool
    {
        if ($this->status !== MissionStatus::Closed || $this->isHeldForPriceReview() || $this->commissionGivenBack() || $this->prestationDeadlineIsTooLate()) {
            return false;
        }

        if ($this->relationLoaded('payment')
            && in_array($this->payment?->status, [MissionPaymentStatus::Pending, MissionPaymentStatus::Paid], true)) {
            return false;
        }

        return ! $this->producerFact('has_cash_payment');
    }

    /**
     * Le Producteur propriétaire est-il actif ? (gardes détail/apply, story 3.0)
     * Query dédiée — ne PAS loadMissing('producer.user') : ProducerResource
     * exposerait is_active via whenLoaded('user') (contrat API, D-3.0.d).
     */
    public function hasActiveProducer(): bool
    {
        return $this->producer()
            ->whereHas('user', fn ($u) => $u->where('is_active', true))
            ->exists();
    }

    /**
     * Lot C3 : statut affiché (le statut stocké reste inchangé).
     *  - pending_payment : UGC => « Commission à payer », standard => « Paiement en cours »
     *  - closed          : UGC => « En cours » (recrutement clos, tunnel actif), « Clôturée » si aucune
     *                      Face n'est engagée ; standard payée => « Payée, en préparation » ; standard sans
     *                      paiement (clôture manuelle) => « Clôturée »
     *  - autres          : libellé du statut stocké.
     */
    public function displayStatus(bool $hasPaidPayment): MissionDisplayStatus
    {
        $isUgc = $this->type_mission === MissionType::Ugc;

        return match ($this->status) {
            MissionStatus::Draft => MissionDisplayStatus::Draft,
            MissionStatus::Published => MissionDisplayStatus::Published,
            MissionStatus::PendingPayment => $isUgc ? MissionDisplayStatus::CommissionDue : MissionDisplayStatus::PaymentInProgress,
            MissionStatus::Closed => match (true) {
                $isUgc => $this->hasEngagedCandidature() ? MissionDisplayStatus::InProgress : MissionDisplayStatus::Closed,
                $hasPaidPayment => MissionDisplayStatus::PaidPreparing,
                default => MissionDisplayStatus::Closed,
            },
            MissionStatus::PendingAttendanceValidation => MissionDisplayStatus::AttendancePending,
            MissionStatus::Completed => MissionDisplayStatus::Completed,
        };
    }

    /**
     * Mission UGC sans preuve de prix, en attente de l'admin ou refusée (#316) : jamais publiée, sa
     * commission ne se paie pas.
     */
    public function isHeldForPriceReview(): bool
    {
        return $this->price_review_status?->holdsRequest() ?? false;
    }

    /**
     * Check if this mission has a pending (unpaid) payment record.
     */
    public function hasPendingPayment(): bool
    {
        return $this->status === MissionStatus::PendingPayment;
    }

    /**
     * Whether cash money is (or was) held for this mission: a paid MissionPayment, or any
     * escrow entry attached to a MissionPayment (parent set) that is Locked or already
     * settled (Released / Refunded). Parentless hybrid UGC entries are NOT cash and are
     * ignored. Such a mission can never be deleted nor reopened.
     */
    public function hasCashEscrow(): bool
    {
        $paid = MissionPayment::query()
            ->where('mission_id', $this->id)
            ->where('status', MissionPaymentStatus::Paid->value)
            ->exists();

        if ($paid) {
            return true;
        }

        return MissionPaymentCandidature::query()
            ->whereHas('missionPayment', fn (Builder $q) => $q->where('mission_id', $this->id))
            ->whereIn('escrow_status', [
                EscrowStatus::Locked->value,
                EscrowStatus::Released->value,
                EscrowStatus::Refunded->value,
            ])
            ->exists();
    }

    public const ALREADY_PAID_MESSAGE = "Vous avez déjà payé sur cette mission\u{00A0}: elle ne peut plus être supprimée. Vous pouvez la clôturer pour ne plus recevoir de candidatures.";

    public const PAYMENT_OPEN_MESSAGE = 'Un paiement est en cours sur cette mission. Attendez son résultat avant de la supprimer.';

    /**
     * Le Producteur a-t-il payé sur cette mission UGC ? Commission de publication, même rendue, ou
     * place réglée, même remboursée : WeAct garde sa part, l'effacer fausserait les revenus.
     */
    public function hasUgcProducerPayment(): bool
    {
        return $this->type_mission === MissionType::Ugc
            && ($this->commission_paid_at !== null || $this->producerFact('has_paid_ugc_place'));
    }

    /**
     * Première règle qui interdit au Producteur de supprimer cette mission, ou null. Source unique de
     * DeleteMissionRequest, de MissionService::deleteMission (sous verrou) et de `can_delete`. Un
     * paiement seulement ouvert n'y figure pas : son état se lit chez FedaPay, au moment du clic.
     *
     * Sans requête si la mission vient de withProducerFacts.
     */
    public function deletionBlocker(): ?string
    {
        return match (true) {
            // Une mission UGC retenue par la vérification de prix n'a encore rien pu payer (#316) :
            // « Annuler la demande » la supprime, sous les autres règles ci-dessous.
            in_array($this->status, [MissionStatus::Closed, MissionStatus::PendingPayment, MissionStatus::Completed], true)
                && ! ($this->status === MissionStatus::PendingPayment && $this->isHeldForPriceReview()) => 'Une mission clôturée, en attente de paiement ou terminée ne peut pas être supprimée',
            $this->status === MissionStatus::PendingAttendanceValidation => 'Une mission en attente de validation des présences ne peut pas être supprimée',
            // Whatever its status, a mission holding cash escrow (paid or settled) is never deletable.
            $this->producerFact('has_cash_payment') => 'Une mission dont le paiement a été effectué ne peut pas être supprimée.',
            // Une place prestation en attente de passage n'y figure pas : la mission a été payée, refus plus bas.
            $this->producerFact('has_shipped_product') => $this->isPrestation() ? self::VISIT_CONFIRMED_MESSAGE : self::PRODUCT_SHIPPED_MESSAGE,
            // Supprimer effacerait le deal avant la décision.
            $this->producerFact('has_open_ugc_dispute') => "Un litige UGC est en cours sur cette mission\u{00A0}: elle ne peut pas être supprimée avant sa fin.",
            $this->hasUgcProducerPayment() => self::ALREADY_PAID_MESSAGE,
            default => null,
        };
    }

    /**
     * Commission de publication que la date limite peut encore rendre, pour l'annoncer avant de
     * clôturer. Null s'il n'y a rien à rendre ou si la date est passée.
     *
     * Produit : `face_confirmed` dit que la commission est acquise. Prestation (#339) : c'est
     * `prestation_commission_kept`, présent seulement là, car une place confirmée ne suffit pas.
     *
     * @return array{amount: int, deadline: string, face_confirmed: bool, prestation_commission_kept?: bool}|null
     */
    public function refundablePublicationCommission(): ?array
    {
        if ($this->type_mission !== MissionType::Ugc
            || $this->status !== MissionStatus::Published
            || $this->commission_paid_at === null
            || $this->commission_refunded_at !== null
            || (int) $this->commission_ugc <= 0
            || $this->date_limite_candidature === null
            || $this->candidatureDeadlinePassed()) {
            return null;
        }

        return [
            'amount' => (int) $this->commission_ugc,
            'deadline' => $this->date_limite_candidature->toDateString(),
            'face_confirmed' => $this->producerFact('has_confirmed_ugc_face'),
            ...($this->isPrestation() ? ['prestation_commission_kept' => $this->producerFact('has_earned_ugc_commission')] : []),
        ];
    }

    /**
     * Mission UGC clôturée sans aucune Face engagée : plus rien à suivre. Seule règle qui la retire du
     * filtre « En cours » du Producteur et la range dans « Terminées », avec son badge « Clôturée ».
     */
    public function scopeUgcClosedWithoutFace(Builder $query): Builder
    {
        return $query
            ->where('type_mission', MissionType::Ugc->value)
            ->where('status', MissionStatus::Closed->value)
            ->whereDoesntHave('candidatures', fn ($q) => $q->whereIn('status', CandidatureStatus::engaged()));
    }

    /**
     * Missions UGC publiées, date limite passée, dont aucune Face n'est engagée ni n'a terminé et dont
     * au moins une place est close par litige, ou libérée après une suspension jamais reprise
     * (UgcSuspensionService::releaseAbandonedPlace) : plus rien ne peut les terminer. Mission prestation :
     * aussi quand une Face avait confirmé sa place et n'est pas venue, absente, partie ou libérée (#338). Sa
     * place est annulée et son envoi resté en attente de passage. Mission prestation payante : aussi quand aucune
     * place n'a jamais été confirmée (prestation seule : la commission rendue la clôture, #339). Une mission
     * prestation attend tant que le Producteur peut encore répondre (scopePrestationAwaitingProducerAnswer).
     */
    public function scopeUgcEndedInDispute(Builder $query): Builder
    {
        return $query
            ->where('type_mission', MissionType::Ugc->value)
            ->where('status', MissionStatus::Published->value)
            ->whereDate('date_limite_candidature', '<', self::businessToday())
            ->whereNot(fn ($answerable) => $answerable->scopes('prestationAwaitingProducerAnswer'))
            ->whereDoesntHave('candidatures', fn ($q) => $q->whereIn('status', CandidatureStatus::engaged()))
            ->where(fn ($ended) => $ended
                ->whereHas('candidatures', fn ($place) => $place
                    ->whereHas('shipment', fn ($q) => $q->where('tunnel_status', UgcTunnelStatus::ClosedByDispute->value))
                    ->orWhere(fn ($abandoned) => $abandoned
                        ->where('status', CandidatureStatus::Cancelled->value)
                        ->whereHas('shipment', fn ($q) => $q->where('tunnel_status', UgcTunnelStatus::Suspended->value)))
                    ->orWhere(fn ($notVisited) => $notVisited
                        ->where('status', CandidatureStatus::Cancelled->value)
                        ->whereHas('shipment', fn ($q) => $q->where('tunnel_status', UgcTunnelStatus::AwaitingVisit->value))
                        ->whereHas('mission', fn ($mission) => $mission->scopes('offersPrestation'))))
                ->orWhere(fn ($neverConfirmed) => $neverConfirmed
                    ->scopes('offersPrestation')
                    ->where('type_compensation', CompensationType::Hybrid->value)));
    }

    /**
     * Missions prestation dont le Producteur peut encore retenir une Face : publiées, une candidature en attente,
     * et moins de 72 h depuis la date limite. Seule règle de cette attente : ni la clôture (scopeUgcEndedInDispute)
     * ni la commission rendue (UgcRefundService::closeMissionPastDeadlineWithoutEngagement) ne passent avant.
     * Bornée par producerResponseDeadline (une mission UGC n'a pas de jour de tournage), jamais par la seule
     * candidature en attente : un paiement ouvert puis abandonné la laisse en attente pour toujours.
     */
    public function scopePrestationAwaitingProducerAnswer(Builder $query): Builder
    {
        return $query
            ->scopes('offersPrestation')
            ->where('status', MissionStatus::Published->value)
            ->whereRaw(BusinessTimeSql::localInstant('date_limite_candidature', 24 + self::PRODUCER_RESPONSE_WINDOW_HOURS).' > ?', [now()])
            ->whereHas('candidatures', fn ($q) => $q->where('status', CandidatureStatus::Pending->value));
    }

    /** Missions UGC qui offrent une prestation : même question que isPrestation(), en requête. */
    public function scopeOffersPrestation(Builder $query): Builder
    {
        return $query->where('type_mission', MissionType::Ugc->value)->where('ugc_nature', UgcNature::Prestation->value);
    }

    /** Dernier jour de candidature dépassé (fuseau métier). Faux sans date limite. */
    public function candidatureDeadlinePassed(): bool
    {
        return $this->date_limite_candidature !== null
            && $this->date_limite_candidature->toDateString() < self::businessToday();
    }

    /** Fin du dernier jour de candidature : minuit au Bénin. Null sans date limite. */
    public function candidatureDeadlineEndsAt(): ?CarbonInterface
    {
        if ($this->date_limite_candidature === null) {
            return null;
        }

        return Carbon::createFromFormat('!Y-m-d', $this->date_limite_candidature->toDateString(), (string) config('app.business_timezone'))
            ?->addDay()
            ->utc();
    }

    /**
     * Faits lus par les actions du Producteur (supprimer, clôturer, rouvrir, terminer), un `exists` par fait.
     *
     * @return array<string, \Closure(Builder<Model>): mixed>
     */
    private static function producerFactQueries(): array
    {
        $settled = [EscrowStatus::Locked->value, EscrowStatus::Released->value, EscrowStatus::Refunded->value];

        return [
            'payment as has_cash_payment' => fn ($q) => $q->where(fn ($any) => $any
                ->whereIn('status', [MissionPaymentStatus::Pending->value, MissionPaymentStatus::Paid->value])
                ->orWhereHas('entries', fn ($entry) => $entry->whereIn('escrow_status', $settled))),
            'candidatures as has_shipped_product' => fn ($q) => $q
                ->whereNotIn('status', [
                    CandidatureStatus::Rejected->value,
                    CandidatureStatus::Cancelled->value,
                    CandidatureStatus::Expired->value,
                ])
                // En attente de passage (#335) : aucun produit n'est parti, le deal n'a pas commencé.
                ->whereHas('shipment', fn ($shipment) => $shipment->where('tunnel_status', '!=', UgcTunnelStatus::AwaitingVisit->value)),
            'candidatures as has_open_ugc_dispute' => fn ($q) => $q->whereHas('ugcDisputes', fn ($dispute) => $dispute->open()),
            'candidatures as has_paid_ugc_place' => fn ($q) => $q->whereHas('paymentEntry', fn ($entry) => $entry
                ->whereNull('mission_payment_id')
                ->whereIn('escrow_status', $settled)),
            'candidatures as has_confirmed_ugc_face' => fn ($q) => $q->scopes('confirmedByUgcFace'),
            'candidatures as has_earned_ugc_commission' => fn ($q) => $q->scopes('earningUgcCommission'),
            'candidatures as has_active_face' => fn ($q) => $q->whereIn('status', self::UGC_ACTIVE_CANDIDATURE_STATUSES),
            'candidatures as has_completed_face' => fn ($q) => $q->where('status', CandidatureStatus::Completed->value),
        ];
    }

    private function producerFact(string $name): bool
    {
        if (! array_key_exists($name, $this->getAttributes())) {
            foreach (self::producerFactQueries() as $alias => $constrain) {
                [$relation, $fact] = explode(' as ', $alias);
                if ($fact === $name) {
                    return $this->{$relation}()->tap($constrain)->exists();
                }
            }
        }

        return (bool) $this->getAttribute($name);
    }

    /** Précharge les faits des actions du Producteur, pour une liste. */
    public function scopeWithProducerFacts(Builder $query): Builder
    {
        return $query->withExists(self::producerFactQueries());
    }

    /**
     * Même chose pour une mission déjà chargée. Sans requête hors brouillon ou publiée : le statut
     * répond seul.
     */
    public function loadProducerFacts(): static
    {
        $this->setAttribute('for_producer', true)->syncOriginalAttribute('for_producer');

        return in_array($this->status, [MissionStatus::Draft, MissionStatus::Published], true)
            ? $this->loadExists(self::producerFactQueries())
            : $this;
    }

    /** Les faits du Producteur sont posés : MissionResource expose `can_delete`. */
    public function hasProducerFacts(): bool
    {
        $attributes = $this->getAttributes();

        return isset($attributes['for_producer']) || array_key_exists('has_paid_ugc_place', $attributes);
    }

    /** Refus de suppression une fois le produit envoyé, partagé par DeleteMissionRequest et MissionService::deleteMission. */
    public const PRODUCT_SHIPPED_MESSAGE = 'Un produit a déjà été envoyé à une Face : cette mission ne peut plus être supprimée. Vous pouvez la clôturer pour ne plus recevoir de candidatures.';

    /** Même refus sur une prestation, une fois le passage d'une Face confirmé. */
    public const VISIT_CONFIRMED_MESSAGE = "Une Face est déjà venue pour cette prestation\u{00A0}: cette mission ne peut plus être supprimée. Vous pouvez la clôturer pour ne plus recevoir de candidatures.";

    /**
     * Whether a cash entry still blocks completion: a Disputed entry (open dispute) or an
     * Absent one whose 72 h dispute window has not elapsed. A legacy Absent row without `notified_at`
     * counts as a closed window (the settle cron skips it too — treating it as open would freeze it forever).
     */
    public function hasOpenAttendanceDispute(): bool
    {
        return MissionPaymentCandidature::query()
            ->whereHas('missionPayment', fn (Builder $q) => $q->where('mission_id', $this->id))
            ->where('escrow_status', EscrowStatus::Locked->value)
            ->where(function (Builder $q): void {
                $q->where('attendance_status', AttendanceStatus::Disputed->value)
                    ->orWhere(function (Builder $absent): void {
                        $absent->where('attendance_status', AttendanceStatus::Absent->value)
                            ->where('notified_at', '>', now()->subHours(72));
                    });
            })
            ->exists();
    }

    /** Lot B4 : message du blocage « toutes les places remboursées » (aussi testé par la clôture automatique). */
    public const NO_FACE_CONFIRMED_MESSAGE = "Aucune Face n'a confirmé sa participation : il n'y a rien à terminer. Les places ont été remboursées sur votre wallet.";

    /**
     * First rule that prevents the Producer from completing this mission, as
     * [error key, message], or null when none applies. Single source of truth shared by
     * CompleteMissionRequest (422) and MissionResource::can_complete (UI button).
     *
     * @return array{0: string, 1: string}|null
     */
    public function completionBlocker(): ?array
    {
        $onlyClosed = 'Seules les missions clôturées peuvent être marquées comme terminées';

        // Lot B8 : une mission UGC n'a pas de MissionPayment (commission payée à la
        // publication, escrow hybride par candidature) ; règle dédiée.
        if ($this->type_mission === MissionType::Ugc) {
            return $this->ugcCompletionBlocker($onlyClosed);
        }

        if ($this->status === MissionStatus::Draft || $this->status === MissionStatus::Published) {
            return ['status', $onlyClosed];
        }

        if ($this->status === MissionStatus::PendingPayment) {
            return ['status', 'Le paiement doit être confirmé avant de terminer la mission'];
        }

        if ($this->status === MissionStatus::Completed) {
            return ['status', 'Cette mission est déjà terminée'];
        }

        // The 72h dispute window (or an open dispute) must be settled first — through the
        // crons / admin resolution — before the Producer can force the completion.
        if ($this->hasOpenAttendanceDispute()) {
            return ['status', 'Une absence est encore dans sa fenêtre de contestation de 72 h ou fait l\'objet d\'un litige : la mission ne peut pas être terminée pour le moment.'];
        }

        /** @var MissionPayment|null $payment */
        $payment = $this->payment;

        if (! $payment || $payment->status !== MissionPaymentStatus::Paid) {
            return ['status', 'Le paiement doit être confirmé avant de terminer la mission'];
        }

        $selectedCandidatureIds = $payment->entries()->pluck('candidature_id');

        if ($selectedCandidatureIds->isEmpty()) {
            return ['candidatures', 'Cette mission n\'a aucune candidature sélectionnée'];
        }

        $hasUnconfirmedSelectedFaces = Candidature::whereIn('id', $selectedCandidatureIds)
            ->where('status', CandidatureStatus::Accepted)
            ->exists();

        if ($hasUnconfirmedSelectedFaces) {
            return ['candidatures', 'Toutes les faces sélectionnées doivent confirmer leur participation avant de terminer la mission'];
        }

        // Lot B4 : une place libérée garde son argent en séquestre jusqu'à une remplaçante
        // ou son remboursement ; terminer la verserait à tort.
        $hasPendingFreedPlace = $payment->entries()
            ->whereNotNull('freed_at')
            ->where('escrow_status', EscrowStatus::Locked->value)
            ->exists();

        if ($hasPendingFreedPlace) {
            return ['candidatures', 'Une place libérée attend une remplaçante ou son remboursement : la mission ne peut pas encore être terminée.'];
        }

        // Lot B4 : toutes les Faces sélectionnées ont expiré (places remboursées) : rien à terminer.
        $hasEngagedFace = Candidature::whereIn('id', $selectedCandidatureIds)
            ->whereIn('status', [
                CandidatureStatus::Confirmed->value,
                CandidatureStatus::InProgress->value,
                CandidatureStatus::Completed->value,
            ])
            ->exists();

        if (! $hasEngagedFace) {
            return ['candidatures', self::NO_FACE_CONFIRMED_MESSAGE];
        }

        return null;
    }

    /**
     * Whether MissionService::completeMission would accept this mission right now
     * (its status gate + every CompleteMissionRequest rule).
     */
    public function canBeCompleted(): bool
    {
        return $this->hasCompletableStatus() && $this->completionBlocker() === null;
    }

    /**
     * Status gate of canBeCompleted(), without evaluating completionBlocker() (callers that already
     * hold the blocker avoid its queries, e.g. the Producer show summary).
     */
    public function hasCompletableStatus(): bool
    {
        // Lot B8 : une mission UGC dont le recrutement est fini peut être encore publiée
        // (date limite passée sans avoir rempli toutes les places).
        $completableStatuses = $this->type_mission === MissionType::Ugc
            ? [MissionStatus::Closed, MissionStatus::Published]
            : [MissionStatus::Closed, MissionStatus::PendingAttendanceValidation];

        return in_array($this->status, $completableStatuses, true);
    }

    /**
     * Lot B8 : statuts de candidature UGC encore engagés dans une livraison (non terminaux).
     *
     * @var list<CandidatureStatus>
     */
    public const UGC_ACTIVE_CANDIDATURE_STATUSES = [
        CandidatureStatus::Accepted,
        CandidatureStatus::Confirmed,
        CandidatureStatus::InProgress,
    ];

    /**
     * Lot B8 : règle de fin d'une mission UGC. Terminable quand le recrutement est fini
     * (clôturée, ou date limite de candidature passée), qu'aucune Face engagée n'est encore
     * en cours de livraison (acceptée, confirmée, en cours) et qu'au moins une livraison
     * est terminée. Aucun argent ne bouge à la fin : chaque candidature est déjà réglée.
     *
     * @return array{0: string, 1: string}|null
     */
    private function ugcCompletionBlocker(string $onlyClosed): ?array
    {
        if ($this->status === MissionStatus::Completed) {
            return ['status', 'Cette mission est déjà terminée'];
        }

        if ($this->status === MissionStatus::PendingPayment) {
            return ['status', 'La commission doit être réglée avant de terminer la mission'];
        }

        $recruitmentOver = $this->status === MissionStatus::Closed
            || ($this->status === MissionStatus::Published
                && $this->date_limite_candidature !== null
                && $this->date_limite_candidature->toDateString() < self::businessToday());

        if (! $recruitmentOver) {
            return ['status', $onlyClosed];
        }

        if ($this->producerFact('has_active_face')) {
            return ['candidatures', 'Toutes les Faces engagées doivent avoir terminé leur livraison (ou quitté la mission) avant de terminer la mission.'];
        }

        if (! $this->producerFact('has_completed_face')) {
            return ['candidatures', "Cette mission n'a aucune livraison terminée."];
        }

        return null;
    }

    /**
     * Count the candidatures that engage a slot of this mission's capacity (ugc-9-1, D-9.1.f).
     *
     * Engaged = accepted | confirmed | in_progress | completed — the same set
     * duplicated inline at the accept / settlement / refund call-sites. The reopen
     * helper (MissionPaymentService::reopenMissionIfSlotFreed) compares this count
     * against `nombre_faces_voulu` to decide whether a freed slot reopens the mission.
     */
    public function engagedCandidaturesCount(): int
    {
        return $this->candidatures()->whereIn('status', CandidatureStatus::engaged())->count();
    }

    /**
     * Jusqu'à quand les Faces peuvent postuler à une place libre de cette mission UGC, ou null si
     * aucune place ne s'ouvre. Seule règle de réouverture : lue après le départ d'une Face pour
     * rouvrir la mission, et avant lui pour l'annoncer (`$leaving` = places encore occupées que
     * la décision va libérer). Une mission que le Producteur a clôturée lui-même reste fermée.
     *
     * Sans requête si la mission vient de withFreePlaceFacts.
     */
    public function freePlaceOpenUntil(int $leaving = 0): ?CarbonInterface
    {
        $deadline = $this->date_limite_candidature;
        if (! in_array($this->status, [MissionStatus::Published, MissionStatus::Closed], true)
            || $this->closed_by_producer_at !== null
            || $this->isHeldForPriceReview()
            || $this->commissionGivenBack()
            || $deadline === null
            || $deadline->toDateString() < self::businessToday()) {
            return null;
        }

        $engaged = $this->getAttributes()['engaged_candidatures_count'] ?? $this->engagedCandidaturesCount();
        if ((int) $engaged - $leaving >= $this->nombre_faces_voulu) {
            return null;
        }

        // Aucun MissionPayment : aucun argent de mission cash à chercher.
        $withoutCash = $this->relationLoaded('payment') && $this->getRelation('payment') === null;

        return ($withoutCash || ! $this->hasCashEscrow()) && ! $this->producerAccountDeleted() ? $deadline : null;
    }

    /** Le Producteur a supprimé son compte (voir User::isDeletedAccount). */
    public function producerAccountDeleted(): bool
    {
        // Déjà chargé : pas de requête par ligne dans une liste (scopeWithFreePlaceFacts).
        if ($this->relationLoaded('producer') && $this->producer?->relationLoaded('user')) {
            return $this->producer->anonymized_at !== null
                || $this->producer->user?->hasAnonymizedEmail() === true;
        }

        return User::isDeletedProfile(Producer::class, $this->producer_id);
    }

    /**
     * Mission prestation seule : pourquoi WeAct garde déjà la commission de publication, quoi qu'on décide des
     * places encore en jeu. Null tant qu'elle peut être rendue. Un passage contesté ne compte pas encore.
     *
     * Sans requête si la mission vient de withFreePlaceFacts.
     */
    public function keptCommissionReason(): ?string
    {
        $fact = fn (string $name): bool => (bool) ($this->getAttributes()[$name]
            ?? $this->candidatures()->tap(self::keptCommissionFacts()["candidatures as {$name}"])->exists());

        return match (true) {
            $fact('has_settled_visit') => 'un autre passage est déjà confirmé sur cette mission',
            $fact('has_earned_commission') => "une autre prestation de cette mission n'a pas été assurée",
            default => null,
        };
    }

    /** @return array<string, \Closure> */
    private static function keptCommissionFacts(): array
    {
        $undisputed = fn ($q) => $q->whereDoesntHave('ugcDisputes', fn ($dispute) => $dispute->open());

        return [
            'candidatures as has_settled_visit' => fn ($q) => $q->scopes('visitedByUgcFace')->tap($undisputed),
            'candidatures as has_earned_commission' => fn ($q) => $q->scopes('earningUgcCommission')->tap($undisputed),
        ];
    }

    /** Précharge ce que lisent freePlaceOpenUntil et keptCommissionReason, pour une liste. */
    public function scopeWithFreePlaceFacts(Builder $query): Builder
    {
        return $query->with(['payment', 'producer.user'])->withCount([
            'candidatures as engaged_candidatures_count' => fn ($q) => $q->whereIn('status', CandidatureStatus::engaged()),
        ])->withExists(self::keptCommissionFacts());
    }
}
