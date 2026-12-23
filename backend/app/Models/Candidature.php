<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasRouteUuid;
use App\Enums\AttendanceStatus;
use App\Enums\CandidatureStatus;
use App\Enums\CompensationType;
use App\Enums\DisputeResolutionOutcome;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcNature;
use App\Enums\UgcTunnelStatus;
use App\Services\MissionPaymentService;
use App\Support\BusinessTimeSql;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * @property string $uuid
 * @property int $id
 * @property int $face_id
 * @property int $mission_id
 * @property string|null $message_motivation
 * @property \App\Enums\CandidatureStatus $status
 * @property \Illuminate\Support\Carbon|null $accepted_at
 * @property \Illuminate\Support\Carbon|null $confirmed_at Mission UGC : confirmation de la Face, jamais effacée ensuite
 * @property string|null $place_closed_reason Place UGC close : raison interne, jamais montrée telle quelle (PrestationPlaceClosure)
 * @property \Illuminate\Support\Carbon|null $place_closed_at
 * @property \Illuminate\Support\Carbon|null $confirmation_reminder_sent_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read \App\Models\Face|null $face
 * @property-read \App\Models\Mission|null $mission
 * @property-read \App\Models\Conversation|null $conversation
 * @property-read \App\Models\MissionPaymentCandidature|null $paymentEntry
 * @property-read \App\Models\Shipment|null $shipment
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Deliverable> $deliverables
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\UgcDispute> $ugcDisputes
 */
