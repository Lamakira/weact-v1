<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionType;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcNature;
use App\Enums\UgcRefundReason;
use App\Enums\UgcSuspensionAppealStatus;
use App\Enums\UgcSuspensionReason;
use App\Enums\UgcTunnelStatus;
use App\Enums\WalletCreditMotif;
use App\Events\FaceUgcReactivated;
use App\Events\FaceUgcSuspended;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\Shipment;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Services\Account\DeletedAccountCleanup;
use App\Services\CandidatureWithdrawal;
use App\Services\EscrowService;
use App\Services\MissionPaymentService;
use App\Services\WalletService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Suspension douce UGC (épic 5, story 5.1) : à progress >= 1.0 sans livrable
 * validé, suspend la Face, gèle l'accès UGC + premium (via isUgcSuspended) sans
 * bloquer le login, rembourse l'escrow au Producteur (booking hybride seulement,
 * D-5.0.a/c), passe le shipment en `Suspended` et notifie les deux parties.
 *
 * Appelé en boucle depuis le cron ProcessUgcDeadlinesCommand : NO-THROW (un throw
 * planterait le tick et bloquerait les shipments suivants — cf. posture
 * UgcRefundService). Le mouvement d'argent + la ligne ugc_suspensions + le flip
 * du tunnel se font dans une SEULE transaction (atomicité) ; l'event est dispatché
 * APRÈS commit (un rollback tardif ne doit pas avoir notifié).
 */
class UgcSuspensionService
{
    use ResolvesUgcOwnerRecipients;

    public function __construct(
        private readonly EscrowService $escrow,
        private readonly WalletService $wallet,
        private readonly MissionPaymentService $missionPaymentService,
        private readonly CandidatureWithdrawal $withdrawal,
        private readonly UgcDeadlineService $deadlines,
        private readonly UgcRefundService $refunds,
        private readonly DeletedAccountCleanup $deletedAccounts,
    ) {}

