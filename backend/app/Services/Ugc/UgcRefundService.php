<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Concerns\RecordsFinancialEvent;
use App\Enums\BookingStatus;
use App\Enums\CommissionSupplementStatus;
use App\Enums\FinancialEventType;
use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Enums\UgcRefundReason;
use App\Enums\WalletCreditMotif;
use App\Events\UgcCommissionRefunded;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\CommissionSupplement;
use App\Models\Face;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\Producer;
use App\Models\ReliabilityReport;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Account\ManualRefundLedger;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Cycle de vie du remboursement de la commission UGC (D4 / NFR1 : « remboursée
 * si refus ») — settlement = CRÉDIT WALLET interne (story 2.6, SUPERSEDE le
 * refund FedaPay manuel de la 2.5) : détection (refus Face / fenêtre expirée /
 * mission sans participant) ET règlement dans la MÊME transaction
 * (commission_refund_requested_at + commission_refunded_at posés ensemble,
 * D-2.6.b). Le money-out réel se fait au retrait (flux WithdrawalService
 * existant) ; le crédit wallet crée la dette envers le Producteur.
 *
 * TOUTES les méthodes sont no-throw sur les états métier inattendus
 * (Log::critical + no-op) : appelées depuis un post-commit d'API et un cron,
 * aucune ne doit propager (project_fedapay_webhook_no_throw).
 * FinancialEvent Refund : booking (trait booking-scopé, D-2.6.g) et mission prestation, un par mission
 * (#339) ; la mission produit est auditée par ses colonnes commission_refund*.
 */
class UgcRefundService
{
    use RecordsFinancialEvent;

    public function __construct(
        private readonly WalletService $wallet,
        private readonly \App\Services\EscrowService $escrow,
    ) {}

    public function settleRefundForBooking(Booking $booking, UgcRefundReason $reason): void
    {
        try {
            $settled = null;

            DB::transaction(function () use ($booking, $reason, &$settled): void {
                /** @var Booking $locked */
                $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
                $settled = $this->settleLockedBooking($locked, $reason);
            });

            // Après commit (AC1) : un rollback tardif ne doit pas avoir déjà notifié.
            if ($settled) {
                UgcCommissionRefunded::dispatch($settled);
            }
        } catch (\Throwable $e) {
            Log::critical('UGC refund: échec settlement wallet booking — réconciliation requise', [
                'booking_id' => $booking->id,
                'reason' => $reason->value,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function settleRefundForMission(Mission $mission, UgcRefundReason $reason): void
    {
        try {
            $settled = null;

            DB::transaction(function () use ($mission, $reason, &$settled): void {
                /** @var Mission $locked */
                $locked = Mission::query()->lockForUpdate()->findOrFail($mission->id);
                $settled = $this->settleLockedMission($locked, $reason);
            });

            // Après commit (AC2) : un rollback tardif ne doit pas avoir déjà notifié.
            if ($settled) {
                UgcCommissionRefunded::dispatch($settled);
            }
        } catch (\Throwable $e) {
            Log::critical('UGC refund: échec settlement wallet mission — réconciliation requise', [
                'mission_id' => $mission->id,
                'reason' => $reason->value,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Lot B10 : commission UGC encaissée APRÈS l'expiration de la demande (paiement FedaPay en
     * vol au moment de l'expiration à 48 h). Le montant encaissé est crédité au wallet du
     * Producteur. Sous le lock booking de l'appelant, dans sa transaction ; l'appelant pose
     * commission_paid_at et dispatche UgcCommissionRefunded après le commit. NE catch PAS.
     */
    public function settleLatePaymentOnClosedBooking(Booking $locked, UgcRefundReason $reason): ?Booking
    {
        return $this->settleLockedBooking($locked, $reason);
    }

    /**
     * Litige UGC tranché en faveur du Producteur sur un booking produit seul : la commission,
     * seule somme payée, lui est rendue. Sous le lock booking de l'appelant, dans sa
     * transaction. NE dispatche PAS UgcCommissionRefunded : le litige a ses propres messages.
     * NE catch PAS.
     *
     * @return int Montant crédité MAINTENANT ; 0 sur garde déterministe (déjà réglé, non encaissé).
     *
     * @throws \LogicException sur un booking payant : ce règlement rendrait de nouveau un séquestre déjà
     *                         rendu par une suspension (passer par settleDisputeOnPaidBooking).
     */
    public function settleDisputeOnProductOnlyBooking(Booking $locked, int $disputeId): int
    {
        if ($locked->montant_remuneration !== null || (int) $locked->montant_face_recoit > 0) {
            throw new \LogicException("Booking {$locked->id} payant : règlement complet interdit pour un litige.");
        }

        $settled = $this->settleLockedBooking(
            $locked,
            UgcRefundReason::DisputeForProducer,
            WalletCreditMotif::UgcDisputeRefund,
            ['kind' => 'ugc_dispute', 'ugc_dispute_id' => $disputeId],
        );

        return $settled === null ? 0 : (int) $settled->montant_total_producteur;
    }

    /**
     * Litige UGC tranché en faveur du Producteur sur un booking payant (décision du PO du 2026-12-19) :
     * il récupère tout ce qu'il a payé. La part de la Face si elle est encore bloquée (une suspension a pu
     * la rendre), puis la commission, en deux écritures. Même contrat que settleDisputeOnProductOnlyBooking :
     * sous le verrou de l'appelant, sans UgcCommissionRefunded, NE catch PAS. Idempotent.
     *
     * @return int Montant crédité MAINTENANT ; 0 sur garde déterministe (déjà réglé, non encaissé).
     *
     * @throws \LogicException sur un booking produit seul
     */
    public function settleDisputeOnPaidBooking(Booking $locked, int $disputeId): int
    {
        if ($locked->montant_remuneration === null) {
            throw new \LogicException("Booking {$locked->id} produit seul : règlement d'un booking payant interdit.");
        }
        if ($locked->type_contenu !== 'UGC'
            || ! $this->guardSharedRefundPreconditions($locked, 'booking_id', UgcRefundReason::DisputeForProducer)) {
            return 0;
        }

        $faceShare = $this->escrow->refundUgcDisputeToProducer($locked, $this->wallet, $disputeId)
            ? (int) $locked->montant_face_recoit
            : 0;
        $locked->update($this->refundStampColumns($locked, UgcRefundReason::DisputeForProducer));
        $this->settleSupplements($locked);

        return $faceShare + $this->creditCommission(
            $locked,
            WalletCreditMotif::UgcDisputeRefund,
            ['kind' => 'ugc_dispute', 'ugc_dispute_id' => $disputeId],
        );
    }

    /**
     * Commission d'un booking rendue en crédit, avec son audit. L'appelant a posé les colonnes
     * commission_refund_* sous verrou : c'est ce qui la rend unique.
     *
     * @param  array<string, mixed>  $auditMetadata
     * @return int Montant crédité
     */
    private function creditCommission(Booking $locked, WalletCreditMotif $motif, array $auditMetadata): int
    {
        $commission = (int) $locked->commission_ugc;

        $this->wallet->credit((int) $locked->producer_id, $commission, $locked, $motif->label());
        $this->recordFinancialEvent(
            FinancialEventType::Refund,
            $locked,
            $commission,
            ['fedapay_ref' => (string) $locked->fedapay_transaction_id, 'status' => 'refunded',
                'metadata' => [...$auditMetadata, 'settlement' => 'wallet']],
        );

        return $commission;
    }

    /**
     * Verrous d'une clôture « Face disparue », dans l'ordre des litiges : envoi, litige, puis booking.
     * Dans la transaction de l'appelant. Null quand l'envoi verrouillé ne passe pas `$shipmentStillDue`,
     * quand un litige est ouvert (même arrivé entre-temps : il gagne) ou quand le booking a disparu.
     *
     * @param  (\Closure(Shipment|null): bool)|null  $shipmentStillDue  relu sous le verrou de l'envoi
     * @return array{shipment: Shipment|null, booking: Booking, face_id: int}|null booking verrouillé et
     *                                                                             sa Face en faces.id
     */
    public function lockBookingOfGoneFace(Booking $booking, ?\Closure $shipmentStillDue = null): ?array
    {
        $shipment = Shipment::query()
            ->where('owner_type', $booking->getMorphClass())
            ->where('owner_id', $booking->getKey())
            ->lockForUpdate()
            ->first();

        if (($shipmentStillDue !== null && ! $shipmentStillDue($shipment))
            || $booking->ugcDisputes()->open()->lockForUpdate()->exists()) {
            return null;
        }

        /** @var Booking|null $locked */
        $locked = Booking::query()->lockForUpdate()->find($booking->getKey());
        if ($locked === null) {
            return null;
        }

        $faceId = (int) User::whereKey($locked->face_id)
            ->where('userable_type', Face::class)
            ->value('userable_id'); // booking.face_id = users.id → faces.id

        return ['shipment' => $shipment, 'booking' => $locked, 'face_id' => $faceId];
    }

    /**
     * closeBookingOfGoneFace rendrait-il quelque chose ? Mêmes gardes, sans journal : à lire avant un
     * effet qui ne doit jamais exister sans la clôture (suspension d'une Face absente).
     */
    public function goneFaceClosureApplies(Booking $locked): bool
    {
        return $locked->type_contenu === 'UGC'
            && $locked->status === BookingStatus::Accepted
            && $locked->commission_refunded_at === null
            && $locked->commission_paid_at !== null
            && (int) $locked->commission_ugc > 0;
    }

    /**
     * Montant que closeBookingOfGoneFace créditerait maintenant : la commission, plus le séquestre encore
     * bloqué. Zéro quand la clôture ne s'applique pas. N'écrit rien.
     */
    public function goneFaceRefundAmount(Booking $booking): int
    {
        if (! $this->goneFaceClosureApplies($booking)) {
            return 0;
        }

        return (int) $booking->commission_ugc
            + ($this->escrow->holdsFaceShare($booking) ? (int) $booking->montant_face_recoit : 0);
    }

    /**
     * Booking UGC payé dont la Face est partie sans finir son deal (décision 1 du PO, 2026-12-17) :
     * suspendue sans reprise, ou compte supprimé. Dans les deux formules, produit envoyé ou non :
     * - séquestre d'un UGC payant encore bloqué rendu au Producteur (déjà rendu : rien de plus) ;
     * - commission rendue en crédit, avec la raison ;
     * - booking clos en `cancelled_by_face`, motif Booking::FACE_GONE_CLOSURE_REASON, sans les effets
     *   d'une annulation (ni 90 %, ni malus, ni événement d'annulation), comme un booking clos par litige.
     * Le contrat d'image et les vidéos validées ne sont pas touchés. Ne lit aucune donnée d'expédition.
     *
     * Sous le verrou du booking de l'appelant, dans sa transaction. Idempotent : un booking déjà clos ou
     * déjà remboursé ne rend rien. UgcCommissionRefunded part après le commit. NE catch PAS.
     *
     * @param  bool  $announcedByDispute  clôture par un litige, dont l'avis dit le montant au Producteur
     * @return int Montant crédité au Producteur MAINTENANT ; 0 sur garde (déjà réglé, hors périmètre).
     */
    public function closeBookingOfGoneFace(Booking $locked, UgcRefundReason $reason, bool $announcedByDispute = false): int
    {
        if ($locked->type_contenu !== 'UGC'
            || $locked->status !== BookingStatus::Accepted
            || ! $this->guardSharedRefundPreconditions($locked, 'booking_id', $reason)) {
            return 0;
        }

        $escrowCredited = $this->escrow->refundUgcFaceGoneToProducer($locked, $this->wallet, $reason)
            ? (int) $locked->montant_face_recoit
            : 0;

        $locked->update([
            ...$this->refundStampColumns($locked, $reason),
            'status' => BookingStatus::CancelledByFace,
            'cancellation_reason' => Booking::FACE_GONE_CLOSURE_REASON,
        ]);
        $this->settleSupplements($locked);
        // Le service d'argent écrit sur sa propre instance : ne pas laisser l'ancienne aux listeners.
        $locked->unsetRelation('escrowTransaction');

        $credited = $escrowCredited + $this->creditCommission(
            $locked,
            WalletCreditMotif::UgcBookingClosedRefund,
            ['kind' => 'ugc_face_gone', 'reason' => $reason->value],
        );
        DB::afterCommit(fn () => UgcCommissionRefunded::dispatch($locked->fresh() ?? $locked, $credited, $announcedByDispute));

        return $credited;
    }

    /**
     * Règlement booking SOUS LOCK, DANS la transaction de l'appelant. Retourne le
     * booking réglé (à dispatcher APRÈS le commit) ou null sur garde déterministe
     * (hors-périmètre, déjà réglé, sans encaissement, commission invalide).
     *
     * NE catch PAS volontairement : une erreur transitoire (crédit wallet) remonte
     * pour que la transaction de l'appelant rollback — le chemin cron réessaiera alors
     * au tick suivant (settlement atomique avec le changement de statut, revue 2.6 #1).
     * Les points d'entrée publics (refuse, tinker) l'enrobent d'un try/no-throw.
     *
     * @param  array<string, mixed>  $auditMetadata
     */
    private function settleLockedBooking(
        Booking $locked,
        UgcRefundReason $reason,
        WalletCreditMotif $motif = WalletCreditMotif::UgcSettlementRefund,
        array $auditMetadata = ['kind' => 'ugc_settlement'],
    ): ?Booking {
        // Type-guard owner-spécifique + gardes déterministes partagées (D-2.6.b).
        if ($locked->type_contenu !== 'UGC'
            || ! $this->guardSharedRefundPreconditions($locked, 'booking_id', $reason)) {
            return null;
        }

        $locked->update($this->refundStampColumns($locked, $reason));
        $this->settleSupplements($locked);

        // RH.2 : dénoue l'escrow du net Face de l'hybride (no-op produit-seul : aucun escrow).
        // Ne déplace pas d'argent ni n'enregistre de FinancialEvent (le crédit complet + l'audit
        // Refund ci-dessous sont l'unique mouvement) — D-RH2.g.
        $this->escrow->markRefundedForUgc($locked);

        // RH.2 : crédit wallet Producteur du règlement COMPLET (cash + frais service en hybride ;
        // commission seule en produit-seul = montant identique à avant RH.2). producer_id = users.id.
        $this->wallet->credit(
            (int) $locked->producer_id,
            (int) $locked->montant_total_producteur,
            $locked,
            $motif->label(),
        );

        // Audit booking-scopé (D-2.6.g) ; ref = transaction d'origine (stable, 1/owner).
        // L'idempotence est garantie par la garde commission_refunded_at sous
        // lockForUpdate (ce bloc ne s'exécute qu'une fois par booking) → pas de
        // re-check hasExistingFinancialEvent (revue 2.6 #10 : SELECT redondant).
        $ref = (string) $locked->fedapay_transaction_id;
        $this->recordFinancialEvent(
            FinancialEventType::Refund,
            $locked,
            (int) $locked->montant_total_producteur,
            ['fedapay_ref' => $ref, 'status' => 'refunded',
                'metadata' => [...$auditMetadata, 'settlement' => 'wallet']],
        );

        return $locked->fresh();
    }

    /**
     * Règlement mission SOUS LOCK, DANS la transaction de l'appelant. Retourne la
     * mission réglée (à dispatcher APRÈS le commit) ou null sur garde déterministe
     * (hors-périmètre, déjà réglé, sans encaissement, commission invalide, producteur
     * orphelin — AC2). NE catch PAS (cf. settleLockedBooking).
     */
    private function settleLockedMission(Mission $locked, UgcRefundReason $reason): ?Mission
    {
        // Type-guard owner-spécifique + gardes déterministes partagées (D-2.6.b).
        if ($locked->type_mission !== MissionType::Ugc
            || ! $this->guardSharedRefundPreconditions($locked, 'mission_id', $reason)) {
            return null;
        }

        // missions.producer_id = producers.id → User via la relation Producer::user()
        // (morphOne userable). Producteur orphelin → settlement différé (AC2).
        $producerUser = $locked->producer?->user;

        if ($producerUser === null) {
            // Ne PAS poser commission_refunded_at (laisser en attente pour
            // réconciliation), jamais de throw (AC2).
            Log::critical('UGC refund: producteur introuvable pour la mission — settlement différé', [
                'mission_id' => $locked->id,
                'producer_id' => $locked->producer_id,
                'reason' => $reason->value,
            ]);

            return null;
        }

        $update = $this->refundStampColumns($locked, $reason);

        // Défense-en-profondeur (restaure le force-close 2.5 supprimé) : une mission
        // remboursée ne doit jamais rester découvrable/acceptable. En nominal elle est
        // déjà Closed (closeMissionPastDeadlineWithoutEngagement) ; ce filet couvre une
        // réconciliation ops directe (runbook §4/§6) sur une mission encore Published —
        // aucune policy mission ne garde commission_refunded_at.
        if ($locked->status === MissionStatus::Published) {
            $update['status'] = MissionStatus::Closed;
        }

        $locked->update($update);

        // Crédit wallet direct (pas de Booking pour une mission). Mission produit : pas de
        // FinancialEvent, audit par colonnes (D-2.6.g / D-1.5.g). Mission prestation : un seul (#339).
        $this->wallet->creditDirect(
            (int) $producerUser->getKey(),
            (int) $locked->commission_ugc,
            WalletCreditMotif::forMissionCommission($reason, $locked)->label(),
        );

        if ($locked->isPrestation()) {
            FinancialEvent::firstOrCreate(
                ['idempotency_key' => FinancialEvent::missionCommissionRefundKey($locked->id)],
                [
                    'type' => FinancialEventType::Refund,
                    'booking_id' => null,
                    'amount' => (int) $locked->commission_ugc,
                    // Rien chez FedaPay : la transaction d'origine reste dans les métadonnées, jamais dans la colonne lue par les rapprochements.
                    'fedapay_ref' => null,
                    'status' => 'refunded',
                    'metadata' => [
                        'kind' => 'mission_commission_refund',
                        'mission_id' => $locked->id,
                        'reason' => $reason->value,
                        'producer_user_id' => (int) $producerUser->getKey(),
                        'fedapay_transaction_id' => $locked->fedapay_transaction_id,
                        'settlement' => 'wallet',
                    ],
                ],
            );
        }

        return $locked->fresh();
    }

    /**
     * Gardes déterministes partagées booking/mission (après le type-guard de
     * l'appelant) : déjà réglé (idempotence D-2.6.b, no-op silencieux), sans
     * encaissement, ou commission absente/invalide (anomalie loggée). Le owner est
     * distingué dans le contexte du log par $ownerKey ('booking_id' | 'mission_id').
     */
    private function guardSharedRefundPreconditions(Booking|Mission $locked, string $ownerKey, UgcRefundReason $reason): bool
    {
        if ($locked->commission_refunded_at !== null) {
            return false;
        }

        if ($locked->commission_paid_at === null) {
            Log::critical('UGC refund: demande sans encaissement — rien à créditer', [
                $ownerKey => $locked->id,
                'reason' => $reason->value,
            ]);

            return false;
        }

        if ((int) $locked->commission_ugc <= 0) {
            // Montant absent/invalide (anomalie) : ne pas marquer remboursé ni créditer 0.
            Log::critical('UGC refund: commission_ugc absente/invalide — rien à créditer', [
                $ownerKey => $locked->id,
                'reason' => $reason->value,
            ]);

            return false;
        }

        return true;
    }

    /**
     * Les 3 colonnes refund posées ensemble (D-2.6.b), identiques booking/mission.
     * Le `?? now()` préserve l'horodatage d'une éventuelle demande legacy 2.5.
     *
     * @return array<string, mixed>
     */
    private function refundStampColumns(Booking|Mission $locked, UgcRefundReason $reason): array
    {
        return [
            'commission_refund_requested_at' => $locked->commission_refund_requested_at ?? now(),
            'commission_refund_reason' => $reason,
            'commission_refunded_at' => now(),
        ];
    }

    /**
     * Commission rendue : les compléments de ce booking (#318) la suivent, dans la même transaction. Encore dû,
     * il n'a plus d'objet : annulé. Déjà payé, il est rendu au Producteur sur son portefeuille, une fois
     * (décision du PO du 2026-12-21). Une mission n'en porte jamais (ReliabilityReportService::supplementApplies).
     * Sous le verrou du booking, que ReliabilityReportService::decide() prend aussi avant d'en créer un.
     *
     * Le crédit ne porte pas de booking : les revenus retirent déjà tout crédit d'un booking arrêté
     * (PlatformRevenueService::keptOnUnfinishedBookings), et le complément rendu sort seul des compléments
     * payés. Les montants rendus par les appelants n'en tiennent pas compte : le complément a son propre avis.
     */
    private function settleSupplements(Booking $locked): void
    {
        // Deux requêtes : une sous-requête dans l'UPDATE verrouillerait le signalement, que decide() tient.
        $reportIds = $this->reportIdsOf($locked);

        CommissionSupplement::query()
            ->pending()
            ->whereIn('reliability_report_id', $reportIds)
            ->update(['status' => CommissionSupplementStatus::Cancelled, 'cancelled_at' => now()]);

        // Sans filtre de statut : un paiement réglé juste avant le verrou est relu sous verrou, pas manqué.
        $supplementIds = CommissionSupplement::query()->whereIn('reliability_report_id', $reportIds)->pluck('id');
        foreach ($supplementIds as $supplementId) {
            /** @var CommissionSupplement|null $supplement */
            $supplement = CommissionSupplement::query()->lockForUpdate()->find($supplementId);
            if ($supplement === null || $supplement->status !== CommissionSupplementStatus::Paid) {
                continue;
            }

            $this->refundPaidSupplement($supplement);
        }
    }

    /** Complément payé rendu sous son verrou : statut, crédit sans booking, audit, avis après le commit. */
    private function refundPaidSupplement(CommissionSupplement $supplement): void
    {
        $supplement->update(['status' => CommissionSupplementStatus::Refunded, 'refunded_at' => now()]);
        $this->wallet->creditDirect(
            $supplement->producer_user_id,
            $supplement->amount,
            WalletCreditMotif::CommissionSupplementRefund->label(),
        );

        $report = $supplement->reliabilityReport;
        FinancialEvent::firstOrCreate(
            ['idempotency_key' => CommissionSupplementPaymentService::REFUNDED_EVENT_KEY.$supplement->id],
            [
                'type' => FinancialEventType::Refund,
                'booking_id' => null,
                'amount' => $supplement->amount,
                // Rien chez FedaPay : la transaction d'origine reste dans les métadonnées, jamais dans la colonne lue par les rapprochements.
                'fedapay_ref' => null,
                'status' => 'refunded',
                'metadata' => [
                    'kind' => 'commission_supplement_refund',
                    'commission_supplement_id' => $supplement->id,
                    'reliability_report_id' => $supplement->reliability_report_id,
                    'producer_user_id' => $supplement->producer_user_id,
                    'deal_type' => $report->owner_type,
                    'deal_id' => $report->owner_id,
                    'fedapay_transaction_id' => $supplement->fedapay_transaction_id,
                    'settlement' => 'wallet',
                ],
            ],
        );

        DB::afterCommit(fn () => app(ReliabilitySanctionNotices::class)->supplementRefunded($supplement));
    }

    /**
     * Signalements de fiabilité d'un booking.
     *
     * @return \Illuminate\Support\Collection<int, int>
     */
    private function reportIdsOf(Booking $booking): \Illuminate\Support\Collection
    {
        return ReliabilityReport::query()
            ->where('owner_type', $booking->getMorphClass())
            ->where('owner_id', $booking->getKey())
            ->pluck('id');
    }

    /**
     * Compléments payés que rendrait une remise de la commission de ce booking (settleSupplements). Lu par
     * l'écran de décision d'un litige. N'écrit rien.
     */
    public function paidSupplementsAmount(Booking $booking): int
    {
        return (int) CommissionSupplement::query()
            ->where('status', CommissionSupplementStatus::Paid)
            ->whereIn('reliability_report_id', $this->reportIdsOf($booking))
            ->sum('amount');
    }

    public function expireBookingPastAcceptanceWindow(Booking $booking): bool
    {
        try {
            $settled = null;

            $expired = DB::transaction(function () use ($booking, &$settled): bool {
                /** @var Booking $locked */
                $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);

                if ($locked->type_contenu !== 'UGC'
                    || $locked->status !== BookingStatus::CommissionPaid
                    || $locked->commission_refunded_at !== null) {
                    // re-check sous lock : accepté/refusé entre-temps, ou déjà remboursé
                    // (le deal est mort — rien à expirer ni à régler).
                    return false;
                }

                // PAS de dispatch BookingExpired (copy cash inadaptée — D-2.5.g) ;
                // le Producteur est notifié par le crédit wallet.
                $locked->update(['status' => BookingStatus::Expired]);

                // Settlement ATOMIQUE dans la MÊME transaction (revue 2.6 #1) : si le
                // crédit wallet jette, l'expiration est annulée (rollback) → le cron
                // réessaiera au tick suivant (le booking reste commission_paid). Une garde
                // déterministe (commission invalide) renvoie null → on expire sans créditer.
                $settled = $this->settleLockedBooking($locked, UgcRefundReason::AcceptanceWindowExpired);

                return true;
            });

            if ($settled) {
                UgcCommissionRefunded::dispatch($settled);
            }

            return $expired;
        } catch (\Throwable $e) {
            Log::critical('UGC refund: échec expiration/settlement booking — réconciliation requise', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Mission sans rémunération dont la date limite est passée sans Face engagée ni confirmée (produit), ou
     * sans place vivante, ni Face venue, ni réponse encore attendue du Producteur (prestation, #339) : la mission se ferme si elle était publiée, et la
     * commission de publication est rendue, une seule fois. Une mission déjà clôturée (à la main, pleine, ou
     * par la fin des missions UGC) est réglée de la même façon.
     *
     * @return bool la mission vient d'être fermée ou réglée
     */
    public function closeMissionPastDeadlineWithoutEngagement(Mission $mission): bool
    {
        try {
            $settled = null;

            $closed = DB::transaction(function () use ($mission, &$settled): bool {
                // Avant le verrou de la mission : la suppression du compte verrouille dans cet ordre.
                $producerDeleted = User::isDeletedProfile(Producer::class, $mission->producer_id, lock: true);

                /** @var Mission $locked */
                $locked = Mission::query()->lockForUpdate()->findOrFail($mission->id);

                if ($locked->type_mission !== MissionType::Ugc
                    || ! in_array($locked->status, [MissionStatus::Published, MissionStatus::Closed], true)
                    || $locked->commission_paid_at === null
                    || $locked->commissionGivenBack()
                    || ! $locked->candidatureDeadlinePassed()) {
                    // déjà réglée hors-cron, ou déjà notée à rembourser à la main → ne pas re-clôturer ni
                    // re-créditer (symétrie booking)
                    return false;
                }

                // Places qui empêchent de rendre la commission (Candidature::scopeConsumingUgcCommission) ;
                // re-compté sous lock mission (sérialisé avec Producer\CandidatureController::accept
                // et avec la décision d'un litige, qui lockent aussi).
                $engaged = Candidature::where('mission_id', $locked->id)
                    ->consumingUgcCommission()
                    ->count();

                if ($engaged > 0) {
                    return false; // engagement partiel : commission consommée (D-2.5.d)
                }

                // Prestation : le Producteur a encore le temps de retenir une Face. Relu sous le verrou que
                // prend aussi l'acceptation ; au passage suivant sinon.
                if (Mission::query()->whereKey($locked->id)->prestationAwaitingProducerAnswer()->exists()) {
                    return false;
                }

                // Des Faces avaient confirmé et aucune n'est venue : le Producteur lit pourquoi.
                $reason = $locked->isPrestation() && $locked->candidatures()->whereNotNull('confirmed_at')->exists()
                    ? UgcRefundReason::NoFaceCame
                    : UgcRefundReason::MissionDeadlineExpired;

                $wasPublished = $locked->status === MissionStatus::Published;
                $locked->update(['status' => MissionStatus::Closed]);

                // Portefeuille que plus personne ne lit : l'admin rembourse à la main (runbook § 8). La demande
                // datée sans règlement sort la mission du cron et la commission des revenus.
                if ($producerDeleted) {
                    $locked->update([
                        'commission_refund_requested_at' => now(),
                        'commission_refund_reason' => $reason,
                    ]);
                    app(ManualRefundLedger::class)->record(
                        (string) ($locked->fedapay_transaction_id ?: "mission-{$locked->id}"),
                        (int) $locked->commission_ugc,
                        (string) $locked->fedapay_transaction_id,
                        ['mission_id' => $locked->id],
                        knownTransaction: (bool) $locked->fedapay_transaction_id,
                    );

                    return $wasPublished;
                }

                // Settlement ATOMIQUE dans la MÊME transaction (revue 2.6 #1) : si le
                // crédit wallet jette, la clôture est annulée (rollback) → le cron
                // réessaiera au tick suivant (la mission reste published). Producteur
                // orphelin → null (clôture conservée, refund différé à la réconciliation, AC2).
                $settled = $this->settleLockedMission($locked, $reason);

                return $wasPublished || $settled !== null;
            });

            if ($settled) {
                UgcCommissionRefunded::dispatch($settled);
            }

            return $closed;
        } catch (\Throwable $e) {
            Log::critical('UGC refund: échec clôture/settlement mission — réconciliation requise', [
                'mission_id' => $mission->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