class Candidature extends Model
{
    use HasFactory;
    use HasRouteUuid;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'face_id',
        'mission_id',
        'message_motivation',
        'status',
        'accepted_at',
        'confirmed_at',
        'confirmation_reminder_sent_at',
        'place_closed_reason',
        'place_closed_at',
    ];

    /**
     * La raison brute peut dire qu'une Face ne s'est pas présentée ou a supprimé son compte.
     *
     * @var list<string>
     */
    protected $hidden = [
        'place_closed_reason',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CandidatureStatus::class,
            'accepted_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'confirmation_reminder_sent_at' => 'datetime',
            'place_closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Autorisation d'image : une candidature qui meurt avant la prise d'effet annule son contrat
        // (couvre le dénouement UGC, la suppression de mission, le rejet et l'expiration).
        static::updated(function (Candidature $candidature): void {
            if ($candidature->wasChanged('status') && in_array($candidature->status, [
                CandidatureStatus::Cancelled,
                CandidatureStatus::Rejected,
                CandidatureStatus::Expired,
            ], true)) {
                ImageContract::voidForCandidature($candidature->id);
            }
        });
    }

    /**
     * Contrat d'autorisation d'image signé par la Face (null avant sa signature).
     *
     * @return HasOne<ImageContract, $this>
     */
    public function imageContract(): HasOne
    {
        return $this->hasOne(ImageContract::class);
    }

    /**
     * La Face doit-elle signer l'autorisation d'image pour confirmer ? Null (clé à omettre) si la
     * fonctionnalité est éteinte ou si `imageContract` / `mission.imageTerms` ne sont pas chargées :
     * jamais de lazy-load.
     */
    public function mustSignImageContract(): ?bool
    {
        if (! config('image_contracts.enabled')
            || ! $this->relationLoaded('imageContract')
            || ! $this->relationLoaded('mission')
            || $this->mission === null
            || ! $this->mission->relationLoaded('imageTerms')) {
            return null;
        }

        return $this->status === CandidatureStatus::Accepted
            && $this->mission->imageTerms !== null
            && $this->imageContract === null;
    }

    /**
     * Get the Face that submitted this candidature.
     */
    public function face(): BelongsTo
    {
        return $this->belongsTo(Face::class);
    }

    /**
     * Get the Mission this candidature is for.
     */
    public function mission(): BelongsTo
    {
        return $this->belongsTo(Mission::class);
    }

    /**
     * Get the paid escrow entry (per-Face amount) for this candidature.
     *
     * Created together with the candidature acceptance inside
     * MissionPaymentService::markAsPaid(), so it is reliably present for
     * accepted/confirmed/in_progress candidatures. Read-only helper used by
     * the admin engagements view to surface montant_face_recoit.
     */
    public function paymentEntry(): HasOne
    {
        return $this->hasOne(MissionPaymentCandidature::class, 'candidature_id');
    }

    /**
     * Get the conversation associated with this candidature.
     */
    public function conversation(): HasOne
    {
        return $this->hasOne(Conversation::class);
    }

    /**
     * Get the UGC shipment attached to this engaged candidature (tunnel étape 3).
     *
     * @return MorphOne<Shipment, $this>
     */
    public function shipment(): MorphOne
    {
        return $this->morphOne(Shipment::class, 'owner');
    }

    /**
     * Le Producteur peut-il encore libérer cette place UGC ? Relu sous verrou par
     * MissionPaymentService::unwindUgcCandidatureSlot ; la raison d'un refus est dans producerReleaseBlocker.
     */
    public function canBeReleasedByProducer(): bool
    {
        return $this->mission?->type_mission === MissionType::Ugc && $this->producerReleaseBlocker() === null;
    }

    /** Seule raison d'un refus de libérer que l'écran du Producteur explique d'avance (#337). */
    public const RELEASE_PERIOD_STARTED = "La période de validité a commencé\u{00A0}: la place de cette Face ne peut plus être libérée.";

    /**
     * Ce qui empêche le Producteur de libérer cette place UGC, dit en une phrase ; null s'il le peut, que la
     * Face ait confirmé ou non. Produit : jusqu'à son envoi. Prestation (#335) : la Face n'est pas venue,
     * aucun litige n'est ouvert, et la période de validité n'a pas commencé (jour du Bénin). Lit `mission`,
     * `shipment` et `ugcDisputes` : les charger d'avance dans une liste.
     */
    public function producerReleaseBlocker(): ?string
    {
        $held = in_array($this->status, [CandidatureStatus::Accepted, CandidatureStatus::Confirmed], true);
        $notHeld = 'Seule une place acceptée ou confirmée peut être libérée.';

        if ($this->mission?->isPrestation() !== true) {
            return match (true) {
                $this->shipment !== null => "Le produit a déjà été envoyé à cette Face\u{00A0}: sa place ne peut plus être libérée.",
                ! $held => $notHeld,
                default => null,
            };
        }

        $startsOn = $this->mission->validity_starts_on?->toDateString();

        return match (true) {
            ! $held => $notHeld,
            ! $this->dealHasNotStarted() => "Cette Face a déjà confirmé son passage\u{00A0}: sa place ne peut plus être libérée.",
            $this->hasOpenDispute() => "Un litige est ouvert sur cette place\u{00A0}: elle ne peut pas être libérée avant sa fin.",
            $startsOn !== null && Mission::businessToday() >= $startsOn => self::RELEASE_PERIOD_STARTED,
            default => null,
        };
    }

    private function hasOpenDispute(): bool
    {
        return $this->ugcDisputes->contains(fn (UgcDispute $dispute): bool => $dispute->status === UgcDisputeStatus::Open);
    }

    /**
     * Le deal de cette place UGC n'a pas commencé : aucun produit n'est parti, ou la Face d'une prestation
     * n'est pas encore venue (#335). Autre question que canBeReleasedByProducer, relue sous verrou par
     * MissionPaymentService::unwindUgcCandidatureSlot. En requête : scopeDealNotStarted.
     */
    public function dealHasNotStarted(): bool
    {
        return $this->shipment === null || $this->shipment->tunnel_status === UgcTunnelStatus::AwaitingVisit;
    }

    /**
     * Même question que dealHasNotStarted, en requête.
     *
     * @param  Builder<Candidature>  $query
     */
    public function scopeDealNotStarted(Builder $query): Builder
    {
        return $query->whereDoesntHave('shipment', fn (Builder $s) => $s
            ->where('tunnel_status', '!=', UgcTunnelStatus::AwaitingVisit->value));
    }

    /**
     * La Face de cette place lit-elle l'adresse exacte de la prestation (#335) ? Une fois sa place confirmée, et
     * tant qu'elle n'est pas close. Seule règle pour une Face : retenue, elle lit la ville et le quartier
     * (`lieu`). Lit `mission` : la charger d'avance dans une liste.
     */
    public function revealsPrestationAddress(): bool
    {
        return in_array($this->status, [CandidatureStatus::Confirmed, CandidatureStatus::Completed], true)
            && $this->mission?->isPrestation() === true;
    }

    /**
     * Ce que la Face doit savoir avant de renoncer à sa place prestation (#335) : dernier jour sans sanction,
     * inclus, et s'il est encore temps. Null pour un produit, une place close, un passage confirmé ou un litige
     * ouvert. Lit `mission`, `shipment` et `ugcDisputes` : les charger d'avance dans une liste.
     *
     * @return array{until: string, without_penalty: bool}|null
     */
    public function renounceTerms(): ?array
    {
        $lastDay = in_array($this->status, [CandidatureStatus::Accepted, CandidatureStatus::Confirmed], true)
            ? $this->mission?->lastRenounceDay()
            : null;

        if ($lastDay === null || ! $this->dealHasNotStarted() || $this->hasOpenDispute()) {
            return null;
        }

        return ['until' => $lastDay->toDateString(), 'without_penalty' => $this->mission->canStillBeRenounced()];
    }

    /**
     * Le règlement de la place permet-il d'envoyer et de valider les vidéos UGC ?
     *
     * Produit seul : commission de publication payée. UGC payant : séquestre bloqué, ou déjà rendu
     * au Producteur par la suspension de CE deal, que la Face peut finir en retard sans être payée
     * (comme un booking). La suspension compte même levée : une vidéo envoyée avant la levée
     * automatique reste à valider après. Un séquestre rendu pour une autre raison ne suffit pas.
     */
    public function ugcPaymentAllowsVideos(): bool
    {
        if ($this->mission?->type_compensation !== CompensationType::Hybrid) {
            return $this->mission?->commission_paid_at !== null;
        }

        return match ($this->paymentEntry?->escrow_status) {
            EscrowStatus::Locked => true,
            EscrowStatus::Refunded => UgcSuspension::query()
                ->whereIn('shipment_id', $this->shipment()->select('id'))
                ->exists(),
            default => false,
        };
    }

    /**
     * Get the UGC video deliverables uploaded for this engaged candidature (tunnel étape 5).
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

    /** Valeur d'affichage Face d'une candidature `pending` dont la mission n'accepte plus de candidatures. */
    public const DISPLAY_STATUS_MISSION_CLOSED = 'mission_closed';

    /** Valeur d'affichage Face d'une candidature `pending` dont la mission est en attente de paiement de la sélection (lot B2). */
    public const DISPLAY_STATUS_SELECTION_PAYMENT_PENDING = 'selection_payment_pending';

    /**
     * Statut EFFECTIF à afficher à la Face (le statut stocké n'est jamais modifié :
     * une réouverture de la mission doit rester possible). Une candidature `pending`
     * dont la mission n'est plus publiée (clôturée, en validation de présences,
     * terminée) est « mission_closed ». Le dépassement de date_limite_candidature
     * n'y suffit PAS : le Producteur peut encore accepter après cette date.
     * Mission `pending_payment` : « selection_payment_pending » pour TOUTES les candidatures
     * pending (sélectionnées ou non — l'appartenance à la sélection ne doit pas fuiter).
     */
    public function displayStatus(): string
    {
        if ($this->status === CandidatureStatus::Pending && $this->mission->status === MissionStatus::PendingPayment) {
            return self::DISPLAY_STATUS_SELECTION_PAYMENT_PENDING;
        }

        if ($this->status === CandidatureStatus::Pending && $this->mission->status !== MissionStatus::Published) {
            return self::DISPLAY_STATUS_MISSION_CLOSED;
        }

        return $this->status->value;
    }

    public function displayStatusLabel(): string
    {
        // Lot B6 : expirée sans avoir jamais été retenue = le Producer n'a pas répondu à temps
        // (une place retenue puis non confirmée, lot B3, porte un accepted_at).
        if ($this->status === CandidatureStatus::Expired && $this->accepted_at === null) {
            return 'Sans réponse du producteur';
        }

        return match ($this->displayStatus()) {
            self::DISPLAY_STATUS_MISSION_CLOSED => 'Mission clôturée',
            self::DISPLAY_STATUS_SELECTION_PAYMENT_PENDING => 'Sélection en cours de paiement',
            default => $this->status->label(),
        };
    }

    /**
     * Date limite de reconfirmation d'une candidature UGC acceptée
     * (accepted_at + ugc.reconfirm_window_hours) — source unique de la règle,
     * ancre du cron ugc:expire-unreconfirmed-candidatures. Null sinon.
     */
    public function reconfirmDeadline(): ?CarbonInterface
    {
        if ($this->status !== CandidatureStatus::Accepted || $this->accepted_at === null) {
            return null;
        }

        return $this->accepted_at->copy()->addHours((int) config('ugc.reconfirm_window_hours', 48));
    }

    /**
     * Échéance de confirmation d'une Face sélectionnée sur une mission cash (lot B3) :
     * min(accepted_at + 48 h, début du jour de tournage dans le fuseau métier).
     * Source unique de la règle (crons de relance/expiration, API, emails). Null hors
     * mission standard, hors statut Accepted ou sans ancrage `accepted_at`.
     */
    public function confirmationDeadline(): ?CarbonInterface
    {
        if ($this->status !== CandidatureStatus::Accepted || $this->accepted_at === null) {
            return null;
        }

        $mission = $this->mission;

        if ($mission === null || $mission->type_mission === MissionType::Ugc) {
            return null;
        }

        $deadline = $this->accepted_at->copy()->addHours(MissionPaymentService::FACE_CONFIRMATION_WINDOW_HOURS);

        if ($mission->date_tournage !== null) {
            $shootingStart = Carbon::parse(
                $mission->date_tournage->toDateString(),
                (string) config('app.business_timezone'),
            )->startOfDay();

            if ($shootingStart->lessThan($deadline)) {
                $deadline = $shootingStart;
            }
        }

        // Plancher : une sélection payée la veille ou le jour du tournage laisse quand même
        // à la Face un délai réel pour confirmer (sinon expiration/remboursement immédiats).
        $floor = $this->accepted_at->copy()->addHours(MissionPaymentService::FACE_CONFIRMATION_MIN_HOURS);

        return $deadline->lessThan($floor) ? $floor : $deadline;
    }

    /**
     * Absence mission contestable par la Face, depuis l'entrée d'escrow préchargée
     * (`paymentEntry`). Null hors fenêtre / hors absence.
     *
     * @return array{state: string, deadline: string|null, can_contest: bool}|null
     */
    public function attendanceDispute(): ?array
    {
        $entry = $this->paymentEntry;

        if ($entry === null || $entry->escrow_status !== EscrowStatus::Locked) {
            return null;
        }

        $deadline = $entry->contestDeadline();

        if ($entry->attendance_status === AttendanceStatus::Disputed) {
            return [
                'state' => 'contested',
                'deadline' => $deadline?->toIso8601String(),
                'can_contest' => false,
            ];
        }

        if ($entry->attendance_status === AttendanceStatus::Absent && $deadline?->isFuture()) {
            return [
                'state' => 'contestable',
                'deadline' => $deadline->toIso8601String(),
                'can_contest' => true,
            ];
        }

        return null;
    }

    /**
     * Filtre « À traiter » de « Mes candidatures » (lot D7) : candidatures où la Face doit agir
     * maintenant, c'est-à-dire sélectionnées (Accepted) avec un délai encore ouvert :
     *  - reconfirmation UGC : accepted_at + ugc.reconfirm_window_hours (reconfirmDeadline) ;
     *  - participation à confirmer, mission standard : confirmationDeadline() = max(min(accepted_at + 48 h,
     *    début du tournage) ;
     *  - vidéo UGC à envoyer (scopeAwaitingFaceVideo), candidature déjà confirmée.
     *
     * @param  Builder<Candidature>  $query
     */
    public function scopeToProcess(Builder $query): Builder
    {
        return $query->where(fn (Builder $root) => $root
            ->where(fn (Builder $b) => $b->toProcessSelection())
            ->orWhere(fn (Builder $b) => $b->awaitingFaceVideo())
            ->orWhere(fn (Builder $b) => $b->awaitingFaceVisit()));
    }

    /**
     * Places prestation dont la Face peut confirmer son passage aujourd'hui (#341) : mêmes gardes que
     * UgcShipmentService::confirmVisit, du premier au dernier jour de la période, au Bénin.
     *
     * @param  Builder<Candidature>  $query
     */
    public function scopeAwaitingFaceVisit(Builder $query): Builder
    {
        $today = Mission::businessToday();

        return $query->where('status', CandidatureStatus::Confirmed->value)
            ->whereHas('mission', fn (Builder $m) => $m->scopes('offersPrestation')
                ->where('validity_starts_on', '<=', $today)
                ->where('validity_ends_on', '>=', $today)
                ->whereNull('commission_refund_requested_at')
                ->whereNull('commission_refunded_at'))
            ->whereHas('shipment', fn (Builder $s) => $s->where('tunnel_status', UgcTunnelStatus::AwaitingVisit->value))
            ->whereDoesntHave('ugcDisputes', fn (Builder $d) => $d->where('status', UgcDisputeStatus::Open->value));
    }

    /**
     * Sélection acceptée dont le délai de (re)confirmation est encore ouvert (voir scopeToProcess).
     *
     * @param  Builder<Candidature>  $query
     */
    public function scopeToProcessSelection(Builder $query): Builder
    {
        $now = now();
        $ugc = MissionType::Ugc->value;

        return $query->where('status', CandidatureStatus::Accepted->value)
            ->whereNotNull('accepted_at')
            ->where(function (Builder $cases) use ($now, $ugc): void {
                $cases
                    ->orWhere(fn (Builder $b) => $b
                        ->where('accepted_at', '>', $now->copy()->subHours((int) config('ugc.reconfirm_window_hours', 48)))
                        ->whereHas('mission', fn (Builder $m) => $m->where('type_mission', $ugc)))
                    // Plancher : toujours au moins 12 h pour confirmer, même si le tournage est imminent.
                    ->orWhere(fn (Builder $b) => $b
                        ->where('accepted_at', '>', $now->copy()->subHours(MissionPaymentService::FACE_CONFIRMATION_MIN_HOURS))
                        ->whereHas('mission', fn (Builder $m) => $m->where('type_mission', '!=', $ugc)))
                    // Sinon 48 h, tant que le jour de tournage n'est pas atteint.
                    ->orWhere(fn (Builder $b) => $b
                        ->where('accepted_at', '>', $now->copy()->subHours(MissionPaymentService::FACE_CONFIRMATION_WINDOW_HOURS))
                        ->whereHas('mission', fn (Builder $m) => $m
                            ->where('type_mission', '!=', $ugc)
                            ->where(fn (Builder $d) => $d
                                ->whereNull('date_tournage')
                                ->orWhereRaw(BusinessTimeSql::localInstant('date_tournage').' > ?', [$now]))));
            });
    }

    /**
     * Candidatures UGC engagées (Confirmed) où la Face a une vidéo à envoyer : même règle de tunnel que
     * Booking::awaitingFaceVideo (Unboxing après réception, Avis attendu). Source du compteur « livrables » et du filtre « À traiter ».
     *
     * @param  Builder<Candidature>  $query
     */
    public function scopeAwaitingFaceVideo(Builder $query): Builder
    {
        return $query->where('status', CandidatureStatus::Confirmed->value)
            // Garde de remboursement de UgcDeliverableService::guardCandidature : pas d'upload pendant / après un remboursement.
            ->whereHas('mission', fn (Builder $m) => $m->where('type_mission', MissionType::Ugc->value)
                ->whereNull('commission_refund_requested_at')
                ->whereNull('commission_refunded_at'))
            ->whereHas('shipment', fn (Builder $s) => Shipment::whereFaceVideoExpected($s));
    }

    /**
     * Place UGC dont le Producteur doit envoyer le produit : Face confirmée sans colis, paiement réglé
     * (payante = séquestre bloqué de cette place, produit seul = commission payée), commission non remboursée.
     * Jamais une prestation : rien n'est expédié (#335).
     *
     * @param  Builder<Candidature>  $query
     */
    public function scopeAwaitingProducerShipment(Builder $query): Builder
    {
        $hybrid = CompensationType::Hybrid->value;

        return $query->where('status', CandidatureStatus::Confirmed->value)
            ->whereDoesntHave('shipment')
            ->whereHas('mission', fn (Builder $m) => $m->where('type_mission', MissionType::Ugc->value)
                ->where('ugc_nature', '!=', UgcNature::Prestation->value)
                ->whereNull('commission_refund_requested_at')
                ->whereNull('commission_refunded_at'))
            ->where(fn (Builder $paid) => $paid
                ->where(fn (Builder $place) => $place
                    ->whereHas('mission', fn (Builder $m) => $m->where('type_compensation', $hybrid))
                    ->whereHas('paymentEntry', fn (Builder $e) => $e->where('escrow_status', EscrowStatus::Locked->value)))
                ->orWhereHas('mission', fn (Builder $m) => $m
                    ->where(fn (Builder $t) => $t->whereNull('type_compensation')->orWhere('type_compensation', '!=', $hybrid))
                    ->whereNotNull('commission_paid_at')));
    }

    /**
     * Check if this candidature has an active conversation.
     */
    public function hasConversation(): bool
    {
        return $this->conversation()->exists();
    }

    /**
     * Check if chat can be accessed for this candidature.
     *
     * Chat is unlocked when candidature is accepted or beyond.
     */
    public function canAccessChat(): bool
    {
        return $this->status->allowsChatAccess();
    }

    /**
     * Get the conversation or fail with 404.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
     */
    public function getConversationOrFail(): Conversation
    {
        /** @var Conversation|null $conversation */
        $conversation = $this->conversation;

        if (! $conversation) {
            abort(404, 'Aucune conversation pour cette candidature');
        }

        return $conversation;
    }

    /**
     * Candidatures qui empêchent la date limite de rendre la commission de publication d'une mission UGC.
     *
     * Produit : une Face engagée, ou qui a confirmé (quelle que soit la suite : place libérée, annulée), ou
     * une place close par litige. Son produit a été expédié et reçu : la candidature est annulée, mais la
     * mission n'est pas pour autant « terminée sans participant ».
     *
     * Prestation (#339) : une place encore vivante (un litige ouvert la laisse vivante), ou une commission
     * acquise. Une place confirmée puis renoncée, libérée ou close pour absence n'empêche plus rien.
     *
     * @param  Builder<Candidature>  $query
     */
    public function scopeConsumingUgcCommission(Builder $query): Builder
    {
        return $query->where(fn (Builder $any) => $any
            ->whereIn('status', CandidatureStatus::engaged())
            ->orWhere(fn (Builder $earned) => $earned->scopes('earningUgcCommission')));
    }

    /**
     * Candidatures qui font gagner à WeAct la commission de publication, quoi qu'il arrive ensuite.
     * Produit : une Face a confirmé sa place. Prestation (#339) : une Face est venue, ou n'a pas pu venir par la
     * faute du Producteur (prestation non assurée tranchée pour elle).
     *
     * @param  Builder<Candidature>  $query
     */
    public function scopeEarningUgcCommission(Builder $query): Builder
    {
        return $query->where(fn (Builder $any) => $any
            ->where(fn (Builder $product) => $product
                ->whereDoesntHave('mission', fn (Builder $mission) => $mission->scopes('offersPrestation'))
                ->scopes('confirmedByUgcFace'))
            ->orWhere(fn (Builder $prestation) => $prestation
                ->whereHas('mission', fn (Builder $mission) => $mission->scopes('offersPrestation'))
                ->where(fn (Builder $earned) => $earned
                    ->scopes('visitedByUgcFace')
                    ->orWhereHas('ugcDisputes', fn (Builder $dispute) => $dispute
                        ->where('type', UgcDisputeType::PrestationNotProvided->value)
                        ->where('status', UgcDisputeStatus::Resolved->value)
                        ->where('outcome', DisputeResolutionOutcome::FavorFace->value)))));
    }

    /**
     * Places prestation dont la Face est venue : passage confirmé, sauf fausse confirmation tranchée pour
     * le Producteur. Seule règle de « une Face est venue » (#339).
     *
     * @param  Builder<Candidature>  $query
     */
    public function scopeVisitedByUgcFace(Builder $query): Builder
    {
        return $query
            ->whereHas('shipment', fn (Builder $shipment) => $shipment->whereNotNull('recu_le'))
            ->whereDoesntHave('ugcDisputes', fn (Builder $dispute) => $dispute
                ->where('type', UgcDisputeType::FalseVisitConfirmation->value)
                ->where('status', UgcDisputeStatus::Resolved->value)
                ->where('outcome', DisputeResolutionOutcome::FavorProducer->value));
    }

    /**
     * Candidatures UGC qu'une Face a confirmées un jour. Mission produit : la commission de publication est
     * acquise ; mission prestation, pas encore (scopeEarningUgcCommission).
     *
     * @param  Builder<Candidature>  $query
     */
    public function scopeConfirmedByUgcFace(Builder $query): Builder
    {
        return $query->where(fn (Builder $any) => $any
            ->whereNotNull('confirmed_at')
            ->orWhereIn('status', [
                CandidatureStatus::Confirmed->value,
                CandidatureStatus::InProgress->value,
                CandidatureStatus::Completed->value,
            ])
            ->orWhereHas('shipment', fn (Builder $shipment) => $shipment
                ->where('tunnel_status', UgcTunnelStatus::ClosedByDispute->value)));
    }

    /**
     * Scope a query to only include pending candidatures.
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', CandidatureStatus::Pending);
    }

    /**
     * Scope a query to only include accepted candidatures.
     */
    public function scopeAccepted(Builder $query): Builder
    {
        return $query->where('status', CandidatureStatus::Accepted);
    }

    /**
     * Scope a query to only include confirmed candidatures.
     */
    public function scopeConfirmed(Builder $query): Builder
    {
        return $query->where('status', CandidatureStatus::Confirmed);
    }

    /**
     * Scope a query to only include in-progress candidatures.
     */
    public function scopeInProgress(Builder $query): Builder
    {
        return $query->where('status', CandidatureStatus::InProgress);
    }

    /**
     * Scope a query to only include completed candidatures.
     */
    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', CandidatureStatus::Completed);
    }

    /**
     * Scope a query to only include rejected candidatures.
     */
    public function scopeRejected(Builder $query): Builder
    {
        return $query->where('status', CandidatureStatus::Rejected);
    }

    /**
     * Get the ratings associated with this candidature.
     *
     * @return HasMany<Rating, $this>
     */
    public function ratings(): HasMany
    {
        return $this->hasMany(Rating::class);
    }

    /**
     * Check if this candidature can be rated.
     *
     * Delegates to CandidatureStatus::allowsRatings() which returns true
     * only when status is 'completed'.
     */
    public function canBeRated(): bool
    {
        return $this->status->allowsRatings();
    }

    /**
     * Notation de la mission vue par la Face (lot C8) : `can_rate` + `my_rating` du rater donné.
     *
     * Lit uniquement la relation `ratings` déjà chargée (jamais de lazy-load) : l'appelant la précharge,
     * idéalement contrainte au rater, pour rester sans N+1 en liste.
     *
     * @return array{can_rate: bool, my_rating: array{score: int, comment: ?string, created_at: ?string}|null}
     */
    public function raterRatingPayload(?int $raterId): array
    {
        $rating = $raterId === null
            ? null
            : $this->ratings->first(fn (Rating $r): bool => $r->rater_id === $raterId);

        return [
            'can_rate' => $rating === null && $this->canBeRated(),
            'my_rating' => $rating === null ? null : [
                'score' => (int) $rating->score,
                'comment' => $rating->comment,
                'created_at' => $rating->created_at?->toIso8601String(),
            ],
        ];
    }

    /**
     * Check if a user has already rated in this candidature context.
     */
    public function hasRatingFrom(User $user): bool
    {
        return $this->ratings()->where('rater_id', $user->id)->exists();
    }
}