    public function suspendForOverdueShipment(Shipment $shipment): void
    {
        try {
            $dispatch = null;

            DB::transaction(function () use ($shipment, &$dispatch): void {
                $dispatch = $this->suspendLocked($shipment);
            });

            // Après commit : un rollback tardif ne doit pas avoir déjà notifié.
            if ($dispatch !== null) {
                FaceUgcSuspended::dispatch(
                    $dispatch['shipment'],
                    $dispatch['reason'],
                    $dispatch['faceNewlySuspended'],
                    $dispatch['moneyReturned'],
                );

                // Après commit, hors transaction : le retrait des candidatures en attente n'est pas
                // critique pour l'argent et son échec ne doit pas annuler la suspension ; le sweep
                // ugc:enforce-suspensions rattrape ce qui aurait échoué.
                if ($dispatch['faceNewlySuspended']) {
                    $this->withdrawPendingCandidatures($dispatch['faceId']);
                }
            }
        } catch (\Throwable $e) {
            Log::critical('UGC suspension: échec — réconciliation requise', [
                'shipment_id' => $shipment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Retire les candidatures UGC `pending` d'une Face suspendue (pending → Cancelled, comme le
     * retrait volontaire Face\CandidatureController::cancel : aucun motif ni horodatage dédié, un
     * `pending` ne retient aucune place) et prévient le Producteur de chaque mission par une
     * notification in-app NEUTRE (la suspension n'est jamais révélée). Pas d'e-mail.
     *
     * Une candidature portant une entrée de paiement hybride en cours (escrow Pending/Locked) est
     * laissée telle quelle (warning loggé) : la dénouer est un flux argent distinct. Idempotent,
     * no-throw par candidature. Retourne le nombre de candidatures retirées.
     */
    public function withdrawPendingCandidatures(int $faceId): int
    {
        $candidatures = Candidature::query()
            ->where('face_id', $faceId)
            ->where('status', CandidatureStatus::Pending->value)
            ->whereHas('mission', fn ($q) => $q->where('type_mission', MissionType::Ugc->value))
            ->with(['mission', 'paymentEntry'])
            ->get();

        $withdrawn = 0;
        $skipped = [];

        foreach ($candidatures as $candidature) {
            try {
                $entry = $candidature->paymentEntry;
                if ($entry !== null && in_array($entry->escrow_status, [EscrowStatus::Pending, EscrowStatus::Locked], true)) {
                    $skipped[] = $candidature->id;

                    continue;
                }

                if ($this->withdrawal->withdraw($candidature)) {
                    $withdrawn++;
                }
            } catch (\Throwable $e) {
                Log::warning('UGC suspension: retrait de candidature en attente échoué', [
                    'candidature_id' => $candidature->id,
                    'face_id' => $faceId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($skipped !== []) {
            Log::warning('UGC suspension: candidatures en attente conservées (paiement hybride en cours)', [
                'face_id' => $faceId,
                'candidature_ids' => $skipped,
            ]);
        }

        return $withdrawn;
    }

    /**
     * Suspension SOUS LOCK, DANS la transaction de l'appelant. Retourne le payload
     * de dispatch (à émettre APRÈS commit) ou null sur garde déterministe (owner
     * inconnu, Face introuvable, shipment sorti des états actifs entre le SELECT du
     * cron et le lock). NE catch PAS : une erreur transitoire (crédit wallet) remonte
     * pour que la transaction de l'appelant rollback — le tick suivant réessaiera.
     *
     * @return array{shipment: Shipment, reason: UgcSuspensionReason, faceNewlySuspended: bool, faceId: int, moneyReturned: bool}|null
     */
    private function suspendLocked(Shipment $shipment): ?array
    {
        $owner = $shipment->owner;

        // 1. Résoudre faces.id selon l'owner (piège 2.4).
        if ($owner instanceof Booking) {
            $faceId = (int) User::whereKey($owner->face_id)
                ->where('userable_type', Face::class)
                ->value('userable_id'); // booking.face_id = users.id → faces.id
        } elseif ($owner instanceof Candidature) {
            $faceId = (int) $owner->face_id; // déjà faces.id
        } else {
            return null;
        }

        if ($faceId <= 0) {
            return null;
        }

        // 2. Re-lock le shipment + re-check de l'état actif (sérialisation : suspendu /
        //    avancé entre le SELECT du cron et ce lock).
        /** @var Shipment $locked */
        $locked = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);
        if (! in_array($locked->tunnel_status, [UgcTunnelStatus::Received, UgcTunnelStatus::AvisPending], true)) {
            return null;
        }
        // Signalement « produit abîmé » ouvert entre le SELECT du cron et ce lock : délais arrêtés (#314).
        if ($locked->deadlinesArePaused()) {
            return null;
        }

        // Booking clos entre la sélection du cron et ce verrou (suppression du compte de la Face…) : le
        // deal est fini, rien à suspendre (#312). Relu sous verrou, après l'envoi : même ordre que la clôture.
        if ($owner instanceof Booking
            && Booking::query()->whereKey($owner->getKey())->lockForUpdate()->first(['id', 'status'])?->status !== BookingStatus::Accepted) {
            return null;
        }

        // 3. Motif dérivé de l'état actif. Le re-check (étape 2) narrow le type à
        //    Received|AvisPending → match exhaustif SANS default (PHPStan le confirme :
        //    un default ici serait une branche morte).
        $reason = match ($locked->tunnel_status) {
            UgcTunnelStatus::Received => UgcSuspensionReason::UnboxingDeadlineMissed,
            UgcTunnelStatus::AvisPending => UgcSuspensionReason::AvisDeadlineMissed,
        };

        // 4. Idempotence Face-level : une seule suspension active par Face (lock + garde).
        $existing = UgcSuspension::query()
            ->where('face_id', $faceId)
            ->whereNull('reactivated_at')
            ->lockForUpdate()
            ->first();

        // [5.3] Terminer en retard : si CE shipment EST le deal de la suspension active
        // (rouvert via resumeForLateCompletion), ne pas le re-suspendre — la deadline
        // dérivée est dans le passé (progress>=1.0) mais la Face régularise ; le dégel
        // viendra de la complétion (ReactivateFaceOnLateUgcCompletion), pas du cron.
        if ($existing !== null && $existing->shipment_id === $locked->id) {
            return null;
        }

        $faceNewlySuspended = $existing === null;

        if ($faceNewlySuspended) {
            UgcSuspension::create([
                'face_id' => $faceId,
                'shipment_id' => $locked->id,
                'reason' => $reason,
                'appeal_status' => UgcSuspensionAppealStatus::None,
                'suspended_at' => now(),
            ]);
        }

        // 5. Refund escrow (idempotent). Booking → EscrowService ; Candidature hybride →
        //    mission_payment_candidatures (ugc-8-4, D-8.4.i ; couvre aussi la deadline ratée via
        //    le cron ProcessUgcDeadlines → suspendForOverdueShipment). No-op produit-seul (pas d'entry).
        $moneyReturned = $owner instanceof Booking
            ? $this->escrow->refundUgcSuspensionToProducer($owner, $this->wallet)
            : $this->missionPaymentService->refundUgcCandidatureEscrow($owner, 'ugc_suspension');
        // Pas de sanction sans l'argent : un séquestre resté bloqué annule la suspension, reprise au passage suivant.
        if ($owner instanceof Candidature && $owner->mission !== null) {
            $this->missionPaymentService->assertUgcPlaceMoneyReturned($owner, $owner->mission, 'ugc_suspension', inFull: false);
        }

        // 6. Sort le shipment du filtre cron [Received, AvisPending] → idempotence (AC8).
        $locked->update(['tunnel_status' => UgcTunnelStatus::Suspended]);

        return [
            'shipment' => $locked,
            'reason' => $reason,
            'faceNewlySuspended' => $faceNewlySuspended,
            'faceId' => $faceId,
            'moneyReturned' => $moneyReturned,
        ];
    }

    /**
     * « Terminer en retard » (PO Q1) : rouvre le tunnel du deal suspendu
     * (Suspended → Received|AvisPending selon reason) pour ré-autoriser l'upload,
     * SANS dégeler (le dégel vient de la complétion — ReactivateFaceOnLateUgcCompletion).
     * Aucun argent ne bouge : sur un deal payant, la part de la Face est déjà rendue au Producteur
     * par la suspension, la Face finit sans être payée (booking et mission, même règle).
     * Refuse si la fenêtre J+7 est dépassée (config source unique 5.2) ou si le deal
     * n'est plus en état Suspended / introuvable.
     *
     * @return 'resumed'|'window_closed'|'deal_unavailable'|'already_resumed'|'no_active_suspension'
     */
    public function resumeForLateCompletion(UgcSuspension $suspension): string
    {
        return DB::transaction(function () use ($suspension): string {
            /** @var UgcSuspension|null $locked */
            $locked = UgcSuspension::query()->lockForUpdate()->find($suspension->getKey());
            if ($locked === null || $locked->reactivated_at !== null) {
                return 'no_active_suspension';
            }

            if (now()->greaterThan($locked->resumeDeadline())) {
                return 'window_closed';
            }

            // Prestation sans passage (#322) : le booking est clos avec la suspension, rien à terminer.
            if ($locked->shipment_id === null || $locked->reason === UgcSuspensionReason::VisitNotConfirmed) {
                return 'deal_unavailable';
            }

            /** @var Shipment|null $shipment */
            $shipment = Shipment::query()->lockForUpdate()->find($locked->shipment_id);
            if ($shipment === null) {
                return 'deal_unavailable';
            }
            // Deal clos par litige : état final, plus rien à terminer (et non « déjà repris »).
            if ($shipment->isClosedByDispute()) {
                return 'deal_unavailable';
            }
            if ($shipment->tunnel_status !== UgcTunnelStatus::Suspended) {
                return 'already_resumed';
            }

            // Deal sain (défensif : après suspension le booking reste Accepted UGC sans
            // flag refund — le refund suspension touche l'escrow, pas commission_refunded_at).
            $owner = $shipment->owner;
            if ($owner instanceof Booking) {
                if ($owner->type_contenu !== 'UGC' || $owner->status !== BookingStatus::Accepted
                    || $owner->commission_refund_requested_at !== null
                    || $owner->commission_refunded_at !== null) {
                    return 'deal_unavailable';
                }
            } elseif ($owner instanceof Candidature) {
                $mission = $owner->mission;
                if ($owner->status !== CandidatureStatus::Confirmed || $mission === null
                    || $mission->type_mission !== MissionType::Ugc
                    || ! $owner->ugcPaymentAllowsVideos()
                    || $mission->commission_refund_requested_at !== null
                    || $mission->commission_refunded_at !== null) {
                    return 'deal_unavailable';
                }
            } else {
                return 'deal_unavailable';
            }

            $shipment->update([
                'tunnel_status' => $locked->reason === UgcSuspensionReason::UnboxingDeadlineMissed
                    ? UgcTunnelStatus::Received
                    : UgcTunnelStatus::AvisPending,
            ]);

            return 'resumed';
        });
    }

    /**
     * Dégel (PO Q1/Q2) : lève la suspension (reactivated_at=now()) — source-agnostique
     * (complétion tardive / appel accepté / admin direct). Si un appel était Pending, le
     * marque Accepted. Idempotent (déjà réactivée → no-op, pas de 2ᵉ event). L'event
     * FaceUgcReactivated est dispatché APRÈS commit (calque suspendForOverdueShipment).
     */
    public function reactivate(UgcSuspension $suspension): void
    {
        DB::transaction(function () use ($suspension): void {
            /** @var UgcSuspension|null $locked */
            $locked = UgcSuspension::query()->lockForUpdate()->find($suspension->getKey());
            if ($locked === null || $locked->reactivated_at !== null) {
                return; // idempotent
            }

            $locked->update([
                'reactivated_at' => now(),
                'appeal_status' => $locked->appeal_status === UgcSuspensionAppealStatus::Pending
                    ? UgcSuspensionAppealStatus::Accepted
                    : $locked->appeal_status,
            ]);

            // [5.3 review] Dégel hors-complétion (admin direct / appel accepté) : si la Face
            // avait « repris » le deal (resumeForLateCompletion l'a rouvert en Received|AvisPending)
            // sans aller jusqu'à la complétion, le shipment est encore dans la fenêtre du cron
            // (deadline dérivée passée). Sans suspension active, la garde Option Z de suspendLocked
            // ne le protège plus → le prochain ugc:process-deadlines le re-suspendrait, annulant
            // cette réactivation. On clôture ce deal — financièrement mort (escrow déjà remboursé
            // à la suspension) — en le repassant Suspended. Le chemin complétion est intact : le
            // shipment y est déjà Completed (hors de cette condition).
            // Exception (PO 2026-12-17 pour une place de mission, 2026-12-21 pour un booking) : deal repris
            // dont la vidéo suivante est encore dans les temps → il continue, sinon il serait clos avant
            // son délai. S'il le rate ensuite, une nouvelle suspension suit la règle habituelle.
            if ($locked->shipment_id !== null) {
                /** @var Shipment|null $shipment */
                $shipment = Shipment::query()->lockForUpdate()->find($locked->shipment_id);
                if ($shipment !== null
                    && in_array($shipment->tunnel_status, [UgcTunnelStatus::Received, UgcTunnelStatus::AvisPending], true)
                    && ! $shipment->deadlinesArePaused()
                    && ($this->deadlines->progressFor($shipment) ?? 1.0) >= 1.0) {
                    $shipment->update(['tunnel_status' => UgcTunnelStatus::Suspended]);
                }
            }

            // Après le commit, y compris celui de l'appelant (AdminAccountWrite) : un essai annulé ne doit
            // pas avoir notifié.
            DB::afterCommit(fn () => FaceUgcReactivated::dispatch($locked));
        });
    }

    /**
     * Places de mission UGC dont le deal est resté suspendu, sans litige ouvert. La fenêtre de reprise
     * se lit place par place, dans releaseAbandonedPlace.
     *
     * @return Collection<int, Shipment>
     */
    public function suspendedPlaceShipments(): Collection
    {
        return Shipment::query()
            ->where('tunnel_status', UgcTunnelStatus::Suspended->value)
            ->whereHasMorph('owner', [Candidature::class], fn ($place) => $place
                ->whereIn('status', Mission::UGC_ACTIVE_CANDIDATURE_STATUSES)
                ->whereHas('mission', fn ($mission) => $mission->where('type_mission', MissionType::Ugc->value))
                ->whereDoesntHave('ugcDisputes', fn ($dispute) => $dispute->where('status', UgcDisputeStatus::Open->value)))
            ->get();
    }

    /**
     * Libère la place d'une Face suspendue qui n'a pas repris son deal dans sa fenêtre (décision PO
     * 2026-12-17). Aucun argent ne bouge : la suspension a déjà rendu le séquestre, et la commission de
     * publication reste acquise. Règle relue sous les verrous envoi, litige, puis candidature et mission :
     * une reprise ou un litige arrivés entre-temps gagnent.
     *
     * @return bool la place vient d'être libérée
     */
    public function releaseAbandonedPlace(Shipment $shipment): bool
    {
        $released = DB::transaction(function () use ($shipment): ?Candidature {
            /** @var Shipment|null $locked */
            $locked = Shipment::query()->lockForUpdate()->find($shipment->getKey());
            $place = $locked?->owner;
            if ($locked === null || $locked->tunnel_status !== UgcTunnelStatus::Suspended || ! $place instanceof Candidature) {
                return null;
            }
            if ($place->ugcDisputes()->open()->lockForUpdate()->exists() || ! UgcSuspension::resumeWindowPassed($locked, (int) $place->face_id)) {
                return null;
            }

            $escrow = $place->paymentEntry?->escrow_status;
            if ($escrow !== null && $escrow !== EscrowStatus::Refunded) {
                Log::warning('UGC suspension: place abandonnée non libérée, son argent n\'est pas rendu', [
                    'candidature_id' => $place->id,
                    'escrow_status' => $escrow->value,
                ]);

                return null;
            }

            return $this->missionPaymentService->unwindUgcCandidatureSlot($place, 'late_completion_window_passed') ? $place : null;
        }, 3);

        if ($released === null) {
            return false;
        }

        $this->tellProducerPlaceIsFree($released);

        return true;
    }

    /**
     * Bookings UGC dont le deal est resté suspendu, commission payée et pas encore rendue, sans litige
     * ouvert. La sélection part de l'envoi, pas des suspensions actives : celle du deal peut être levée
     * depuis longtemps. La fenêtre de reprise se lit booking par booking, dans closeAbandonedBooking.
     *
     * @return Collection<int, Shipment>
     */
    public function suspendedBookingShipments(): Collection
    {
        return Shipment::query()
            ->where('tunnel_status', UgcTunnelStatus::Suspended->value)
            ->whereHasMorph('owner', [Booking::class], fn ($booking) => $booking
                ->whereRaw("BINARY type_contenu = 'UGC'")
                ->where('status', BookingStatus::Accepted->value)
                ->whereNotNull('commission_paid_at')
                ->whereNull('commission_refunded_at')
                ->whereDoesntHave('ugcDisputes', fn ($dispute) => $dispute->where('status', UgcDisputeStatus::Open->value)))
            ->get();
    }

    /**
     * Clôt le booking d'une Face suspendue qui n'a pas repris son deal dans sa fenêtre (décision PO
     * 2026-12-17, fenêtre confirmée le 2026-12-18) : la commission est rendue au Producteur, même
     * produit déjà envoyé (UgcRefundService::closeBookingOfGoneFace). Règle relue sous les verrous envoi,
     * litige, puis booking : une reprise ou un litige arrivés entre-temps gagnent.
     *
     * @return bool le booking vient d'être clos
     */
    public function closeAbandonedBooking(Shipment $shipment): bool
    {
        return DB::transaction(function () use ($shipment): bool {
            $booking = $shipment->owner;
            if (! $booking instanceof Booking) {
                return false;
            }

            $locked = $this->refunds->lockBookingOfGoneFace(
                $booking,
                fn (?Shipment $s): bool => $s?->tunnel_status === UgcTunnelStatus::Suspended,
            );
            if ($locked === null || $locked['shipment'] === null || ! UgcSuspension::resumeWindowPassed($locked['shipment'], $locked['face_id'])) {
                return false;
            }

            return $this->refunds->closeBookingOfGoneFace($locked['booking'], UgcRefundReason::FaceSuspendedWithoutResume) > 0;
        }, 3);
    }

    /**
     * Prestations en attente de passage dont la période de validité est finie depuis 48 h, sans litige ouvert :
     * bookings dont la commission est payée et pas rendue (#322), places de mission confirmées (#338). Une place
     * renoncée, libérée ou jamais confirmée n'y est pas, même si son envoi est resté en attente. La période finit
     * à minuit au Bénin au soir de son dernier jour : 48 h plus tard, c'est minuit trois jours après ce jour, d'où
     * la comparaison au jour métier. L'instant exact se relit sous verrou dans closeNoShowPrestation.
     *
     * @return Collection<int, Shipment>
     */
    public function noShowPrestationShipments(): Collection
    {
        $lastDayClosedBy = (string) Carbon::createFromFormat('!Y-m-d', Mission::businessToday())
            ?->subDays(1 + intdiv(Booking::PRESTATION_NO_SHOW_GRACE_HOURS, 24))
            ->toDateString();
        $withoutOpenDispute = fn ($dispute) => $dispute->where('status', UgcDisputeStatus::Open->value);

        return Shipment::query()
            ->where('tunnel_status', UgcTunnelStatus::AwaitingVisit->value)
            ->whereNull('recu_le')
            ->where(fn ($owner) => $owner
                ->whereHasMorph('owner', [Booking::class], fn ($booking) => $booking
                    ->whereRaw("BINARY type_contenu = 'UGC'")
                    ->where('ugc_nature', UgcNature::Prestation->value)
                    ->where('status', BookingStatus::Accepted->value)
                    ->whereNotNull('commission_paid_at')
                    ->whereNull('commission_refunded_at')
                    ->whereDate('validity_ends_on', '<=', $lastDayClosedBy)
                    ->whereDoesntHave('ugcDisputes', $withoutOpenDispute))
                ->orWhereHasMorph('owner', [Candidature::class], fn ($place) => $place
                    ->where('status', CandidatureStatus::Confirmed->value)
                    ->whereHas('mission', fn ($mission) => $mission
                        ->scopes('offersPrestation')
                        ->whereDate('validity_ends_on', '<=', $lastDayClosedBy))
                    ->whereDoesntHave('ugcDisputes', $withoutOpenDispute)))
            ->get();
    }

    /**
     * La Face d'un booking prestation n'est pas venue (#322) : 48 h après la fin de la période de validité,
     * sans confirmation de passage ni litige ouvert, elle est suspendue (même durée, même levée automatique
     * que les autres suspensions), puis le booking est clos et l'argent rendu au Producteur
     * (UgcRefundService::closeBookingOfGoneFace : séquestre encore bloqué et commission). Règle relue sous les
     * verrous envoi, litige, puis booking : une confirmation de passage ou un litige arrivés entre-temps
     * gagnent. La suspension est posée avant la clôture, dans la même transaction : une fois le booking clos,
     * plus rien ne le désigne comme un deal en cours. Une place de mission suit closeNoShowPlace.
     *
     * @return bool le booking ou la place vient d'être clos
     */
    public function closeNoShowPrestation(Shipment $shipment): bool
    {
        if ($shipment->owner instanceof Candidature) {
            return $this->closeNoShowPlace($shipment, $shipment->owner);
        }

        $done = DB::transaction(function () use ($shipment): ?array {
            $booking = $shipment->owner;
            if (! $booking instanceof Booking) {
                return null;
            }

            $lockedDeal = $this->refunds->lockBookingOfGoneFace(
                $booking,
                fn (?Shipment $s): bool => $s?->tunnel_status === UgcTunnelStatus::AwaitingVisit && $s->recu_le === null,
            );
            $locked = $lockedDeal['shipment'] ?? null;
            $lockedBooking = $lockedDeal['booking'] ?? null;
            $closesAt = $lockedBooking?->noShowClosesAt();
            // Gardes de closeBookingOfGoneFace lues avant de suspendre : jamais de suspension sans clôture.
            if ($locked === null || $lockedBooking === null || ! $lockedBooking->isPrestation()
                || ! $this->refunds->goneFaceClosureApplies($lockedBooking)
                || $closesAt === null || now()->lessThan($closesAt)) {
                return null;
            }

            $faceId = $lockedDeal['face_id'];

            $faceNewlySuspended = $this->suspendForMissedVisit($faceId, $locked);

            if ($this->refunds->closeBookingOfGoneFace($lockedBooking, UgcRefundReason::FaceDidNotShowUp) <= 0) {
                // Inatteignable (gardes relues ci-dessus) : annule la suspension plutôt que de la laisser seule.
                throw new \RuntimeException("Booking prestation {$lockedBooking->id} non clos : suspension annulée.");
            }

            return ['shipment' => $locked, 'faceNewlySuspended' => $faceNewlySuspended, 'faceId' => $faceId];
        }, 3);

        if ($done === null) {
            return false;
        }

        // Après commit : la Face apprend pourquoi elle est suspendue ; le Producteur l'est par le crédit.
        FaceUgcSuspended::dispatch($done['shipment'], UgcSuspensionReason::VisitNotConfirmed, $done['faceNewlySuspended']);
        if ($done['faceNewlySuspended']) {
            $this->withdrawPendingCandidatures($done['faceId']);
        }

        return true;
    }

    /**
     * La Face d'une place de mission prestation n'est pas venue (#338) : même instant et même suspension qu'un
     * booking, puis la place est close. En mission payante, tout ce que le Producteur a payé pour elle lui est
     * rendu, part de WeAct comprise ; prestation seule, aucun argent ne bouge (la commission de publication
     * dépend de toute la mission). L'envoi reste « en attente de passage ». Règle relue sous les verrous envoi,
     * litige, puis candidature : un passage confirmé ou un litige arrivés entre-temps gagnent.
     *
     * Compte de la Face ou du Producteur supprimé : jamais une absence, la place est libérée sans sanction.
     *
     * @return bool la place vient d'être close
     */
    private function closeNoShowPlace(Shipment $shipment, Candidature $place): bool
    {
        $done = DB::transaction(function () use ($shipment, $place): ?array {
            /** @var Shipment|null $locked */
            $locked = Shipment::query()->lockForUpdate()->find($shipment->getKey());
            if ($locked?->tunnel_status !== UgcTunnelStatus::AwaitingVisit
                || $locked->recu_le !== null
                || $place->ugcDisputes()->open()->lockForUpdate()->exists()) {
                return null;
            }

            /** @var Candidature|null $lockedPlace */
            $lockedPlace = Candidature::query()->lockForUpdate()->find($place->getKey());
            $mission = $lockedPlace?->mission;
            $closesAt = $mission?->isPrestation() === true ? $mission->noShowClosesAt() : null;
            if ($lockedPlace?->status !== CandidatureStatus::Confirmed || $closesAt === null || now()->lessThan($closesAt)) {
                return null;
            }

            // Verrouillant : une suppression en cours est attendue. Avant le verrou de la mission, comme elle.
            if (User::isDeletedProfile(Producer::class, $mission->producer_id, lock: true)
                || User::isDeletedProfile(Face::class, $lockedPlace->face_id, lock: true)) {
                return ['orphan' => $lockedPlace];
            }

            $faceNewlySuspended = $this->suspendForMissedVisit($lockedPlace->face_id, $locked);
            $returned = $this->missionPaymentService->closeUgcCandidatureSlot(
                $lockedPlace,
                UgcSuspensionReason::VisitNotConfirmed->value,
                fullRefundMotif: WalletCreditMotif::UgcFaceDidNotCome,
                notify: false,
            );
            if ($returned === null) {
                // Inatteignable (statut relu ci-dessus) : annule la suspension plutôt que de la laisser seule.
                throw new \RuntimeException("Place prestation {$lockedPlace->id} non close : suspension annulée.");
            }

            return ['shipment' => $locked, 'faceNewlySuspended' => $faceNewlySuspended, 'faceId' => $lockedPlace->face_id, 'returned' => $returned];
        }, 3);

        if ($done === null) {
            return false;
        }
        if (isset($done['orphan'])) {
            return $this->deletedAccounts->freeWaitingPlace($done['orphan']);
        }

        FaceUgcSuspended::dispatch($done['shipment'], UgcSuspensionReason::VisitNotConfirmed, $done['faceNewlySuspended'], $done['returned'] > 0, $done['returned']);
        if ($done['faceNewlySuspended']) {
            $this->withdrawPendingCandidatures($done['faceId']);
        }

        return true;
    }

    /**
     * Suspend une Face qui n'est pas venue, dans la transaction de l'appelant. Une seule suspension active par
     * Face : une Face déjà suspendue ailleurs ne l'est pas deux fois.
     *
     * @return bool la Face vient d'être suspendue
     */
    private function suspendForMissedVisit(int $faceId, Shipment $locked): bool
    {
        if ($faceId <= 0
            || UgcSuspension::query()->where('face_id', $faceId)->whereNull('reactivated_at')->lockForUpdate()->exists()) {
            return false;
        }

        UgcSuspension::create([
            'face_id' => $faceId,
            'shipment_id' => $locked->id,
            'reason' => UgcSuspensionReason::VisitNotConfirmed,
            'appeal_status' => UgcSuspensionAppealStatus::None,
            'suspended_at' => now(),
        ]);

        return true;
    }

    /** La dernière suspension de la Face s'est finie par la libération de sa place de mission. */
    public function lostItsPlace(Face $face): bool
    {
        $shipment = UgcSuspension::query()->where('face_id', $face->id)->latest('suspended_at')->first()?->shipment;

        return $shipment?->tunnel_status === UgcTunnelStatus::Suspended
            && $shipment->owner instanceof Candidature
            && $shipment->owner->status === CandidatureStatus::Cancelled;
    }

    /** Message NEUTRE : le Producteur n'apprend jamais que la Face est suspendue (décision PO 2026-11-12). */
    private function tellProducerPlaceIsFree(Candidature $place): void
    {
        try {
            $mission = Mission::query()->find($place->mission_id); // relue : la libération a pu la rouvrir
            $producerUser = $this->producerUserFor($place);
            if ($mission === null || $producerUser === null) {
                return;
            }

            $until = $mission->freePlaceOpenUntil()?->locale('fr')->translatedFormat('j F Y');
            Notification::create([
                'user_id' => $producerUser->id,
                'type' => 'candidature_withdrawn_unavailable',
                'data' => [
                    'message' => "{$this->faceSubjectFor($place)} n'a pas terminé ses vidéos pour la mission « {$mission->titre} ». Sa place est libérée"
                        .($until === null ? '.' : " et rouverte aux candidatures jusqu'au {$until}."),
                    'mission_id' => $mission->id,
                    'candidature_id' => $place->id,
                    'url' => "/producer/missions/{$mission->uuid}?tab=candidatures",
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('UGC suspension: Producteur non prévenu de la place libérée', [
                'candidature_id' => $place->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Cycle d'appel — la Face ouvre un appel : None → Pending (revue admin). */
    public function openAppeal(UgcSuspension $suspension): string
    {
        return DB::transaction(function () use ($suspension): string {
            /** @var UgcSuspension|null $locked */
            $locked = UgcSuspension::query()->lockForUpdate()->find($suspension->getKey());
            if ($locked === null || $locked->reactivated_at !== null) {
                return 'no_active_suspension';
            }
            if ($locked->appeal_status !== UgcSuspensionAppealStatus::None) {
                return 'appeal_exists';
            }
            $locked->update(['appeal_status' => UgcSuspensionAppealStatus::Pending]);

            return 'opened';
        });
    }

    /** Admin — rejette un appel Pending : reste suspendu (reactivated_at inchangé). */
    public function rejectAppeal(UgcSuspension $suspension): string
    {
        return DB::transaction(function () use ($suspension): string {
            /** @var UgcSuspension|null $locked */
            $locked = UgcSuspension::query()->lockForUpdate()->find($suspension->getKey());
            if ($locked === null || $locked->reactivated_at !== null) {
                return 'no_active_suspension';
            }
            if ($locked->appeal_status !== UgcSuspensionAppealStatus::Pending) {
                return 'no_pending_appeal';
            }
            $locked->update(['appeal_status' => UgcSuspensionAppealStatus::Rejected]);

            return 'rejected';
        });
    }
}
