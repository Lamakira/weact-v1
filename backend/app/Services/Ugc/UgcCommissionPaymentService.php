<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Concerns\RecordsFinancialEvent;
use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\ErrorCodes;
use App\Enums\EscrowStatus;
use App\Enums\FinancialEventType;
use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Enums\PriceReviewStatus;
use App\Enums\UgcRefundReason;
use App\Events\BookingCommissionPaid;
use App\Events\UgcCommissionRefunded;
use App\Exceptions\CodedValidationException;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Mission;
use App\Models\MissionPaymentCandidature;
use App\Models\Producer;
use App\Models\User;
use App\Services\Account\ManualRefundLedger;
use App\Services\FaceEntitlementService;
use App\Services\FedapayService;
use App\Support\FedapayPollCache;
use App\ValueObjects\BookingPricing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Dedicated settlement service for UGC commission payments (D-1.5.b ; RH.2).
 *
 * RH.2 : the producer settlement is `montant_total_producteur` (hybrid booking = cash
 * + service fee ; product-only booking = the product commission). The Face's net
 * (`montant_face_recoit`) is escrowed at settlement for the hybrid booking only; the
 * product-only path and the mission path have NO escrow (nothing to sequester —
 * the product is off-platform; the mission has no per-engagement escrow).
 *  - a paid UGC booking transitions pending → BookingStatus::CommissionPaid;
 *  - a paid UGC mission transitions pending_payment → MissionStatus::Published.
 *
 * Booking settlements record FinancialEvent audit rows (via the booking-scoped
 * RecordsFinancialEvent trait). Mission settlements DO NOT (D-1.5.g): the mission
 * audit is `commission_paid_at` + `fedapay_transaction_id`, idempotent on
 * `status === Published`.
 */
class UgcCommissionPaymentService
{
    use RecordsFinancialEvent;

    /**
     * FedaPay statuses that mean an in-flight transaction can no longer be reused
     * (the producer must get a brand-new checkout).
     *
     * @var list<string>
     */
    private const TERMINAL_FAILED_STATUSES = FedapayService::TERMINAL_FAILED_STATUSES;

    /**
     * Statut de paiement de commission dérivé du dernier checkAndProcess* (ugc-3-5 Item 3, exposition lecture).
     * 'paid' | 'pending' | 'failed' | 'credited' (commission créditée au wallet après expiration, lot B10). Stateful par requête : un seul checkAndProcess* par requête de polling.
     *
     * ⚠️ NE PAS enregistrer ce service en singleton (`$this->app->singleton(...)`). Cet état est
     * volontairement par-instance/par-requête : le contrôleur appelle checkAndProcess* PUIS lit
     * lastCommissionPaymentStatus() sur la même instance. Un binding singleton ferait fuiter la
     * valeur 'failed' d'une requête à l'autre. Aujourd'hui résolu frais par requête (binding par défaut).
     */
    private string $lastCommissionPaymentStatus = 'pending';

    public function __construct(
        private readonly FedapayService $fedapayService,
        private readonly \App\Services\EscrowService $escrowService,
        private readonly FaceEntitlementService $faceEntitlementService,
        private readonly UgcRefundService $ugcRefundService,
        private readonly ManualRefundLedger $manualRefunds,
    ) {}

    // -------------------------------------------------------------------------
    // Booking commission (pending → commission_paid)
    // -------------------------------------------------------------------------

