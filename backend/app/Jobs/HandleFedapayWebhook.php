<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\FaceSubscriptionStatus;
use App\Enums\FinancialEventType;
use App\Enums\MissionType;
use App\Models\Booking;
use App\Models\CommissionSupplement;
use App\Models\FaceSubscription;
use App\Models\FedapayWebhookEvent;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\MissionPayment;
use App\Models\MissionPaymentCandidature;
use App\Models\WalletTransaction;
use App\Services\Account\ManualRefundLedger;
use App\Services\BookingService;
use App\Services\FaceSubscriptionPaymentService;
use App\Services\FedapayService;
use App\Services\MissionPaymentService;
use App\Services\Ugc\CommissionSupplementPaymentService;
use App\Services\Ugc\UgcCommissionPaymentService;
use App\Services\WalletService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class HandleFedapayWebhook implements ShouldQueue
{
    use Queueable;

    /**
     * Retries cover INFRA failures (DB unavailable, schema drift during a
     * deploy window such as code-before-migrate on a new column). The
     * face-subscription and UGC settlement branches are no-throw by design
     * (log + no-op) and idempotent under replay (webhookEvent 'processed'
     * guard + first-hit-wins settlement guards). Caveat: the legacy
     * booking/mission markAsPaid paths CAN throw deterministic business
     * exceptions (booking no longer Accepted, mission missing) — those
     * retries are wasted but harmless (the throw fully rolls back its
     * transaction before any write survives, then lands in failed_jobs).
     * Without $tries, a --tries=1 worker permanently loses a paid
     * face-subscription activation on a transient failure.
     */
    public int $tries = 3;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly int $webhookEventId,
        public readonly string $eventName,
        public readonly array $payload,
    ) {}

    public function handle(BookingService $bookingService, MissionPaymentService $missionPaymentService, WalletService $walletService, FaceSubscriptionPaymentService $facePaymentService, ?UgcCommissionPaymentService $ugcPaymentService = null): void
    {
        // Resolved here rather than as a required signature param so existing
        // direct-call tests (BookingPaymentTest, MissionPaymentInitiationTest,
        // SubscriptionCancelReactivationTest) that pass 4 args keep working. Real
        // queue dispatch still injects the concrete service via method injection.
        $ugcPaymentService ??= app(UgcCommissionPaymentService::class);

        $webhookEvent = FedapayWebhookEvent::find($this->webhookEventId);

        if (! $webhookEvent || $webhookEvent->status === 'processed') {
            return;
        }

        $transactionData = $this->payload['entity'] ?? $this->payload['data'] ?? [];
        $transactionId = $transactionData['id'] ?? null;
        $fedapayRef = (string) ($transactionData['reference'] ?? $transactionId ?? '');
        // `transferred` suit `approved` : même règlement, que chaque service n'applique qu'une fois.
        $event = FedapayService::isPaidEvent($this->eventName) ? 'transaction.approved' : $this->eventName;

        if (! $transactionId) {
            Log::warning('Fedapay webhook missing transaction ID', [
                'event_name' => $this->eventName,
                'webhook_event_id' => $this->webhookEventId,
            ]);
            $this->markProcessed($webhookEvent);

            return;
        }

        // Remboursement fait à la main dans FedaPay (Producteur au compte supprimé, complément annulé) : attendu.
        if ($this->eventName === 'transaction.refunded' && app(ManualRefundLedger::class)->markRefunded((string) $transactionId)) {
            $this->markProcessed($webhookEvent);

            return;
        }

        // Try to find a Booking first
        $booking = Booking::where('fedapay_transaction_id', $transactionId)->first();

        if ($booking) {
            if ($booking->type_contenu === 'UGC') {
                // UGC commission settlement — dedicated path, no escrow (D-1.5.b).
                match ($event) {
                    'transaction.approved' => $ugcPaymentService->markBookingCommissionPaid($booking, $fedapayRef),
                    'transaction.declined', 'transaction.canceled' => $ugcPaymentService->markBookingCommissionFailed(
                        $booking,
                        $fedapayRef,
                        "Payment {$this->eventName}"
                    ),
                    // Settlement refund UGC = crédit wallet synchrone (story 2.6) ;
                    // un transaction.refunded UGC ne doit donc plus survenir. S'il
                    // arrive (geste ops manuel hors-procédure au dashboard FedaPay),
                    // on log sans régler (D-2.6.f) — surtout pas de double crédit.
                    'transaction.refunded' => Log::critical('Fedapay webhook: refund UGC inattendu — les refunds UGC se règlent désormais via wallet, vérifier ce geste ops hors-procédure', [
                        'booking_id' => $booking->id,
                        'fedapay_transaction_id' => $transactionId,
                        'transaction_status' => $transactionData['status'] ?? null,
                    ]),
                    default => Log::info('Fedapay webhook: unhandled UGC booking event', ['event' => $this->eventName]),
                };
            } else {
                // Deterministic business rejections (booking no longer payable —
                // cancelled/refused between initiation and webhook) must neither
                // burn retries nor vanish as a bare failed_jobs row: the customer
                // may have been charged on an invalid state. Escalate CRITICAL
                // and let the event be marked processed; infra exceptions
                // (PDOException: query error or deadlock) still propagate so $tries can retry them.
                try {
                    match ($event) {
                        'transaction.approved' => $bookingService->markAsPaid($booking, $fedapayRef),
                        'transaction.declined', 'transaction.canceled' => $bookingService->markPaymentFailed(
                            $booking,
                            $fedapayRef,
                            "Payment {$this->eventName}"
                        ),
                        default => Log::info('Fedapay webhook: unhandled event', ['event' => $this->eventName]),
                    };
                } catch (ValidationException|ModelNotFoundException|RuntimeException $e) {
                    if ($e instanceof \PDOException) {
                        throw $e;
                    }

                    Log::critical('Fedapay webhook: booking settlement rejected by business guard — money possibly collected on an invalid state, manual review required', [
                        'booking_id' => $booking->id,
                        'booking_status' => $booking->status->value,
                        'event_name' => $this->eventName,
                        'fedapay_transaction_id' => $transactionId,
                        'exception' => $e::class,
                        'exception_message' => $e->getMessage(),
                    ]);
                }
            }

            $this->markProcessed($webhookEvent);

            return;
        }

        // Try to find a MissionPayment
        $missionPayment = MissionPayment::where('fedapay_transaction_id', (string) $transactionId)->first();

        if ($missionPayment) {
            // Same deterministic-rejection guard as the booking branch above
            // (markAsPaid can throw RuntimeException « Mission introuvable » or
            // ModelNotFoundException) — CRITICAL + processed, never a bare
            // failed_jobs row; PDOException (query error, deadlock) still propagates for retry.
            try {
                match ($event) {
                    'transaction.approved' => $missionPaymentService->markAsPaid($missionPayment, $fedapayRef),
                    'transaction.declined', 'transaction.canceled' => Log::warning('Mission payment declined or canceled by webhook', [
                        'payment_id' => $missionPayment->id,
                        'mission_id' => $missionPayment->mission_id,
                        'producer_id' => $missionPayment->producer_id,
                        'phase' => 'webhook',
                        'remote_transaction_id' => $missionPayment->fedapay_transaction_id,
                        'event_name' => $this->eventName,
                    ]),
                    default => Log::info('Fedapay webhook: unhandled event', ['event' => $this->eventName]),
                };
            } catch (ValidationException|ModelNotFoundException|RuntimeException $e) {
                if ($e instanceof \PDOException) {
                    throw $e;
                }

                // Course webhook / réinitialisation de sélection : la row a pu être supprimée entre
                // la lecture et le règlement — si un audit de détachement existe, on rend l'argent.
                $credited = $this->creditDetached($missionPaymentService, $transactionId, $transactionData, $fedapayRef);

                if ($credited !== null) {
                    Log::warning('Fedapay webhook: sélection détachée payée — déjà crédité automatiquement au wallet du Producteur ('.$credited.' F CFA) — aucune action manuelle', [
                        'payment_id' => $missionPayment->id,
                        'fedapay_transaction_id' => $transactionId,
                        'event_name' => $this->eventName,
                    ]);
                } elseif (! app(ManualRefundLedger::class)->isRecorded((string) $transactionId)) {
                    Log::critical('Fedapay webhook: mission payment settlement rejected by business guard — money possibly collected on an invalid state, manual review required', [
                        'payment_id' => $missionPayment->id,
                        'mission_id' => $missionPayment->mission_id,
                        'producer_id' => $missionPayment->producer_id,
                        'event_name' => $this->eventName,
                        'fedapay_transaction_id' => $transactionId,
                        'exception' => $e::class,
                        'exception_message' => $e->getMessage(),
                    ]);
                }
            }

            $this->markProcessed($webhookEvent);

            return;
        }

        // Try to find a hybrid UGC mission candidature escrow entry (per-Face settlement,
        // ugc-8-4). Disjoint from the lookups above: fedapay_transaction_id is carried by
        // the ENTRY (parentless mission_payment_candidatures), not a booking/mp/mission.
        // Settlement is DEDICATED (never markAsPaid, which would close the mission and
        // reject the other pending candidatures — D-8.4.f). No-throw (markUgc* log + no-op).
        $ugcEntry = MissionPaymentCandidature::where('fedapay_transaction_id', (string) $transactionId)->first();

        if ($ugcEntry) {
            match ($event) {
                'transaction.approved' => $missionPaymentService->markUgcMissionCandidaturePaid($ugcEntry, $fedapayRef, $this->extractPaidAmount($transactionData)),
                'transaction.declined', 'transaction.canceled' => $missionPaymentService->markUgcMissionCandidatureFailed(
                    $ugcEntry,
                    "Payment {$this->eventName}"
                ),
                // Les refunds UGC se règlent on-platform (wallet/escrow), pas via FedaPay : un
                // transaction.refunded sur une entry candidature hybride = geste ops manuel
                // hors-procédure au dashboard FedaPay. On log CRITICAL (l'escrow reste Locked →
                // risque de double-paiement à la complétion) — parité booking :86 / mission :176.
                'transaction.refunded' => Log::critical('Fedapay webhook: refund UGC inattendu sur une entry candidature hybride — escrow non réconcilié, vérifier ce geste ops hors-procédure', [
                    'entry_id' => $ugcEntry->id,
                    'candidature_id' => $ugcEntry->candidature_id,
                    'fedapay_transaction_id' => $transactionId,
                    'transaction_status' => $transactionData['status'] ?? null,
                ]),
                default => Log::info('Fedapay webhook: unhandled UGC mission candidature event', ['event' => $this->eventName]),
            };

            // Place détachée entre la lecture et le règlement (retrait, compte supprimé) alors que le
            // paiement est approuvé : le chemin des paiements détachés, plus bas, rend l'argent.
            if ($event !== 'transaction.approved' || $ugcEntry->fresh() !== null) {
                $this->markProcessed($webhookEvent);

                return;
            }
        }

        if (str_starts_with($this->eventName, 'transaction.')) {
            // Try to find a UGC mission (publication commission). Disjoint from the
            // MissionPayment lookup above: a UGC mission has no MissionPayment row,
            // and a standard mission has no missions.fedapay_transaction_id (D-1.5.d).
            // Kept inside the transaction.* guard so a payout.* event cannot match a
            // mission by id collision (payouts fall through to the withdrawal lookup).
            $ugcMission = Mission::where('fedapay_transaction_id', $transactionId)
                ->where('type_mission', MissionType::Ugc)
                ->first();

            if ($ugcMission) {
                match ($event) {
                    'transaction.approved' => $ugcPaymentService->markMissionCommissionPaid($ugcMission, $fedapayRef),
                    'transaction.declined', 'transaction.canceled' => $ugcPaymentService->markMissionCommissionFailed(
                        $ugcMission,
                        $fedapayRef,
                        "Payment {$this->eventName}"
                    ),
                    // Settlement refund UGC = crédit wallet synchrone (story 2.6) ;
                    // un transaction.refunded UGC ne doit donc plus survenir. S'il
                    // arrive (geste ops manuel hors-procédure au dashboard FedaPay),
                    // on log sans régler (D-2.6.f) — surtout pas de double crédit.
                    'transaction.refunded' => Log::critical('Fedapay webhook: refund UGC inattendu — les refunds UGC se règlent désormais via wallet, vérifier ce geste ops hors-procédure', [
                        'mission_id' => $ugcMission->id,
                        'fedapay_transaction_id' => $transactionId,
                        'transaction_status' => $transactionData['status'] ?? null,
                    ]),
                    default => Log::info('Fedapay webhook: unhandled UGC mission event', ['event' => $this->eventName]),
                };

                $this->markProcessed($webhookEvent);

                return;
            }

            // Complément de commission dû après une sous-déclaration prouvée (#318). Règlement
            // no-throw et idempotent sous verrou : `transferred` (ramené à `approved`) ou un webhook
            // rejoué ne crédite rien deux fois.
            $supplement = CommissionSupplement::where('fedapay_transaction_id', (string) $transactionId)->first();

            if ($supplement) {
                $supplementPayments = app(CommissionSupplementPaymentService::class);

                match ($event) {
                    'transaction.approved' => $supplementPayments->markPaid($supplement, $fedapayRef),
                    'transaction.declined', 'transaction.canceled' => $supplementPayments->markFailed(
                        $supplement,
                        $fedapayRef,
                        "Payment {$this->eventName}"
                    ),
                    'transaction.refunded' => Log::critical('Fedapay webhook: remboursement inattendu d\'un complément de commission — geste hors procédure, vérifier', [
                        'commission_supplement_id' => $supplement->id,
                        'fedapay_transaction_id' => $transactionId,
                        'transaction_status' => $transactionData['status'] ?? null,
                    ]),
                    default => Log::info('Fedapay webhook: unhandled commission supplement event', ['event' => $this->eventName]),
                };

                $this->markProcessed($webhookEvent);

                return;
            }

            // Try to find a FaceSubscription (annual premium payment).
            // resolveFaceSubscription() does a two-step lookup: primary by
            // provider_reference (happy path), fallback by
            // custom_metadata.face_subscription_id (recovery for the AC #6bis
            // remote-success/local-finalize-failure mode).
            $faceSubscription = $this->resolveFaceSubscription((string) $transactionId, $transactionData);

            if ($faceSubscription) {
                $providerReference = (string) $transactionId;

                match ($event) {
                    'transaction.approved' => $facePaymentService->markAsPaid(
                        $faceSubscription,
                        $fedapayRef,
                        $this->extractPaidAmount($transactionData),
                        $this->payload,
                        $providerReference,
                    ),
                    'transaction.declined', 'transaction.canceled' => $facePaymentService->markAsFailed(
                        $faceSubscription,
                        $fedapayRef,
                        "Payment {$this->eventName}",
                        $providerReference,
                    ),
                    'transaction.refunded' => Log::critical('Fedapay webhook: face subscription refund/transfer requires manual admin review', [
                        'event' => $this->eventName,
                        'face_subscription_id' => $faceSubscription->id,
                        'face_id' => $faceSubscription->face_id,
                        'fedapay_transaction_id' => $transactionId,
                    ]),
                    default => Log::info('Fedapay webhook: unhandled event for face subscription', [
                        'event' => $this->eventName,
                        'face_subscription_id' => $faceSubscription->id,
                    ]),
                };

                $this->markProcessed($webhookEvent);

                return;
            }
        }

        // Try to find a withdrawal FinancialEvent (payout.sent / payout.failed)
        $financialEvent = FinancialEvent::where('fedapay_ref', (string) $transactionId)
            ->where('type', FinancialEventType::Withdrawal)
            ->first();

        if ($financialEvent) {
            $this->handlePayoutWebhook($financialEvent, $walletService);
            $this->markProcessed($webhookEvent);

            return;
        }

        // Money collected on a transaction nothing is attached to any more (detached cash
        // selection / deleted hybrid escrow entry, or unknown): never auto-settled — escalate
        // CRITICAL with the detachment audit (if any) so an admin reconciles manually.
        if (FedapayService::isPaidEvent($this->eventName)) {
            $detachment = FinancialEvent::where('fedapay_ref', (string) $transactionId)
                ->where('type', FinancialEventType::PaymentDetached)
                ->first();

            // Paiement détaché (sélection cash ou escrow hybride) puis payé : on rend l'argent au
            // Producteur (montant réellement débité, issu de l'événement signé) — idempotent. La
            // sélection détachée n'est JAMAIS réglée.
            $credited = $this->creditDetached($missionPaymentService, $transactionId, $transactionData, $fedapayRef);

            if ($credited !== null) {
                Log::warning('Fedapay webhook: paiement reçu pour une transaction détachée — déjà crédité automatiquement au wallet du Producteur ('.$credited.' F CFA) — aucune action manuelle', [
                    'transaction_id' => $transactionId,
                    'event_name' => $this->eventName,
                    'producer_wallet_credited_amount' => $credited,
                ]);
            } elseif (! app(ManualRefundLedger::class)->isRecorded((string) $transactionId)) {
                // (sinon : Producteur au compte supprimé, ManualRefundLedger a déjà alerté l'admin)
                Log::critical('Fedapay webhook: paiement reçu pour une transaction détachée ou inconnue — argent encaissé, rien de réglé, réconciliation manuelle requise', [
                    'transaction_id' => $transactionId,
                    'event_name' => $this->eventName,
                    'transaction_status' => $transactionData['status'] ?? null,
                    'detachment_audit_found' => $detachment !== null,
                    'detachment_audit' => $detachment === null ? null : [
                        'financial_event_id' => $detachment->id,
                        'status' => $detachment->status,
                        'metadata' => $detachment->metadata,
                    ],
                ]);
            }
        }

        Log::warning('Fedapay webhook: no booking, mission payment or withdrawal found for transaction', [
            'transaction_id' => $transactionId,
            'event_name' => $this->eventName,
        ]);

        $this->markProcessed($webhookEvent);
    }

    private function handlePayoutWebhook(FinancialEvent $financialEvent, WalletService $walletService): void
    {
        /** @var array<string, mixed> $metadata */
        $metadata = is_array($financialEvent->metadata) ? $financialEvent->metadata : [];
        $walletTransactionId = isset($metadata['wallet_transaction_id']) ? (int) $metadata['wallet_transaction_id'] : null;
        $userId = isset($metadata['user_id']) ? (int) $metadata['user_id'] : null;

        if ($walletTransactionId === null || $userId === null) {
            Log::warning('Fedapay payout webhook: missing metadata on FinancialEvent', [
                'financial_event_id' => $financialEvent->id,
                'event_name' => $this->eventName,
            ]);

            return;
        }

        $walletTx = WalletTransaction::find($walletTransactionId);

        if (! $walletTx || $walletTx->status !== 'pending') {
            return;
        }

        match ($this->eventName) {
            'payout.sent' => $walletTx->update(['status' => 'completed']),
            'payout.failed' => DB::transaction(function () use ($walletTx, $userId, $financialEvent, $walletService): void {
                $walletTx->update(['status' => 'failed']);
                $walletService->creditDirect(
                    userId: $userId,
                    amount: $financialEvent->amount,
                    description: "Remboursement retrait échoué — ref #{$financialEvent->fedapay_ref}",
                );
                Log::info('Fedapay payout failed — balance refunded', [
                    'user_id' => $userId,
                    'amount' => $financialEvent->amount,
                ]);
            }),
            default => Log::info('Fedapay payout webhook: unhandled event', ['event' => $this->eventName]),
        };
    }

    private function markProcessed(FedapayWebhookEvent $webhookEvent): void
    {
        $webhookEvent->update([
            'status' => 'processed',
            'processed_at' => now(),
        ]);
    }

    /**
     * Resolve the FaceSubscription this webhook belongs to. Two-step lookup:
     *
     * 1. Primary — match by face_subscriptions.provider_reference (the happy
     *    path; provider_reference is written by FaceSubscriptionPaymentService::
     *    finalizePendingWithRetry after Fedapay confirms the transaction id).
     * 2. Fallback — if the primary misses, inspect Fedapay's custom_metadata
     *    (embedded by FedapayService::initiatePaymentForFaceSubscription) and
     *    resolve by face_subscription_id when `type === 'face_subscription'`.
     *    The fallback only matches pending rows with a NULL provider_reference,
     *    so it cannot collide with the primary path. See AC #12bis.
     *
     * Returns null if neither lookup matches; the caller falls through to the
     * "no booking, mission payment or withdrawal found" warning.
     *
     * @param  array<string, mixed>  $transactionData
     */
    private function resolveFaceSubscription(string $transactionId, array $transactionData): ?FaceSubscription
    {
        $primary = FaceSubscription::query()
            ->where('provider_reference', $transactionId)
            ->first();

        if ($primary) {
            return $primary;
        }

        $customMetadata = data_get($transactionData, 'custom_metadata', []);

        if (! is_array($customMetadata)) {
            return null;
        }

        if (($customMetadata['type'] ?? null) !== 'face_subscription') {
            return null;
        }

        $faceSubscriptionId = $customMetadata['face_subscription_id'] ?? null;

        if (! is_int($faceSubscriptionId) && ! (is_string($faceSubscriptionId) && ctype_digit($faceSubscriptionId))) {
            return null;
        }

        $fallback = FaceSubscription::query()
            ->whereKey((int) $faceSubscriptionId)
            ->whereNull('provider_reference')
            ->first();

        if ($fallback && ! $this->canResolveFaceSubscriptionFallback($fallback)) {
            return null;
        }

        if ($fallback) {
            $rowMetadata = is_array($fallback->metadata) ? $fallback->metadata : [];
            $webhookIdempotencyKey = $customMetadata['idempotency_key'] ?? null;
            $rowIdempotencyKey = $rowMetadata['idempotency_key'] ?? null;

            if (! is_string($webhookIdempotencyKey) || ! is_string($rowIdempotencyKey) || $webhookIdempotencyKey !== $rowIdempotencyKey) {
                Log::critical('Fedapay webhook: face subscription fallback idempotency mismatch — possible corruption, forged webhook, or unanticipated race', [
                    'face_subscription_id' => $fallback->id,
                    'fedapay_transaction_id' => $transactionId,
                    'webhook_event_id' => $this->webhookEventId,
                ]);

                return null;
            }
        }

        if ($fallback) {
            Log::warning('Fedapay webhook: face subscription resolved via custom_metadata fallback', [
                'face_subscription_id' => $fallback->id,
                'fedapay_transaction_id' => $transactionId,
                'webhook_event_id' => $this->webhookEventId,
            ]);
        }

        return $fallback;
    }

    private function canResolveFaceSubscriptionFallback(FaceSubscription $subscription): bool
    {
        if ($subscription->status === FaceSubscriptionStatus::PendingPayment) {
            return true;
        }

        if ($subscription->status !== FaceSubscriptionStatus::Failed || ! FedapayService::isPaidEvent($this->eventName)) {
            return false;
        }

        $metadata = is_array($subscription->metadata) ? $subscription->metadata : [];

        return ($metadata['cancellation_source'] ?? null) === 'user_self_cancel'
            || ($metadata['stale_pending_reason'] ?? null) === 'auto_failed_by_cron';
    }

    /**
     * Defensive coercion for Fedapay-supplied `amount` payload values. Returns
     * null on any parse failure (negative, float with decimals, "NaN",
     * non-numeric, missing) so the payment service can refuse activation.
     *
     * Closes FP-1.1 deferred-work item at deferred-work.md:256.
     *
     * @param  array<string, mixed>  $transactionData
     */
    /**
     * Late approval of a detached payment: credits the Producer (idempotent) from the signed amount.
     *
     * @param  array<string, mixed>  $transactionData
     * @return int|null amount credited (now or earlier), null when nothing could be credited
     */
    private function creditDetached(MissionPaymentService $missionPaymentService, mixed $transactionId, array $transactionData, string $fedapayRef): ?int
    {
        if (! FedapayService::isPaidEvent($this->eventName)) {
            return null;
        }

        return $missionPaymentService->creditDetachedPayment(
            (string) $transactionId,
            fn (): ?int => $this->extractPaidAmount($transactionData),
            $fedapayRef,
        );
    }

    private function extractPaidAmount(array $transactionData): ?int
    {
        $raw = $transactionData['amount'] ?? null;
        $stringValue = (! is_bool($raw) && is_scalar($raw)) ? (string) $raw : '';

        if ($stringValue !== '' && preg_match('/^\d+$/', $stringValue) === 1) {
            $intValue = (int) $stringValue;

            if ($intValue > 0) {
                return $intValue;
            }
        }

        Log::warning('Fedapay webhook: paid_amount fallback used', [
            'raw' => $raw,
            'fedapay_event_id' => $this->webhookEventId,
        ]);

        return null;
    }
}