    /**
     * Initiate a FedaPay checkout for a UGC booking commission.
     * Idempotent: a second call while a transaction is in flight regenerates the
     * checkout URL of the existing transaction instead of creating a new one.
     *
     * @return array{booking: Booking, checkout_url: string}
     *
     * @throws ValidationException
     */
    public function initiateForBooking(Booking $booking): array
    {
        $lock = Cache::lock("ugc_commission_booking_{$booking->id}", 30);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'status' => ['Un paiement est deja en cours pour cette commission.'],
            ]);
        }

        try {
            /** @var Booking $booking */
            $booking = Booking::query()->findOrFail($booking->id);

            $this->assertBookingPayable($booking);

            if ($booking->fedapay_transaction_id !== null) {
                $existing = $this->fedapayService->retrieveTransaction((int) $booking->fedapay_transaction_id);

                if (! in_array($existing->status, self::TERMINAL_FAILED_STATUSES, true)) {
                    $regenerated = $this->fedapayService->regenerateTokenFromTransaction($existing);

                    return [
                        'booking' => $booking->fresh(),
                        'checkout_url' => $regenerated['checkout_url'],
                    ];
                }

                // Terminal failure — clear so a fresh checkout can be created.
                $booking->update(['fedapay_transaction_id' => null, 'payment_initiation_key' => null]);
                $booking = $booking->fresh();
            }

            $idempotencyKey = $booking->payment_initiation_key ?: Str::uuid()->toString();
            $booking->update(['payment_initiation_key' => $idempotencyKey]);

            $result = $this->fedapayService->initiatePaymentForUgcBooking($booking->fresh(), $idempotencyKey);

            return DB::transaction(function () use ($booking, $result, $idempotencyKey): array {
                /** @var Booking $locked */
                $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);

                if ($locked->fedapay_transaction_id !== null) {
                    return ['booking' => $locked->fresh(), 'checkout_url' => $result['checkout_url']];
                }

                $locked->update([
                    'fedapay_transaction_id' => $result['fedapay_transaction_id'],
                    'payment_initiation_key' => null,
                ]);

                $this->recordFinancialEvent(
                    FinancialEventType::PaymentInitiated,
                    $locked->fresh(),
                    (int) $locked->montant_total_producteur, // RH.2 : règlement complet (cash + frais service ; produit-seul = commission)
                    ['idempotency_key' => $idempotencyKey, 'metadata' => ['kind' => 'ugc_commission']],
                );

                return ['booking' => $locked->fresh(), 'checkout_url' => $result['checkout_url']];
            });
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Settle an approved UGC booking: pending → commission_paid.
     * RH.2 : records the full settlement (`montant_total_producteur`) and escrows the
     * Face's net (`montant_face_recoit`) for the hybrid booking (product-only = 0 → no
     * escrow). Idempotent. A payment landing on a non-pending (terminal) booking is
     * logged for ops and no-oped — never thrown — so the webhook job is never poisoned
     * into a retry storm.
     */
    public function markBookingCommissionPaid(Booking $booking, string $fedapayRef): Booking
    {
        $lateSettled = null;

        $result = DB::transaction(function () use ($booking, $fedapayRef, &$lateSettled) {
            /** @var Booking $booking */
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);

            if ($booking->status === BookingStatus::CommissionPaid) {
                return $booking; // idempotent
            }

            // Compte du Producteur supprimé : rien ne s'ouvre, rien n'est crédité, l'admin rembourse.
            if ($booking->commission_paid_at === null && User::isDeletedAccount($booking->producer_id, lock: true)) {
                $this->manualRefunds->record(
                    (string) $booking->fedapay_transaction_id,
                    (int) $booking->montant_total_producteur,
                    $fedapayRef,
                    [],
                    $booking->id,
                );

                if ($booking->status === BookingStatus::Pending) {
                    $booking->update([
                        'status' => BookingStatus::CancelledByProducer,
                        'cancellation_reason' => Booking::ACCOUNT_DELETED_REASON,
                    ]);
                }

                return $booking->fresh();
            }

            // Compte de la Face supprimé : la demande s'annule, le paiement revient au Producteur plus bas.
            if ($booking->status === BookingStatus::Pending && User::isDeletedAccount($booking->face_id)) {
                $booking->update([
                    'status' => BookingStatus::CancelledByFace,
                    'cancellation_reason' => Booking::ACCOUNT_DELETED_REASON,
                ]);
            }

            $lateReason = $this->lateCreditReason($booking);

            // Lot B10 : demande expirée faute de commission à 48 h (ou annulée par la suppression du
            // compte de la Face) alors qu'un paiement était en vol. L'encaissement est enregistré puis
            // crédité au wallet du Producteur (jamais d'escrow : le deal est mort). Idempotent : un
            // second webhook trouve commission_paid_at posé et retombe dans le log ci-dessous.
            if ($lateReason !== null
                && $booking->commission_paid_at === null
                && $booking->commission_refunded_at === null
                && ! $this->hasExistingFinancialEvent($booking->id, FinancialEventType::PaymentConfirmed)) {
                $booking->update(['commission_paid_at' => now()]);
                $fresh = $booking->fresh();

                $this->recordFinancialEvent(
                    FinancialEventType::PaymentConfirmed,
                    $fresh,
                    (int) $fresh->montant_total_producteur,
                    ['fedapay_ref' => $fedapayRef, 'status' => 'confirmed', 'metadata' => ['kind' => 'ugc_commission', $booking->status === BookingStatus::Expired ? 'late_after_expiry' : 'late_after_cancellation' => true]],
                );

                $lateSettled = $this->ugcRefundService->settleLatePaymentOnClosedBooking($fresh, $lateReason);

                Log::warning('UGC: commission réglée après la fermeture de la demande — créditée au wallet du Producteur', [
                    'booking_id' => $fresh->id,
                    'fedapay_ref' => $fedapayRef,
                    'amount' => (int) $fresh->montant_total_producteur,
                ]);

                return $lateSettled ?? $fresh;
            }

            // Second webhook (ou poll) d'une commission déjà créditée après fermeture : no-op
            // idempotent, ce n'est PAS un paiement orphelin à rembourser par les ops.
            if ($lateReason !== null
                && $booking->commission_paid_at !== null
                && $booking->commission_refund_reason === $lateReason) {
                Log::info('UGC: commission déjà créditée après fermeture — webhook ignoré', [
                    'booking_id' => $booking->id,
                    'fedapay_ref' => $fedapayRef,
                ]);

                return $booking;
            }

            // Commission déjà enregistrée : `transferred` arrive après `approved`, quand le deal a pu avancer.
            // Ce n'est pas un second paiement à rembourser.
            if ($booking->commission_paid_at !== null && $booking->status !== BookingStatus::Pending) {
                return $booking;
            }

            if ($booking->status !== BookingStatus::Pending) {
                // Statut terminal (annulé/expiré/refusé) mais un paiement est tout de
                // même arrivé. NE PAS throw : l'exception s'échapperait de
                // HandleFedapayWebhook::handle() avant markProcessed() et le job
                // (ShouldQueue) partirait en retry storm vers failed_jobs. On
                // journalise pour traitement ops — le remboursement réel = story 2.5.
                Log::critical('UGC: paiement reçu sur un booking non-payable — remboursement ops requis', [
                    'booking_id' => $booking->id,
                    'status' => $booking->status->value,
                    'fedapay_ref' => $fedapayRef,
                ]);

                return $booking;
            }

            if ($this->hasExistingFinancialEvent($booking->id, FinancialEventType::PaymentConfirmed)) {
                return $booking; // guard double event
            }

            // Demande retenue par la vérification de prix (#316) : l'initiation est refusée, un paiement
            // ne devrait jamais arriver. Comme un paiement sur un booking non payable : rien ne s'ouvre,
            // jamais d'exception (webhook), journalisé pour un remboursement par l'ops.
            if ($booking->isHeldForPriceReview()) {
                Log::critical('UGC: paiement reçu sur une demande en vérification de prix — remboursement ops requis', [
                    'booking_id' => $booking->id,
                    'price_review_status' => $booking->price_review_status?->value,
                    'fedapay_ref' => $fedapayRef,
                ]);

                return $booking;
            }

            $booking->update(['status' => BookingStatus::CommissionPaid, 'commission_paid_at' => now()]);
            $fresh = $booking->fresh();

            $this->recordFinancialEvent(
                FinancialEventType::PaymentConfirmed,
                $fresh,
                (int) $fresh->montant_total_producteur, // RH.2 : règlement complet encaissé (calque markAsPaid cash)
                ['fedapay_ref' => $fedapayRef, 'status' => 'confirmed', 'metadata' => ['kind' => 'ugc_commission']],
            );

            // RH.2 : séquestre le net Face de l'hybride (montant_face_recoit > 0). Produit-seul = 0 → pas d'escrow.
            if ((int) $fresh->montant_face_recoit > 0) {
                $this->escrowService->lock($fresh);
            }

            BookingCommissionPaid::dispatch($fresh);

            return $fresh;
        });

        // Après commit : e-mail « wallet crédité » au Producteur (SendWalletCreditedEmailOnUgcRefunded).
        if ($lateSettled !== null) {
            try {
                UgcCommissionRefunded::dispatch($lateSettled);
            } catch (\Throwable $e) {
                Log::warning('UgcCommissionRefunded dispatch failed after late commission payment', [
                    'booking_id' => $lateSettled->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $result;
    }

    /**
     * Record a failed/cancelled UGC booking commission attempt.
     * Status is unchanged (stays pending) so the producer can retry. Idempotent
     * per (booking, PaymentFailed, fedapayRef).
     */
    public function markBookingCommissionFailed(Booking $booking, string $fedapayRef, string $reason): void
    {
        DB::transaction(function () use ($booking, $fedapayRef, $reason): void {
            /** @var Booking $booking */
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);

            if ($booking->status === BookingStatus::CommissionPaid) {
                return; // déjà réglé : ne pas enregistrer un PaymentFailed contradictoire
            }

            if ($this->hasExistingFinancialEvent($booking->id, FinancialEventType::PaymentFailed, $fedapayRef)) {
                return;
            }

            $this->recordFinancialEvent(
                FinancialEventType::PaymentFailed,
                $booking,
                (int) $booking->commission_ugc,
                ['fedapay_ref' => $fedapayRef, 'status' => 'failed', 'metadata' => ['kind' => 'ugc_commission', 'reason' => $reason]],
            );
        });
    }

    /**
     * Fallback reconciliation: poll FedaPay and settle if approved (webhook lag).
     */
    public function checkAndProcessBooking(Booking $booking): Booking
    {
        if ($booking->status === BookingStatus::CommissionPaid) {
            $this->lastCommissionPaymentStatus = 'paid';

            return $booking;
        }

        if ($this->lateCreditReason($booking) !== null && $booking->fedapay_transaction_id) {
            return $this->reconcileLatePaymentOnClosedBooking($booking);
        }

        if ($booking->status !== BookingStatus::Pending || ! $booking->fedapay_transaction_id) {
            $this->lastCommissionPaymentStatus = 'pending';

            return $booking;
        }

        $transaction = FedapayPollCache::remember(
            (int) $booking->fedapay_transaction_id,
            fn () => $this->fedapayService->retrieveTransaction((int) $booking->fedapay_transaction_id),
        );

        if (FedapayService::isPaid((string) $transaction->status)) {
            $this->lastCommissionPaymentStatus = 'paid';

            return $this->markBookingCommissionPaid($booking, (string) ($transaction->reference ?? 'fedapay_poll'));
        }

        $this->lastCommissionPaymentStatus = in_array($transaction->status, self::TERMINAL_FAILED_STATUSES, true)
            ? 'failed'
            : 'pending';

        return $booking;
    }

    /**
     * Demande UGC fermée avant tout encaissement, dont une commission payée en retard revient au
     * wallet du Producteur : la raison de ce crédit. Null : ce n'est pas ce cas.
     */
    private function lateCreditReason(Booking $booking): ?UgcRefundReason
    {
        if ($booking->type_contenu !== 'UGC') {
            return null;
        }

        return match (true) {
            $booking->status === BookingStatus::Expired => UgcRefundReason::CommissionPaidAfterExpiry,
            $booking->status === BookingStatus::CancelledByFace
                && $booking->cancellation_reason === Booking::ACCOUNT_DELETED_REASON => UgcRefundReason::FaceAccountDeleted,
            default => null,
        };
    }

    /**
     * Lot B10 : demande expirée à 48 h dont le paiement approuvé arrive tard. Le polling suit le
     * même chemin que le webhook (markBookingCommissionPaid, idempotent) et expose le statut
     * 'credited' (montant crédité sur le wallet) que la page de retour affiche, au lieu de
     * rester sur 'pending' tant que le webhook n'est pas arrivé.
     */
    private function reconcileLatePaymentOnClosedBooking(Booking $booking): Booking
    {
        $lateReason = $this->lateCreditReason($booking);

        if ($booking->commission_refund_reason === $lateReason) {
            $this->lastCommissionPaymentStatus = 'credited';

            return $booking;
        }

        $this->lastCommissionPaymentStatus = 'pending';

        // Paiement déjà encaissé/remboursé par un autre chemin : rien à rejouer.
        if ($booking->commission_paid_at !== null || $booking->commission_refunded_at !== null) {
            return $booking;
        }

        $transaction = FedapayPollCache::remember(
            (int) $booking->fedapay_transaction_id,
            fn () => $this->fedapayService->retrieveTransaction((int) $booking->fedapay_transaction_id),
        );

        if (FedapayService::isPaid((string) $transaction->status)) {
            $settled = $this->markBookingCommissionPaid($booking, (string) ($transaction->reference ?? 'fedapay_poll'));

            if ($settled->commission_refund_reason === $lateReason) {
                $this->lastCommissionPaymentStatus = 'credited';
            }

            return $settled;
        }

        if (in_array($transaction->status, self::TERMINAL_FAILED_STATUSES, true)) {
            $this->lastCommissionPaymentStatus = 'failed';
        }

        return $booking;
    }

    // -------------------------------------------------------------------------
    // Mission candidature hybrid per-Face settlement (ugc-8-4, escrow par-Candidature)
    // -------------------------------------------------------------------------

    /**
     * Initiate the hybrid per-Face settlement when a Producer accepts a UGC mission
     * candidature (D-8.4.e). Mirror of initiateForBooking but owner = Candidature and
     * escrow per-Candidature (mécanisme #2, PARENTLESS mission_payment_candidatures).
     *
     * Under a mission row lock + transaction: re-checks capacity (engaged + in-flight
     * reserved), creates a PARENTLESS escrow entry (Pending, montant_face_recoit =
     * faceReceives), initiates a FedaPay checkout for totalProducerPays (cash + 10 %
     * service fee), and stamps the transaction id on the entry. The candidature stays
     * `pending` — it only flips to `accepted` when the webhook confirms the payment
     * (markUgcMissionCandidaturePaid). A FedaPay failure rolls the whole transaction
     * back, so no orphan entry is left.
     *
     * Outcomes (the controller maps them, calque produit-seul accept) :
     *  - 'initiated' → 200 with checkout_url ;
     *  - 'full'      → 422 MISSION_FULL (capacité engagés + in-flight atteinte) ;
     *  - 'already'   → 422 (candidature plus pending ou déjà réglée) ;
     *  - 'commission_given_back' → 422 (commission rendue : la mission ne recrute plus).
     * Prestation dont la période est finie : PRESTATION_PERIOD_OVER (CodedValidationException).
     *
     * @return array{outcome: 'initiated', candidature: Candidature, checkout_url: string}
     *                                                                                     |array{outcome: 'full'|'already'|'commission_given_back'}
     *
     * @throws ValidationException
     */
    public function initiateForUgcMissionCandidature(Candidature $candidature): array
    {
        $candidature->loadMissing('mission', 'face');
        $mission = $candidature->mission;
        $face = $candidature->face;

        if (! $mission instanceof Mission || ! $face instanceof Face) {
            throw ValidationException::withMessages([
                'candidature' => ['Candidature invalide pour le règlement hybride.'],
            ]);
        }

        $faceRate = $this->faceEntitlementService->capabilities($face)->commissionRate;
        $pricing = new BookingPricing((int) $mission->montant_remuneration, $faceRate);

        return DB::transaction(function () use ($candidature, $mission, $pricing): array {
            // Sérialise les accepts concurrents de la même mission (capacité, calque D-2.4.d).
            /** @var Mission $lockedMission */
            $lockedMission = Mission::query()->lockForUpdate()->findOrFail($mission->id);

            /** @var Candidature $locked */
            $locked = Candidature::query()->lockForUpdate()->findOrFail($candidature->id);
            if ($locked->status !== CandidatureStatus::Pending) {
                return ['outcome' => 'already'];
            }

            if ($lockedMission->commissionGivenBack()) {
                return ['outcome' => 'commission_given_back'];
            }

            // Avant la reprise d'un paiement déjà ouvert : sa page ne se redonne pas après la période.
            $lockedMission->assertPrestationPeriodNotOver(Mission::PERIOD_OVER_ACCEPT_CONSEQUENCE);

            // Ré-initiation idempotente (double-clic avant le webhook) : la candidature a
            // déjà une entry in-flight → régénère le checkout existant, pas de 2ᵉ entry
            // (unique(candidature_id)) ni de 2ᵉ transaction FedaPay.
            /** @var MissionPaymentCandidature|null $existingEntry */
            $existingEntry = MissionPaymentCandidature::query()
                ->where('candidature_id', $locked->id)
                ->lockForUpdate()
                ->first();

            if ($existingEntry !== null) {
                if ($existingEntry->escrow_status === EscrowStatus::Pending
                    && $existingEntry->fedapay_transaction_id !== null) {
                    try {
                        $existingTransaction = $this->fedapayService->retrieveTransaction(
                            (int) $existingEntry->fedapay_transaction_id
                        );
                    } catch (\Throwable $e) {
                        Log::warning('UGC hybride: lecture FedaPay de la transaction existante échouée — règlement non initié', [
                            'candidature_id' => $locked->id,
                            'mission_id' => $mission->id,
                            'error' => $e->getMessage(),
                        ]);

                        // Même 422 que les autres pannes FedaPay ; la ValidationException
                        // fait rollback de la transaction : l'entry existante est conservée.
                        throw ValidationException::withMessages([
                            'payment' => ['Le paiement du règlement est temporairement indisponible. Veuillez réessayer.'],
                        ]);
                    }

                    if (! in_array($existingTransaction->status, self::TERMINAL_FAILED_STATUSES, true)) {
                        $regenerated = $this->fedapayService->regenerateTokenFromTransaction($existingTransaction);

                        return ['outcome' => 'initiated', 'candidature' => $locked, 'checkout_url' => $regenerated['checkout_url']];
                    }

                    // Transaction terminale (annulée/refusée/expirée) : un checkout régénéré
                    // serait mort. Même effet que markUgcMissionCandidatureFailed (entry
                    // Pending supprimée, slot in-flight libéré, candidature reste pending),
                    // sans notifier le Producteur qui réessaie activement — puis on repart
                    // sur le chemin de création d'une entry + transaction neuves. Audit de
                    // la transaction détachée (rollback avec le reste si l'initiation échoue).
                    $this->recordDetachedPayment(
                        'mission_payment_candidature',
                        $existingEntry->id,
                        (string) $existingEntry->fedapay_transaction_id,
                        (string) $existingTransaction->status,
                        0,
                        [
                            'candidature_id' => $existingEntry->candidature_id,
                            'face_id' => $existingEntry->face_id,
                            'montant_face_recoit' => $existingEntry->montant_face_recoit,
                            'reason' => 'reaccept_terminal_'.$existingTransaction->status,
                        ],
                    );
                    $existingEntry->delete();
                } else {
                    // Entry non-Pending (déjà locked/released/refunded) → candidature déjà réglée.
                    return ['outcome' => 'already'];
                }
            }

            if ($lockedMission->status !== MissionStatus::Published) {
                return ['outcome' => 'full']; // auto-fermée à capacité (Closed) ou état non engageable
            }

            // Capacité réservée = engagés + in-flight (D-8.4.e). Les engagés sont les
            // candidatures actives ; les in-flight = candidatures pending portant une entry
            // PARENTLESS escrow=Pending (un paiement initié mais pas encore confirmé).
            $engagedCount = Candidature::query()
                ->where('mission_id', $lockedMission->id)
                ->whereIn('status', [
                    CandidatureStatus::Accepted->value,
                    CandidatureStatus::Confirmed->value,
                    CandidatureStatus::InProgress->value,
                    CandidatureStatus::Completed->value,
                ])
                ->count();

            $inflightCount = Candidature::query()
                ->where('mission_id', $lockedMission->id)
                ->where('status', CandidatureStatus::Pending->value)
                ->whereHas('paymentEntry', function ($query): void {
                    $query->whereNull('mission_payment_id')
                        ->where('escrow_status', EscrowStatus::Pending->value);
                })
                ->count();

            if ($engagedCount + $inflightCount >= $lockedMission->nombre_faces_voulu) {
                return ['outcome' => 'full'];
            }

            // Entry PARENTLESS (D-8.4.a) — montant_face_recoit posé à la création (immuable).
            /** @var MissionPaymentCandidature $entry */
            $entry = MissionPaymentCandidature::create([
                'mission_payment_id' => null,
                'candidature_id' => $locked->id,
                'face_id' => $locked->face_id,
                'montant_face_recoit' => $pricing->faceReceives,
                'escrow_status' => EscrowStatus::Pending,
            ]);

            // FedaPay charge totalProducerPays (cash + 10 % frais service). L'appel HTTP est
            // VOLONTAIREMENT dans la transaction sous locks (Mission + Candidature + entry) :
            // un échec rollback tout (pas d'entry orpheline — D-8.4.e ; cleanup orphelin déféré
            // D-8.4.n). Tradeoff assumé (revue 2026-06-27, option 2) : le lock-row mission est
            // tenu le temps de l'aller-retour FedaPay — impact faible (lock par-mission, accepts
            // séquentiels par Producteur). Diverge ainsi de initiateForBooking (FedaPay hors
            // transaction sous Cache::lock) par ce choix d'atomicité. Le try/catch convertit une
            // panne FedaPay en 422 propre (au lieu d'un 500 brut) ; la ValidationException
            // propage hors de la closure ⇒ rollback ⇒ aucune entry orpheline.
            $idempotencyKey = Str::uuid()->toString();

            try {
                $result = $this->fedapayService->initiatePaymentForUgcMissionCandidature(
                    $locked,
                    $pricing->totalProducerPays,
                    $idempotencyKey,
                );
            } catch (\Throwable $e) {
                Log::warning('UGC hybride: initiation FedaPay échouée — règlement non initié', [
                    'candidature_id' => $locked->id,
                    'mission_id' => $mission->id,
                    'error' => $e->getMessage(),
                ]);

                throw ValidationException::withMessages([
                    'payment' => ['Le paiement du règlement est temporairement indisponible. Veuillez réessayer.'],
                ]);
            }

            $entry->update(['fedapay_transaction_id' => (string) $result['fedapay_transaction_id']]);

            return ['outcome' => 'initiated', 'candidature' => $locked, 'checkout_url' => $result['checkout_url']];
        });
    }

    // -------------------------------------------------------------------------
    // Mission commission (pending_payment → published) — NO FinancialEvent (D-1.5.g)
    // -------------------------------------------------------------------------

    /**
     * Initiate a FedaPay checkout for a UGC mission publication commission.
     * Idempotent (same reuse/regenerate/reset semantics as the booking path) but
     * WITHOUT any FinancialEvent (the audit trait is booking-scoped — D-1.5.g).
     *
     * @return array{mission: Mission, checkout_url: string}
     *
     * @throws ValidationException
     */
    public function initiateForMission(Mission $mission): array
    {
        $lock = Cache::lock("ugc_commission_mission_{$mission->id}", 30);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'status' => ['Un paiement est deja en cours pour cette commission.'],
            ]);
        }

        try {
            /** @var Mission $mission */
            $mission = Mission::query()->findOrFail($mission->id);

            $this->assertMissionPayable($mission);

            if ($mission->fedapay_transaction_id !== null) {
                $existing = $this->fedapayService->retrieveTransaction((int) $mission->fedapay_transaction_id);

                if (! in_array($existing->status, self::TERMINAL_FAILED_STATUSES, true)) {
                    $regenerated = $this->fedapayService->regenerateTokenFromTransaction($existing);

                    return [
                        'mission' => $mission->fresh(),
                        'checkout_url' => $regenerated['checkout_url'],
                    ];
                }

                $mission->update(['fedapay_transaction_id' => null, 'payment_initiation_key' => null]);
                $mission = $mission->fresh();
            }

            $idempotencyKey = $mission->payment_initiation_key ?: Str::uuid()->toString();
            $mission->update(['payment_initiation_key' => $idempotencyKey]);

            $result = $this->fedapayService->initiatePaymentForUgcMission($mission->fresh(), $idempotencyKey);

            return DB::transaction(function () use ($mission, $result): array {
                /** @var Mission $locked */
                $locked = Mission::query()->lockForUpdate()->findOrFail($mission->id);

                if ($locked->fedapay_transaction_id !== null) {
                    return ['mission' => $locked->fresh(), 'checkout_url' => $result['checkout_url']];
                }

                $locked->update([
                    'fedapay_transaction_id' => $result['fedapay_transaction_id'],
                    'payment_initiation_key' => null,
                ]);

                return ['mission' => $locked->fresh(), 'checkout_url' => $result['checkout_url']];
            });
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Settle an approved UGC mission commission: pending_payment → published.
     * Idempotent on `status === Published`. No FinancialEvent (D-1.5.g): audit is
     * `commission_paid_at` + `fedapay_transaction_id`. A payment landing on a
     * non-UGC or non-pending_payment mission is logged for ops and no-oped —
     * never thrown — so the webhook job is never poisoned into a retry storm.
     */
    public function markMissionCommissionPaid(Mission $mission, string $fedapayRef): Mission
    {
        return DB::transaction(function () use ($mission, $fedapayRef) {
            // Avant le verrou de la mission : la suppression du compte verrouille dans cet ordre.
            $producerDeleted = User::isDeletedProfile(Producer::class, $mission->producer_id, lock: true);

            /** @var Mission $mission */
            $mission = Mission::query()->lockForUpdate()->findOrFail($mission->id);

            if ($mission->type_mission !== MissionType::Ugc) {
                // Defense-in-depth : ce chemin ne doit JAMAIS publier une mission
                // standard (escrow). Disjonction déjà garantie par le filtre type du
                // lookup webhook — garde paranoïaque, no-op (jamais throw).
                Log::critical('UGC: settlement publication appelé sur une mission non-UGC — ignoré', [
                    'mission_id' => $mission->id,
                    'type_mission' => $mission->type_mission->value,
                    'fedapay_ref' => $fedapayRef,
                ]);

                return $mission;
            }

            if ($mission->status === MissionStatus::Published) {
                return $mission; // idempotent
            }

            // Compte du Producteur supprimé : la mission ne sort pas, l'admin rembourse. `commission_paid_at`
            // reste vide, sinon la commission compterait dans le revenu.
            if ($producerDeleted && $mission->commission_paid_at === null) {
                $this->manualRefunds->record(
                    (string) $mission->fedapay_transaction_id,
                    (int) $mission->commission_ugc,
                    $fedapayRef,
                    ['mission_id' => $mission->id],
                );
                $mission->update(['status' => MissionStatus::Closed]);

                return $mission;
            }

            // Commission déjà enregistrée : `transferred` arrive après `approved`, quand la mission a pu avancer.
            // Ce n'est pas un second paiement à rembourser.
            if ($mission->commission_paid_at !== null && $mission->status !== MissionStatus::PendingPayment) {
                return $mission;
            }

            // Mission retenue par la vérification de prix (#316) : jamais publiée avant la validation.
            // Même traitement qu'un paiement sur une mission non publiable, jamais d'exception (webhook).
            if ($mission->isHeldForPriceReview()) {
                Log::critical('UGC: paiement reçu sur une mission en vérification de prix — remboursement ops requis', [
                    'mission_id' => $mission->id,
                    'price_review_status' => $mission->price_review_status?->value,
                    'fedapay_ref' => $fedapayRef,
                ]);

                return $mission;
            }

            if ($mission->status !== MissionStatus::PendingPayment) {
                // Statut terminal : paiement arrivé sur une mission non-publiable.
                // NE PAS throw (poison webhook) — journaliser pour l'ops (refund = 2.5).
                Log::critical('UGC: paiement reçu sur une mission non-publiable — remboursement ops requis', [
                    'mission_id' => $mission->id,
                    'status' => $mission->status->value,
                    'fedapay_ref' => $fedapayRef,
                ]);

                return $mission;
            }

            $mission->update([
                'status' => MissionStatus::Published,
                'commission_paid_at' => now(),
            ]);

            Log::info('UGC mission commission paid — mission published', [
                'mission_id' => $mission->id,
                'fedapay_ref' => $fedapayRef,
            ]);

            return $mission->fresh();
        });
    }

    /**
     * Record a failed/cancelled UGC mission commission attempt (log only).
     * Status is unchanged (stays pending_payment) so the producer can retry.
     */
    public function markMissionCommissionFailed(Mission $mission, string $fedapayRef, string $reason): void
    {
        Log::info('UGC mission commission payment failed — mission stays pending_payment', [
            'mission_id' => $mission->id,
            'fedapay_ref' => $fedapayRef,
            'reason' => $reason,
            'status' => $mission->status->value,
        ]);
    }

    /**
     * Fallback reconciliation: poll FedaPay and publish if approved (webhook lag).
     */
    public function checkAndProcessMission(Mission $mission): Mission
    {
        if ($mission->status === MissionStatus::Published) {
            $this->lastCommissionPaymentStatus = 'paid';

            return $mission;
        }

        if ($mission->status !== MissionStatus::PendingPayment || ! $mission->fedapay_transaction_id) {
            $this->lastCommissionPaymentStatus = 'pending';

            return $mission;
        }

        $transaction = FedapayPollCache::remember(
            (int) $mission->fedapay_transaction_id,
            fn () => $this->fedapayService->retrieveTransaction((int) $mission->fedapay_transaction_id),
        );

        if (FedapayService::isPaid((string) $transaction->status)) {
            $this->lastCommissionPaymentStatus = 'paid';

            return $this->markMissionCommissionPaid($mission, (string) ($transaction->reference ?? 'fedapay_poll'));
        }

        $this->lastCommissionPaymentStatus = in_array($transaction->status, self::TERMINAL_FAILED_STATUSES, true)
            ? 'failed'
            : 'pending';

        return $mission;
    }

    /**
     * Dernier statut de paiement de commission calculé par checkAndProcess* (ugc-3-5 Item 3, lecture seule).
     */
    public function lastCommissionPaymentStatus(): string
    {
        return $this->lastCommissionPaymentStatus;
    }

    // -------------------------------------------------------------------------
    // Guards
    // -------------------------------------------------------------------------

    /**
     * @throws ValidationException
     */
    private function assertBookingPayable(Booking $booking): void
    {
        if ($booking->type_contenu !== 'UGC') {
            throw ValidationException::withMessages([
                'status' => ['Ce booking n\'est pas une dotation UGC.'],
            ]);
        }

        if ($booking->status !== BookingStatus::Pending) {
            throw ValidationException::withMessages([
                'status' => ['La commission de ce booking ne peut pas être payée dans son état actuel.'],
            ]);
        }

        if ($booking->hasDeletedParty()) {
            throw ValidationException::withMessages([
                'status' => [$booking->hasUgcPay()
                    ? "L'autre personne a supprimé son compte\u{00A0}: ce paiement n'est plus possible."
                    : "L'autre personne a supprimé son compte\u{00A0}: cette commission ne peut plus être payée."],
            ]);
        }

        $this->assertNotHeldForPriceReview($booking);
        $booking->assertPrestationPeriodNotOver($booking->hasUgcPay()
            ? "le paiement n'est plus possible."
            : 'la commission ne peut plus être réglée.');

        // Fenêtre de 48 h (lot B10) appliquée dès le checkout : tant que le cron n'est pas
        // passé la demande est encore Pending, mais plus payable.
        $deadline = $booking->ugcCommissionPaymentDeadline();

        if ($deadline !== null && now()->greaterThanOrEqualTo($deadline)) {
            throw ValidationException::withMessages([
                'status' => ["Le délai de 48 h pour régler {$booking->ugcDueLabel()} est dépassé : cette demande a expiré."],
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertMissionPayable(Mission $mission): void
    {
        if ($mission->type_mission !== MissionType::Ugc) {
            throw ValidationException::withMessages([
                'status' => ['Cette mission n\'est pas une dotation UGC.'],
            ]);
        }

        $this->assertNotHeldForPriceReview($mission);

        if ($mission->status !== MissionStatus::PendingPayment) {
            throw ValidationException::withMessages([
                'status' => ['La commission de cette mission ne peut pas être payée dans son état actuel.'],
            ]);
        }

        // Date limite de candidature passée : plus aucune Face ne pourrait candidater après la publication.
        $mission->assertCandidatureDeadlineNotPassed('la commission ne peut plus être réglée.');
    }

    /**
     * Demande sans preuve de prix, en attente de l'admin ou refusée (#316) : rien ne se paie avant la
     * validation, un refus ne déplace donc aucun argent (contrat C9).
     *
     * @throws CodedValidationException
     */
    private function assertNotHeldForPriceReview(Booking|Mission $owner): void
    {
        if (! $owner->isHeldForPriceReview()) {
            return;
        }

        $due = $owner instanceof Booking ? $owner->ugcDueLabel() : 'la commission';

        throw CodedValidationException::withCode(ErrorCodes::PriceReviewPending, [
            'status' => [$owner->price_review_status === PriceReviewStatus::Refused
                ? "Un administrateur a refusé cette demande\u{00A0}: corrigez-la et renvoyez-la avant de régler {$due}."
                : "Un administrateur vérifie la valeur déclarée\u{00A0}: vous pourrez régler {$due} dès qu'il aura validé la demande."],
        ]);
    }
}
