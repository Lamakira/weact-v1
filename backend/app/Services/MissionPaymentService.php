<?php

declare(strict_types=1);

namespace App\Services;

use App\Concerns\RecordsFinancialEvent;
use App\Enums\AttendanceStatus;
use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\FaceSubscriptionTier;
use App\Enums\FinancialEventType;
use App\Enums\MissionPaymentStatus;
use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Enums\PlaceClosedReason;
use App\Enums\WalletCreditMotif;
use App\Exceptions\MissionPaymentInitiationException;
use App\Exceptions\UgcPlaceRefundFailed;
use App\Mail\CandidatureAcceptedMail;
use App\Mail\CandidatureNotSelectedMail;
use App\Mail\FaceConfirmationExpiredMail;
use App\Mail\FaceSelectedMail;
use App\Mail\MissionCompletedMail;
use App\Mail\MissionFaceUnconfirmedMail;
use App\Mail\MissionPaymentConfirmedMail;
use App\Mail\MissionPlaceFreedMail;
use App\Mail\MissionSelectionExpiredMail;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Conversation;
use App\Models\Face;
use App\Models\FinancialEvent;
use App\Models\ImageContract;
use App\Models\Mission;
use App\Models\MissionPayment;
use App\Models\MissionPaymentCandidature;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\User;
use App\Services\Account\ManualRefundLedger;
use App\Support\FedapayPollCache;
use App\Support\PrestationRenounceText;
use App\ValueObjects\BookingPricing;
use App\ValueObjects\MissionPricing;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MissionPaymentService
{
    use RecordsFinancialEvent;

    private const MISSION_PAYMENT_LOCK_TTL_SECONDS = 120;

    /** Raisons d'un paiement détaché par la suppression d'un compte : jamais de « réessayez » au Producteur. */
    public const FACE_ACCOUNT_DELETED = 'face_account_deleted';

    public const PRODUCER_ACCOUNT_DELETED = 'producer_account_deleted';

    public function __construct(
        private readonly FedapayService $fedapayService,
        private readonly WalletService $walletService,
        private readonly FaceEntitlementService $faceEntitlementService,
        private readonly ManualRefundLedger $manualRefunds,
    ) {}

    /**
     * Confirm face selection, initiate the external checkout, then finalize local state.
     *
     * @param  string[]  $candidatureUuids
     * @return array{payment: MissionPayment, checkout_url: ?string}
     *
     * @throws ValidationException
     */
    public function confirmAndInitiatePayment(Mission $mission, array $candidatureUuids): array
    {
        return $this->withMissionPaymentLock($mission, function () use ($mission, $candidatureUuids): array {
            $existingPayment = $this->resolveResumablePayment($mission);

            if ($existingPayment instanceof MissionPayment) {
                // Lot B1 — l'échéance de 24 h est stricte (created_at) : reprendre le checkout ne la repousse pas.
                if (now()->greaterThanOrEqualTo($this->selectionExpiresAt($existingPayment))) {
                    $outcome = $this->settleOrResetPendingSelection(
                        $existingPayment,
                        'selection_payment_expired',
                        respectOpenCheckout: false,
                        callerHoldsLock: true,
                    );

                    if ($outcome === self::SELECTION_SETTLED) {
                        return ['payment' => $existingPayment->fresh() ?? $existingPayment, 'checkout_url' => null];
                    }

                    if ($outcome === self::SELECTION_REFUNDED) {
                        throw $this->selectionRefunded();
                    }

                    if ($outcome === self::SELECTION_RESET) {
                        throw ValidationException::withMessages([
                            'candidature_ids' => ['Le délai de 24 h pour payer cette sélection est dépassé : elle a été annulée. Refaites votre sélection.'],
                        ]);
                    }

                    if ($outcome === self::SELECTION_UNVERIFIABLE) {
                        throw ValidationException::withMessages([
                            'candidature_ids' => ['Impossible de vérifier le paiement pour le moment, réessayez dans quelques minutes.'],
                        ]);
                    }
                }

                try {
                    $resumed = $this->initiatePayment($existingPayment);
                } catch (\Throwable $e) {
                    // Resume path normalizes every failure (including ValidationException
                    // from stale payment state) into a single MissionPaymentInitiationException
                    // envelope, so the SPA has one response shape to parse for "resume failed".
                    $this->handleResumeInitiationFailure($existingPayment, $e);
                }

                // Sans lien de paiement : il était déjà payé.
                if ($resumed['checkout_url'] === null && ! MissionPayment::query()->whereKey($existingPayment->id)->exists()) {
                    throw $this->selectionRefunded();
                }

                return $resumed;
            }

            $preparedPayment = $this->prepareSelectionForPayment($mission, $candidatureUuids);
            $remotePayment = null;

            try {
                $remotePayment = $this->requestHostedCheckout($preparedPayment);
                $payment = $this->finalizePreparedPayment($preparedPayment, $remotePayment);
            } catch (\Throwable $e) {
                $this->handleInitiationFailure($preparedPayment, $remotePayment, $e);
            }

            return [
                'payment' => $payment,
                'checkout_url' => $remotePayment['checkout_url'],
            ];
        });
    }

    private function selectionRefunded(): ValidationException
    {
        return ValidationException::withMessages(['candidature_ids' => [self::SELECTION_REFUNDED_MESSAGE]]);
    }

    /**
     * Prepare the mission payment row + escrow stubs before external checkout initiation.
     *
     * Candidature statuses are NOT mutated here (FIX-20.1). They remain `Pending`
     * until the FedaPay webhook confirms the payment, at which point
     * `applySelectionOutcomesOnPaid` transitions selected → `Accepted`,
     * non-selected → `Rejected`, and provisions each Conversation row.
     *
     * @param  string[]  $candidatureUuids
     *
     * @throws ValidationException
     */
    private function prepareSelectionForPayment(Mission $mission, array $candidatureUuids): MissionPayment
    {
        return DB::transaction(function () use ($mission, $candidatureUuids): MissionPayment {
            /** @var Mission $mission */
            $mission = Mission::lockForUpdate()->findOrFail($mission->id);

            // Une mission UGC accepte et paie ses places une par une : jamais de sélection de tournage.
            if ($mission->status !== MissionStatus::Published || $mission->type_mission === MissionType::Ugc) {
                throw ValidationException::withMessages([
                    'mission' => ['Cette mission ne peut pas recevoir de sélection dans son état actuel.'],
                ]);
            }

            $requestedUuids = array_values(array_unique($candidatureUuids));

            $candidatures = Candidature::whereIn('uuid', $requestedUuids)
                ->where('mission_id', $mission->id)
                ->with('face.activeSubscription')
                ->lockForUpdate()
                ->get()
                ->keyBy('uuid');

            $invalidUuids = [];

            foreach ($requestedUuids as $candidatureUuid) {
                /** @var Candidature|null $candidature */
                $candidature = $candidatures->get($candidatureUuid);

                if (! $candidature
                    || $candidature->status !== CandidatureStatus::Pending
                    || User::isDeletedProfile(Face::class, $candidature->face_id)) {
                    $invalidUuids[] = $candidatureUuid;
                }
            }

            if ($invalidUuids !== []) {
                throw ValidationException::withMessages([
                    'candidature_ids' => [
                        'Certaines candidatures sont invalides ou ne sont plus en attente pour cette mission.',
                    ],
                ]);
            }

            /** @var \Illuminate\Support\Collection<int, Candidature> $selectedCandidatures */
            $selectedCandidatures = collect($requestedUuids)
                ->map(fn (string $candidatureUuid): Candidature => $candidatures->get($candidatureUuid));

            $pricing = new MissionPricing($mission->budget, $selectedCandidatures->count());

            // FP-3.1b — resolve each selected Face's commission rate by HER tier and
            // compute her individual net amount. The producer side stays global
            // (pricing); the Face side is the sum of per-Face commissions, never a
            // uniform split.
            $commissionFacesTotal = 0;
            $montantTotalFaces = 0;
            $entriesData = [];

            foreach ($selectedCandidatures as $candidature) {
                /** @var Face $face */
                $face = $candidature->face;
                $faceRate = $this->faceEntitlementService->capabilities($face)->commissionRate;
                $faceCommission = (int) round($pricing->budgetParFace * $faceRate);
                $montantFaceRecoit = $pricing->budgetParFace - $faceCommission;

                $commissionFacesTotal += $faceCommission;
                $montantTotalFaces += $montantFaceRecoit;

                $entriesData[] = [
                    'candidature_id' => $candidature->id,
                    'face_id' => $candidature->face_id,
                    'montant_face_recoit' => $montantFaceRecoit,
                ];
            }

            /** @var MissionPayment $payment */
            $payment = MissionPayment::create([
                'mission_id' => $mission->id,
                'producer_id' => $mission->producer_id,
                'nombre_faces_retenues' => $selectedCandidatures->count(),
                'budget_par_face' => $pricing->budgetParFace,
                'montant_sous_total' => $pricing->sousTotal,
                'commission_producteur' => $pricing->commissionProducteur,
                'montant_total_producteur' => $pricing->montantTotalProducteur,
                'commission_faces_total' => $commissionFacesTotal,
                'montant_total_faces' => $montantTotalFaces,
                'status' => MissionPaymentStatus::Pending,
            ]);

            foreach ($entriesData as $entryData) {
                MissionPaymentCandidature::create([
                    'mission_payment_id' => $payment->id,
                    'candidature_id' => $entryData['candidature_id'],
                    'face_id' => $entryData['face_id'],
                    'montant_face_recoit' => $entryData['montant_face_recoit'],
                    'escrow_status' => EscrowStatus::Pending,
                ]);
            }

            $mission->update(['status' => MissionStatus::PendingPayment]);

            /** @var MissionPayment $freshPayment */
            $freshPayment = $payment->fresh();

            return $freshPayment;
        });
    }

    /**
     * @return array{fedapay_transaction_id: int, checkout_url: string}
     */
    protected function requestHostedCheckout(MissionPayment $payment): array
    {
        return $this->fedapayService->initiatePaymentForMission(
            $payment,
            Str::uuid()->toString(),
        );
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws ValidationException
     */
    private function withMissionPaymentLock(Mission $mission, callable $callback): mixed
    {
        $lock = Cache::lock("mission_payment_{$mission->id}", self::MISSION_PAYMENT_LOCK_TTL_SECONDS);

        try {
            return $lock->block(5, $callback);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'status' => ['Un paiement est deja en cours pour cette mission.'],
            ]);
        } finally {
            optional($lock)->release();
        }
    }

    private function resolveResumablePayment(Mission $mission): ?MissionPayment
    {
        /** @var Mission $freshMission */
        $freshMission = Mission::query()
            ->with('payment')
            ->findOrFail($mission->id);

        $payment = $freshMission->payment;

        if (
            ! $payment instanceof MissionPayment
            || $freshMission->status !== MissionStatus::PendingPayment
            || $payment->status !== MissionPaymentStatus::Pending
        ) {
            return null;
        }

        return $payment;
    }

    /**
     * @throws MissionPaymentInitiationException
     */
    private function handleResumeInitiationFailure(MissionPayment $payment, \Throwable $exception): never
    {
        Log::error('Mission payment resume failed', [
            'payment_id' => $payment->id,
            'mission_id' => $payment->mission_id,
            'producer_id' => $payment->producer_id,
            'phase' => 'resume',
            'remote_transaction_id' => $payment->fedapay_transaction_id,
            'error_class' => $exception::class,
            'error_message' => $exception->getMessage(),
        ]);

        throw new MissionPaymentInitiationException(
            'Le paiement de la mission n\'a pas pu être initialisé. Veuillez réessayer.',
            previous: $exception,
        );
    }

    /**
     * @param  array{fedapay_transaction_id: int, checkout_url: string}  $remotePayment
     */
    protected function finalizePreparedPayment(MissionPayment $payment, array $remotePayment): MissionPayment
    {
        return DB::transaction(function () use ($payment, $remotePayment): MissionPayment {
            /** @var MissionPayment $lockedPayment */
            $lockedPayment = MissionPayment::lockForUpdate()->findOrFail($payment->id);

            if ($lockedPayment->status !== MissionPaymentStatus::Pending) {
                throw ValidationException::withMessages([
                    'status' => ['Ce paiement ne peut pas être initié dans son état actuel.'],
                ]);
            }

            $lockedPayment->update([
                'fedapay_transaction_id' => $remotePayment['fedapay_transaction_id'],
            ]);

            /** @var MissionPayment $freshPayment */
            $freshPayment = $lockedPayment->fresh();

            return $freshPayment;
        });
    }

    /**
     * @param  array{fedapay_transaction_id: int, checkout_url: string}|null  $remotePayment
     *
     * @throws MissionPaymentInitiationException
     */
    private function handleInitiationFailure(MissionPayment $payment, ?array $remotePayment, \Throwable $exception): never
    {
        $compensationAttempted = false;
        $compensationFailed = null;
        $remoteTransactionId = $remotePayment['fedapay_transaction_id'] ?? null;
        $paymentId = $payment->id;
        $missionId = $payment->mission_id;
        $producerId = $payment->producer_id;
        $hasPersistedTransactionId = $this->hasPersistedTransactionId($paymentId);
        $needsCompensation = $remotePayment === null || ! $hasPersistedTransactionId;

        // Failure phase: encodes where in the confirm/initiate workflow the throw happened,
        // so operators can map the log line to the affected DB rows without reading the source.
        $phase = match (true) {
            $remotePayment === null => 'request_checkout',
            ! $hasPersistedTransactionId => 'finalize_local',
            default => 'post_finalize',
        };

        if ($needsCompensation) {
            $compensationAttempted = true;

            try {
                $this->compensateFailedPreparation($payment);
            } catch (\Throwable $compensationException) {
                $compensationFailed = $compensationException;
            }
        }

        $compensationOutcome = match (true) {
            ! $compensationAttempted => 'skipped',
            $compensationFailed !== null => 'failed',
            default => 'succeeded',
        };

        Log::error('Mission payment initiation failed', [
            'payment_id' => $paymentId,
            'mission_id' => $missionId,
            'producer_id' => $producerId,
            'phase' => $phase,
            'remote_transaction_id' => $remoteTransactionId,
            'needs_compensation' => $needsCompensation,
            'compensation_attempted' => $compensationAttempted,
            'compensation_failed' => $compensationFailed !== null,
            'compensation_outcome' => $compensationOutcome,
            'manual_recovery_required' => $remoteTransactionId !== null && $needsCompensation,
            'error_class' => $exception::class,
            'error_message' => $exception->getMessage(),
        ]);

        if ($compensationFailed instanceof \Throwable) {
            Log::error('Mission payment compensation failed after initiation error', [
                'payment_id' => $paymentId,
                'mission_id' => $missionId,
                'producer_id' => $producerId,
                'phase' => 'compensate',
                'remote_transaction_id' => $remoteTransactionId,
                'original_error_class' => $exception::class,
                'original_error_message' => $exception->getMessage(),
                'compensation_error_class' => $compensationFailed::class,
                'compensation_error_message' => $compensationFailed->getMessage(),
            ]);
        }

        throw new MissionPaymentInitiationException(
            'Le paiement de la mission n\'a pas pu être initialisé. Veuillez réessayer.',
            previous: $exception,
        );
    }

    private function hasPersistedTransactionId(int $paymentId): bool
    {
        return MissionPayment::query()
            ->whereKey($paymentId)
            ->whereNotNull('fedapay_transaction_id')
            ->exists();
    }

    protected function compensateFailedPreparation(MissionPayment $preparedPayment): void
    {
        DB::transaction(function () use ($preparedPayment): void {
            /** @var MissionPayment|null $payment */
            $payment = MissionPayment::lockForUpdate()->find($preparedPayment->id);

            if (! $payment || $payment->fedapay_transaction_id !== null) {
                return;
            }

            /** @var Mission|null $mission */
            $mission = Mission::lockForUpdate()->find($payment->mission_id);

            if ($mission && $mission->status === MissionStatus::PendingPayment) {
                $mission->update(['status' => MissionStatus::Published]);
            }

            $payment->delete();
        });
    }

    /**
     * @param  list<array{userId: ?int, type: string, data: array<string, mixed>}>  $notifications
     */
    private function dispatchSelectionNotifications(array $notifications): void
    {
        foreach ($notifications as $notification) {
            $this->notifySafely(
                userId: $notification['userId'],
                type: $notification['type'],
                data: $notification['data'],
            );
        }
    }

    /**
     * Initiate FedaPay checkout for a mission payment.
     * Idempotent: regenerates URL if transaction exists and is not failed.
     *
     * @return array{payment: MissionPayment, checkout_url: ?string}
     *
     * @throws ValidationException
     */
    public function initiatePayment(MissionPayment $payment): array
    {
        return DB::transaction(function () use ($payment): array {
            /** @var MissionPayment $payment */
            $payment = MissionPayment::lockForUpdate()->findOrFail($payment->id);

            // Idempotent: if transaction exists and not in failed state, regenerate URL
            if ($payment->fedapay_transaction_id !== null) {
                $existing = $this->fedapayService->retrieveTransaction((int) $payment->fedapay_transaction_id);

                if (FedapayService::isPaid((string) $existing->status)) {
                    // Self-healing: the FedaPay webhook never landed (or is delayed) but the
                    // remote side says the transaction is approved. We reconcile local state
                    // here, nested inside initiatePayment()'s DB::transaction and
                    // withMissionPaymentLock()'s cache lock.
                    //
                    // ⚠️ REQUIRES QUEUE_CONNECTION=database (or sync).
                    // markAsPaid() fans out N+1 Notification::create() calls which can
                    // dispatch model-observer jobs. With a non-DB queue driver (redis, sqs),
                    // those jobs could be consumed by a worker before the outer transaction
                    // commits, racing against the not-yet-visible rows. Switching the queue
                    // driver requires moving this self-healing path outside the cache lock
                    // (e.g., return a "needs_reconcile" flag and let the controller call
                    // markAsPaid() after the lock is released).
                    $paidPayment = $this->markAsPaid(
                        $payment,
                        (string) ($existing->reference ?? $payment->fedapay_transaction_id)
                    );

                    return ['payment' => $paidPayment, 'checkout_url' => null];
                }

                if (! in_array($existing->status, FedapayService::TERMINAL_FAILED_STATUSES, true)) {
                    /** @var object{url:string} $tokenObj */
                    $tokenObj = $existing->generateToken();

                    // Reprise du checkout : on « touche » la row — updated_at sert d'ancre de dernière
                    // reprise pour le seuil de 24 h (voir assessCashCheckout).
                    $payment->touch();

                    return ['payment' => $payment, 'checkout_url' => $tokenObj->url];
                }

                // Audit AVANT de détacher la transaction morte (réconciliation si elle était payée plus tard).
                $this->recordDetachedPayment(
                    'mission_payment',
                    $payment->id,
                    (string) $payment->fedapay_transaction_id,
                    (string) $existing->status,
                    (int) $payment->montant_total_producteur,
                    ['mission_id' => $payment->mission_id, 'producer_id' => $payment->producer_id, 'reason' => 'resume_terminal_transaction'],
                );
                $this->clearTerminalTransaction($payment);
            }

            if ($payment->status !== MissionPaymentStatus::Pending) {
                throw ValidationException::withMessages([
                    'status' => ['Ce paiement ne peut pas être initié dans son état actuel.'],
                ]);
            }

            $idempotencyKey = Str::uuid()->toString();
            $result = $this->fedapayService->initiatePaymentForMission($payment, $idempotencyKey);

            $payment->update(['fedapay_transaction_id' => $result['fedapay_transaction_id']]);

            /** @var MissionPayment $freshPayment */
            $freshPayment = $payment->fresh();

            return ['payment' => $freshPayment, 'checkout_url' => $result['checkout_url']];
        });
    }

    /**
     * Drop a dead (canceled/declined/expired/refunded) FedaPay transaction from a
     * still-Pending cash selection payment, called from the payment-status self-heal
     * when FedaPay's own API (never the browser hint) reports a terminal status.
     *
     * Same transition `initiatePayment()` applies on a resume: the payment row stays
     * Pending but loses its transaction id, so the status endpoint reports it as
     * non-trackable and the SPA offers « reconfirmer votre sélection » (which resumes
     * this very row with a fresh checkout). The webhook itself only logs a declined
     * mission payment — there is no failed-state transition to reuse.
     *
     * Idempotent and race-safe: no-op unless the row is still Pending AND still
     * carries the transaction id that was observed terminal.
     */
    public function releaseTerminalTransaction(MissionPayment $payment, int $observedTransactionId, ?string $observedStatus = null): MissionPayment
    {
        return DB::transaction(function () use ($payment, $observedTransactionId, $observedStatus): MissionPayment {
            /** @var MissionPayment $locked */
            $locked = MissionPayment::lockForUpdate()->findOrFail($payment->id);

            if (
                $locked->status === MissionPaymentStatus::Pending
                && $locked->fedapay_transaction_id !== null
                && (int) $locked->fedapay_transaction_id === $observedTransactionId
            ) {
                // Audit BEFORE detaching: if this transaction is paid later the webhook
                // finds no row — ops reconciles from this record.
                $this->recordDetachedPayment(
                    'mission_payment',
                    $locked->id,
                    (string) $locked->fedapay_transaction_id,
                    $observedStatus,
                    (int) $locked->montant_total_producteur,
                    ['mission_id' => $locked->mission_id, 'producer_id' => $locked->producer_id],
                );
                $this->clearTerminalTransaction($locked);
            }

            return $locked->fresh() ?? $locked;
        });
    }

    private function clearTerminalTransaction(MissionPayment $payment): void
    {
        $payment->update(['fedapay_transaction_id' => null, 'status' => MissionPaymentStatus::Pending]);
    }

    /**
     * Mark a mission payment as paid after successful webhook.
     * Idempotent: skips if already paid.
     */
    public function markAsPaid(MissionPayment $payment, string $fedapayRef): MissionPayment
    {
        return DB::transaction(function () use ($payment, $fedapayRef): MissionPayment {
            /** @var MissionPayment $payment */
            $payment = MissionPayment::lockForUpdate()->findOrFail($payment->id);

            if ($payment->status === MissionPaymentStatus::Paid) {
                return $payment;
            }

            // Un compte supprimé, d'un côté ou de l'autre : la sélection tombe et l'argent suit la règle
            // d'un paiement détaché (portefeuille du Producteur, ou remboursement manuel s'il est parti).
            $producerDeleted = User::isDeletedProfile(Producer::class, $payment->producer_id, lock: true);
            if ($producerDeleted || $payment->entries()->pluck('face_id')->contains(fn (int $faceId): bool => User::isDeletedProfile(Face::class, $faceId, lock: true))) {
                $this->returnPaymentOfDroppedSelection($payment, $fedapayRef, $producerDeleted ? self::PRODUCER_ACCOUNT_DELETED : 'face_withdrew_during_payment');

                return $payment;
            }

            $payment->update([
                'status' => MissionPaymentStatus::Paid,
                'paid_at' => now(),
                'fedapay_ref' => $fedapayRef,
            ]);

            // Lock all escrow entries
            $payment->entries()->update([
                'escrow_status' => EscrowStatus::Locked,
                'locked_at' => now(),
            ]);

            // Update mission to closed
            $mission = $payment->mission;
            if (! $mission instanceof Mission) {
                throw new \RuntimeException('Mission introuvable pour ce paiement.');
            }

            $mission->update(['status' => MissionStatus::Closed]);

            // Transition candidatures and provision conversations now that payment is confirmed.
            // Selected → Accepted, remaining pending → Rejected, Conversation::firstOrCreate per accepted.
            $this->applySelectionOutcomesOnPaid($payment);

            // Notify producer
            /** @var User|null $producerUser */
            $producerUser = User::where('userable_type', \App\Models\Producer::class)
                ->where('userable_id', $payment->producer_id)
                ->first();

            if ($producerUser) {
                $this->notifySafely(
                    userId: $producerUser->id,
                    type: 'mission_payment_confirmed',
                    data: [
                        'message' => 'Paiement confirmé pour la mission '.$mission->titre,
                        'mission_id' => $mission->id,
                        'url' => "/producer/missions/{$mission->uuid}?tab=candidatures",
                    ]
                );
            }

            // Lot D5 : e-mail de confirmation au Producer, après commit, non bloquant.
            if ($producerUser && trim((string) $producerUser->email) !== '') {
                $producerEmail = trim((string) $producerUser->email);
                $paidFaceCount = $payment->entries->count();
                $totalPaid = (int) $payment->montant_total_producteur;

                DB::afterCommit(function () use ($producerEmail, $mission, $paidFaceCount, $totalPaid, $payment): void {
                    try {
                        Mail::to($producerEmail)->queue(new MissionPaymentConfirmedMail($mission, $paidFaceCount, $totalPaid));
                    } catch (\Throwable $e) {
                        Log::warning('MissionPaymentConfirmedMail queue failed', [
                            'mission_id' => $mission->id,
                            'payment_id' => $payment->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                });
            }

            // Notify each selected face — ask them to confirm their participation
            foreach ($payment->entries as $entry) {
                /** @var MissionPaymentCandidature $entry */
                $this->notifySafely(
                    userId: $this->getUserIdForFace($entry->face_id),
                    type: 'mission_participation_confirmation_required',
                    data: [
                        'message' => 'Vous avez été sélectionné(e) pour la mission "'.$mission->titre.'". Confirmez votre participation.',
                        'mission_id' => $mission->id,
                        'url' => "/face/missions/{$mission->uuid}",
                    ]
                );
            }

            // Queue FaceSelectedMail for each selected face (non-fatal, best-effort).
            $mission->loadMissing('producer');
            $producer = $mission->producer;
            $producerDisplayName = $producer instanceof Producer ? trim((string) $producer->display_name) : '';
            $producerName = $producerDisplayName !== '' ? $producerDisplayName : 'Le Producteur';

            foreach ($payment->entries as $entry) {
                /** @var MissionPaymentCandidature $entry */
                $userId = $this->getUserIdForFace($entry->face_id);

                if ($userId === null) {
                    continue;
                }

                /** @var User|null $faceUser */
                $faceUser = User::query()->with('userable')->find($userId);

                if (! $faceUser || ! $faceUser->email) {
                    continue;
                }

                $face = $faceUser->userable instanceof Face ? $faceUser->userable : null;

                if (! $face) {
                    continue;
                }

                $selectedCandidature = Candidature::query()->find($entry->candidature_id);
                $selectedCandidature?->setRelation('mission', $mission);
                $confirmationDeadline = $selectedCandidature?->confirmationDeadline();

                try {
                    Mail::to($faceUser->email)->queue(
                        new FaceSelectedMail(
                            face: $face,
                            mission: $mission,
                            producerName: $producerName,
                            amount: (int) $entry->montant_face_recoit,
                            confirmationDeadline: $confirmationDeadline !== null
                                ? Booking::formatForBusiness($confirmationDeadline, 'd/m/Y \à H\hi')
                                : null,
                        )
                    );
                } catch (\Throwable $e) {
                    Log::warning('FaceSelectedMail queue failed', [
                        'mission_id' => $mission->id,
                        'payment_id' => $payment->id,
                        'face_id' => $entry->face_id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            /** @var MissionPayment $freshPayment */
            $freshPayment = $payment->fresh();

            return $freshPayment;
        });
    }

    /**
     * Sélection payée qui ne s'ouvrira pas : elle tombe, et l'argent laisse toujours une trace (crédit
     * du Producteur, registre de remboursement manuel, sinon alerte). Dans la transaction de l'appelant.
     */
    private function returnPaymentOfDroppedSelection(MissionPayment $payment, string $fedapayRef, string $reason): void
    {
        $transactionId = (string) $payment->fedapay_transaction_id;
        $amount = (int) $payment->montant_total_producteur;

        // Déjà encaissé puis remboursé : le même paiement réannoncé ne se crédite pas une seconde fois.
        if ($payment->paid_at !== null) {
            Log::critical('Paiement réannoncé pour une sélection déjà encaissée puis remboursée : à vérifier à la main', [
                'payment_id' => $payment->id,
                'fedapay_transaction_id' => $transactionId,
                'montant' => $amount,
            ]);

            return;
        }

        // Paiement plus en attente (échoué, remboursé) : aucune sélection à annuler, donc aucun détachement
        // noté, sans lequel rien n'est crédité.
        if (! $this->resetPendingSelection($payment, $reason)) {
            $this->recordDetachedPayment(
                'mission_payment',
                $payment->id,
                $transactionId,
                null,
                $amount,
                ['mission_id' => $payment->mission_id, 'producer_id' => $payment->producer_id, 'reason' => $reason],
            );
        }

        $credited = $this->creditDetachedPayment($transactionId, fn (): int => $amount, $fedapayRef);

        if ($credited === null && ! $this->manualRefunds->isRecorded($transactionId)) {
            Log::critical('Paiement reçu pour une sélection annulée, sans portefeuille à créditer : à rembourser à la main', [
                'payment_id' => $payment->id,
                'mission_id' => $payment->mission_id,
                'producer_id' => $payment->producer_id,
                'fedapay_transaction_id' => $transactionId,
                'fedapay_ref' => $fedapayRef,
                'montant' => $amount,
            ]);
        }
    }

    /**
     * Finalize the selection outcome once payment is confirmed:
     * - selected candidatures: Pending → Accepted (idempotent — skipped if already Accepted)
     * - remaining pending candidatures on the same mission: → Rejected
     * - Conversation row provisioned per newly-accepted candidature
     * - candidature_rejected notifications dispatched to each rejected Face
     *
     * Must run inside the same DB transaction as markAsPaid() so replays are
     * atomic with the payment status flip (idempotency comes from markAsPaid's
     * early return on Paid status + a status guard here).
     */
    protected function applySelectionOutcomesOnPaid(MissionPayment $payment): void
    {
        $selectedCandidatureIds = $payment->entries->pluck('candidature_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $newlyAcceptedIds = [];

        if ($selectedCandidatureIds !== []) {
            /** @var \Illuminate\Support\Collection<int, Candidature> $selectedPending */
            $selectedPending = Candidature::whereIn('id', $selectedCandidatureIds)
                ->where('status', CandidatureStatus::Pending->value)
                ->lockForUpdate()
                ->get();

            foreach ($selectedPending as $candidature) {
                /** @var Candidature $candidature */
                $candidature->update(['status' => CandidatureStatus::Accepted, 'accepted_at' => now()]);
                $newlyAcceptedIds[] = (int) $candidature->id;
            }
        }

        foreach ($newlyAcceptedIds as $candidatureId) {
            Conversation::firstOrCreate(['candidature_id' => $candidatureId]);
        }

        /** @var \Illuminate\Support\Collection<int, Candidature> $rejectedCandidatures */
        $rejectedCandidatures = Candidature::where('mission_id', $payment->mission_id)
            ->where('status', CandidatureStatus::Pending->value)
            ->whereNotIn('id', $selectedCandidatureIds)
            ->lockForUpdate()
            ->get();

        $mission = $payment->mission;
        $missionTitre = $mission instanceof Mission ? $mission->titre : '';

        $notifications = [];

        foreach ($rejectedCandidatures as $rejected) {
            /** @var Candidature $rejected */
            $rejected->update(['status' => CandidatureStatus::Rejected]);

            $notifications[] = [
                'userId' => $this->getUserIdForFace($rejected->face_id),
                'type' => 'candidature_rejected',
                'data' => [
                    'message' => 'Votre candidature n\'a pas été retenue.',
                    'mission_id' => $payment->mission_id,
                    'mission_titre' => $missionTitre,
                    'url' => '/face/candidatures',
                ],
            ];
        }

        $this->dispatchSelectionNotifications($notifications);

        // Lot D5 : e-mail « candidature non retenue » aux Faces écartées, après commit (non bloquant).
        $rejectedFaceIds = $rejectedCandidatures->pluck('face_id')->map(fn (mixed $id): int => (int) $id)->all();
        if ($rejectedFaceIds !== []) {
            DB::afterCommit(function () use ($rejectedFaceIds, $missionTitre): void {
                $emailer = app(CandidatureNotSelectedEmailer::class);

                foreach ($rejectedFaceIds as $faceId) {
                    $emailer->send($faceId, $missionTitre, CandidatureNotSelectedMail::REASON_SELECTION_MADE);
                }
            });
        }
    }

    /**
     * Release escrowed funds for each Locked entry of a paid mission, routed by attendance:
     * - present  → release to Face wallet
     * - absent   → refund to Producer wallet (100 % of the per-Face amount)
     * - disputed → skip (admin will resolve later — FIX-26.8)
     * - pending  → invariant violation, RuntimeException
     *
     * MUST be called inside an existing DB::transaction().
     */
    public function releaseFunds(Mission $mission): void
    {
        /** @var MissionPayment|null $payment */
        $payment = $mission->payment;

        if (! $payment || $payment->status !== MissionPaymentStatus::Paid) {
            return;
        }

        // lockForUpdate : l'état Locked est relu sous verrou (appel dans la transaction de
        // completeMission) — une entry déjà réglée par un flux concurrent n'est jamais repayée.
        $entries = $payment->entries()
            ->where('escrow_status', EscrowStatus::Locked)
            // Lot B4 : une place libérée n'est jamais versée (remplaçante ou remboursement).
            ->whereNull('freed_at')
            ->with(['face', 'candidature'])
            ->lockForUpdate()
            ->get();

        foreach ($entries as $entry) {
            /** @var MissionPaymentCandidature $entry */
            if (
                ! $entry->candidature
                || ! in_array($entry->candidature->status, [
                    CandidatureStatus::Confirmed,
                    CandidatureStatus::InProgress,
                ], true)
            ) {
                throw new \RuntimeException(
                    "Mission {$mission->id} cannot release funds for candidature {$entry->candidature_id} without confirmed participation."
                );
            }

            // FIX-26.2 — Skip disputed entries; admin will resolve them later (FIX-26.8).
            if ($entry->attendance_status === AttendanceStatus::Disputed) {
                continue;
            }

            // FIX-26.2 — Pending = presence not yet validated, invariant violation.
            // `continue` and `throw` cannot be expressions inside a `match` in PHP, so we
            // gate Disputed/Pending before the match and keep the match exhaustive on the
            // two routing cases. A future AttendanceStatus case (e.g. Late) will trip
            // UnhandledMatchError, which is the defensive behavior we want.
            if ($entry->attendance_status === AttendanceStatus::Pending) {
                throw new \RuntimeException(
                    "MissionPaymentService::releaseFunds — entry {$entry->id} has attendance_status=pending; presence must be validated before release."
                );
            }

            match ($entry->attendance_status) {
                AttendanceStatus::Present => $this->releaseToFace($entry, $mission),
                AttendanceStatus::Absent => $this->refundToProducer($entry, $mission),
            };
        }
    }

    /**
     * Release one entry to its Face: credit wallet, mark Released, complete candidature,
     * notify, queue MissionCompletedMail, and record the EscrowRelease FinancialEvent.
     *
     * MUST be called inside an existing DB::transaction().
     *
     * @param  array<string, mixed>  $extraMetadata
     */
    public function releaseToFace(
        MissionPaymentCandidature $entry,
        Mission $mission,
        string $reason = 'attendance_present',
        array $extraMetadata = [],
    ): void {
        $userId = $this->getUserIdForFace($entry->face_id);

        if ($userId === null) {
            Log::warning('MissionPaymentService::releaseToFace — face user not found', [
                'face_id' => $entry->face_id,
                'mission_id' => $mission->id,
            ]);

            return;
        }

        $this->walletService->creditDirect(
            $userId,
            $entry->montant_face_recoit,
            "Mission : {$mission->titre}"
        );

        $entry->update([
            'escrow_status' => EscrowStatus::Released,
            'released_at' => now(),
        ]);

        // Autorisation d'image : la Face est payée, le contrat prend effet (classique et UGC hybride).
        ImageContract::markEffectiveForCandidature((int) $entry->candidature_id);

        $this->recordMissionAttendanceFinancialEvent(
            FinancialEventType::EscrowRelease,
            $entry,
            (int) $entry->montant_face_recoit,
            [
                'status' => 'completed',
                'metadata' => array_merge($extraMetadata, ['reason' => $reason]),
            ],
        );

        // Move candidature to completed using candidature_id directly
        Candidature::where('id', $entry->candidature_id)
            ->whereIn('status', [CandidatureStatus::InProgress->value, CandidatureStatus::Confirmed->value])
            ->update(['status' => CandidatureStatus::Completed->value]);

        // Lot D5 : l'issue d'une contestation est notifiée par MissionAttendanceDisputeNotifier
        // (in-app + e-mail aux deux parties) : ni avis ni e-mail génériques de fin de mission ici.
        if ($reason === 'disputed_resolved_face') {
            return;
        }

        // Notify face: wallet credited + mission completed
        $this->notifySafely(
            userId: $userId,
            type: 'mission_completed',
            data: [
                'message' => "La mission \"{$mission->titre}\" est terminée. Votre portefeuille a été crédité de ".\App\Support\Money::format($entry->montant_face_recoit).'.',
                'mission_id' => $mission->id,
                'amount' => $entry->montant_face_recoit,
                'url' => "/face/missions/{$mission->uuid}",
            ]
        );

        if (config('weact.suppress_mission_completed_mail', false) === true) {
            return;
        }

        // FIX-24.4: best-effort MissionCompletedMail to the Face.
        // Non-fatal: NEVER rolls back the parent DB::transaction(completeMission).
        /** @var User|null $faceUser */
        $faceUser = User::query()->with('userable')->find($userId);

        if (! $faceUser || ! $faceUser->email) {
            return;
        }

        $face = $faceUser->userable instanceof Face ? $faceUser->userable : null;

        if (! $face) {
            return;
        }

        try {
            Mail::to($faceUser->email)->queue(
                new MissionCompletedMail(
                    face: $face,
                    mission: $mission,
                    amount: (int) $entry->montant_face_recoit,
                )
            );
        } catch (\Throwable $e) {
            Log::warning('MissionCompletedMail queue failed', [
                'mission_id' => $mission->id,
                'payment_id' => $entry->mission_payment_id,
                'face_id' => $entry->face_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Refund one entry to its Producer (100 % of the per-Face amount): credit Producer wallet,
     * mark Refunded, and record the Refund FinancialEvent. Candidature status is NOT touched
     * (an absent Face does not "complete" the candidature). No notification or email is sent
     * here — the Producer-facing notification is deferred to FIX-26.4/26.5.
     *
     * MUST be called inside an existing DB::transaction().
     *
     * @param  array<string, mixed>  $extraMetadata
     * @return bool false quand aucun compte Producteur n'est à créditer : rien n'a bougé
     */
    public function refundToProducer(
        MissionPaymentCandidature $entry,
        Mission $mission,
        string $reason = 'attendance_absent',
        array $extraMetadata = [],
        ?string $walletLabel = null,
        ?int $amountOverride = null,
    ): bool {
        $refundAmount = $amountOverride ?? (int) $entry->montant_face_recoit;

        $producerUserId = $this->getUserIdForProducer($mission->producer_id);

        if ($producerUserId === null) {
            Log::warning('MissionPaymentService::refundToProducer — producer user not found', [
                'producer_id' => $mission->producer_id,
                'mission_id' => $mission->id,
            ]);

            return false;
        }

        $this->walletService->creditDirect(
            $producerUserId,
            $refundAmount,
            $walletLabel ?? "Mission : remboursement absence Face — {$mission->titre}",
        );

        $entry->update([
            'escrow_status' => EscrowStatus::Refunded,
            'refunded_at' => now(),
        ]);

        // Autorisation d'image : Face absente, litige tranché pour le Producteur ou remboursement hybride.
        // Un contrat déjà effectif n'est jamais annulé.
        ImageContract::voidForCandidature((int) $entry->candidature_id);

        $this->recordMissionAttendanceFinancialEvent(
            FinancialEventType::Refund,
            $entry,
            $refundAmount,
            [
                'status' => 'completed',
                'metadata' => array_merge(
                    $extraMetadata,
                    ['reason' => $reason, 'refund_percentage' => 100],
                ),
            ],
        );

        return true;
    }

    /**
     * Quand plus aucune Face sélectionnée n'est `Accepted` (toutes ont confirmé ou expiré), fait passer
     * les candidatures `Confirmed` de la sélection en `InProgress`. Partagé par la confirmation Face
     * et l'expiration B3 (une Face qui expire peut être la dernière à bloquer le démarrage).
     */
    public function startConfirmedCandidaturesIfNonePending(MissionPayment $payment): void
    {
        $selectedCandidatureIds = $payment->entries()->pluck('candidature_id');

        $pendingConfirmation = Candidature::whereIn('id', $selectedCandidatureIds)
            ->where('status', CandidatureStatus::Accepted)
            ->exists();

        if (! $pendingConfirmation) {
            Candidature::whereIn('id', $selectedCandidatureIds)
                ->where('status', CandidatureStatus::Confirmed)
                ->update(['status' => CandidatureStatus::InProgress->value]);
        }
    }

    /**
     * Lot B3 — une Face sélectionnée (mission cash payée) n'a pas confirmé dans les délais : la candidature
     * passe `expired`, la place est libérée et le Producteur est remboursé tout de suite de `budget_par_face`
     * (budget de la place ; WeAct ne garde que ses 10 % Producteur, la part commission Face est rendue car
     * aucune Face n'a travaillé). Idempotent : no-op (false) sauf candidature encore `Accepted` avec une entry
     * `Locked`. Ordre de verrous aligné sur markAsPaid : payment → entries → mission → candidature.
     * Notifications et emails partent après commit, jamais bloquants.
     *
     * @return bool true ssi la place a effectivement été libérée et remboursée.
     */
    public function expireUnconfirmedFace(Candidature $candidature, string $reason = 'face_confirmation_expired'): bool
    {
        $result = $this->releaseOrRefundPlace(
            $candidature,
            [CandidatureStatus::Accepted],
            $reason,
            fn (Mission $mission): string => "Mission : place non confirmée — {$mission->titre}",
        );

        if ($result === null) {
            return false;
        }

        /** @var Mission $mission */
        $mission = $result['mission'];
        $faceUserId = $this->getUserIdForFace($result['face_id']);
        $producerUserId = $this->getUserIdForProducer((int) $mission->producer_id);
        /** @var Face|null $face */
        $face = Face::query()->find($result['face_id']);
        $faceName = trim((string) $face?->display_name) !== '' ? (string) $face?->display_name : 'Une Face';
        $formattedAmount = \App\Support\Money::format($result['amount']);

        $this->notifySafely(
            userId: $faceUserId,
            type: 'mission_confirmation_expired',
            data: [
                'message' => "Vous n'avez pas confirmé votre participation à « {$mission->titre} » dans les délais : votre place a été libérée.",
                'mission_id' => $mission->id,
                'candidature_id' => $result['candidature_id'],
                'url' => "/face/missions/{$mission->uuid}",
                'reason' => $reason,
            ],
        );

        if ($face !== null) {
            $this->queueMailSafely($faceUserId, fn () => new FaceConfirmationExpiredMail($face, $mission), $mission, 'FaceConfirmationExpiredMail');
        }

        if ($result['freed']) {
            $refundLabel = $this->formatShootingDayStart($mission);

            $this->notifySafely(
                userId: $producerUserId,
                type: 'mission_place_freed',
                data: [
                    'message' => "{$faceName} n'a pas confirmé sa participation à « {$mission->titre} » : sa place est libérée. "
                        ."Choisissez une remplaçante parmi les candidatures non retenues avant le {$refundLabel}, "
                        ."sans frais supplémentaires ; sinon {$formattedAmount} seront crédités sur votre wallet.",
                    'mission_id' => $mission->id,
                    'candidature_id' => $result['candidature_id'],
                    'montant' => $result['amount'],
                    'url' => "/producer/missions/{$mission->uuid}?tab=candidatures",
                    'reason' => $reason,
                ],
            );
            $this->queueMailSafely($producerUserId, fn () => new MissionPlaceFreedMail($mission, $faceName, $result['amount'], $refundLabel), $mission, 'MissionPlaceFreedMail');

            return true;
        }

        $this->notifySafely(
            userId: $producerUserId,
            type: 'mission_face_confirmation_expired',
            data: [
                'message' => "{$faceName} n'a pas confirmé sa participation à « {$mission->titre} » : sa place est libérée et {$formattedAmount} ont été crédités sur votre wallet.",
                'mission_id' => $mission->id,
                'candidature_id' => $result['candidature_id'],
                'montant' => $result['amount'],
                'url' => "/producer/missions/{$mission->uuid}?tab=candidatures",
                'reason' => $reason,
            ],
        );
        $this->queueMailSafely($producerUserId, fn () => new MissionFaceUnconfirmedMail($mission, $faceName, $result['amount']), $mission, 'MissionFaceUnconfirmedMail');

        if ($result['no_face_left']) {
            $this->notifyAllPlacesRefunded($mission);
        }

        return true;
    }

    /**
     * Libère ou rembourse la place d'une Face sélectionnée (mission cash payée) et passe sa candidature
     * en `expired`. Cœur commun de l'expiration B3 et du retrait après changement de date.
     *
     * Idempotent : null sans effet si la candidature n'est plus dans un des statuts admis, ou si l'entry
     * n'est plus `Locked` / déjà libérée. Ordre de verrous aligné sur markAsPaid : payment → entries →
     * mission → candidature. `$guard` (optionnel) s'exécute dans la transaction, verrous posés et gardes
     * passées, avant tout effet ; retourner false abandonne (null), lever une exception annule tout.
     *
     * @param  list<CandidatureStatus>  $allowedStatuses
     * @param  \Closure(Mission): string  $walletLabel
     * @param  (\Closure(Candidature, Mission): bool)|null  $guard
     * @return array{mission: Mission, face_id: int, candidature_id: int, amount: int, freed: bool, no_face_left: bool}|null
     */
    private function releaseOrRefundPlace(
        Candidature $candidature,
        array $allowedStatuses,
        string $reason,
        \Closure $walletLabel,
        ?\Closure $guard = null,
    ): ?array {
        /** @var MissionPaymentCandidature|null $entryRef */
        $entryRef = MissionPaymentCandidature::query()
            ->where('candidature_id', $candidature->id)
            ->whereNotNull('mission_payment_id')
            ->first();

        if ($entryRef === null) {
            return null;
        }

        return DB::transaction(function () use ($candidature, $reason, $entryRef, $allowedStatuses, $walletLabel, $guard): ?array {
            $this->lockCashSelection((int) $entryRef->mission_payment_id);

            /** @var MissionPayment|null $payment */
            $payment = MissionPayment::query()->find($entryRef->mission_payment_id);
            /** @var Mission|null $mission */
            $mission = $payment !== null ? Mission::query()->lockForUpdate()->find($payment->mission_id) : null;
            /** @var Candidature|null $locked */
            $locked = Candidature::query()->lockForUpdate()->find($candidature->id);
            /** @var MissionPaymentCandidature|null $entry */
            $entry = MissionPaymentCandidature::query()->find($entryRef->id);

            if ($payment === null || $mission === null || $locked === null || $entry === null
                || $payment->status !== MissionPaymentStatus::Paid
                || $mission->type_mission === MissionType::Ugc
                // Avant toute action de présence : une absence déclarée suit sa propre règle
                // (contestation 72 h puis remboursement de la part nette), jamais les deux.
                // Lot B4 : un tournage commencé (pending_attendance_validation) laisse une échéance au plancher
                // de 12 h dépasser son début ; la place suit alors le chemin du remboursement.
                || ! in_array($mission->status, [MissionStatus::Closed, MissionStatus::PendingAttendanceValidation], true)
                // getAttribute : la colonne est nullable en base (lignes historiques) malgré le PHPDoc.
                || ! in_array($entry->getAttribute('attendance_status'), [null, AttendanceStatus::Pending], true)
                || ! in_array($locked->status, $allowedStatuses, true)
                || $entry->freed_at !== null
                || $entry->escrow_status !== EscrowStatus::Locked) {
                return null;
            }

            if ($guard !== null && $guard($locked, $mission) === false) {
                return null;
            }

            $refundAmount = (int) $payment->budget_par_face;

            // Lot B4 (D2) : tant qu'une remplaçante est possible (candidature non retenue éligible,
            // jour du tournage pas commencé), la place est seulement libérée : l'argent reste en
            // séquestre sur l'entry, le Producer choisit une remplaçante ou est remboursé au début
            // du jour de tournage (missions:refund-freed-places). Sinon, remboursement immédiat (D1).
            $freed = $this->canFreedPlaceBeReplaced($mission);

            if ($freed) {
                $entry->update(['freed_at' => now()]);
            } else {
                $this->refundToProducer(
                    $entry,
                    $mission,
                    $reason,
                    ['candidature_id' => $locked->id, 'refund_basis' => 'budget_par_face'],
                    walletLabel: $walletLabel($mission),
                    amountOverride: $refundAmount,
                );

                // refundToProducer sort sans rien faire si le Producteur est introuvable : on ne libère jamais
                // la place sans avoir rendu l'argent (rollback, le sweep réessaiera et alertera).
                if ($entry->fresh()?->escrow_status !== EscrowStatus::Refunded) {
                    throw new \RuntimeException("Impossible de rembourser l'entry {$entry->id} (place non confirmée).");
                }
            }

            $locked->update(['status' => CandidatureStatus::Expired]);

            $this->startConfirmedCandidaturesIfNonePending($payment);

            return [
                'mission' => $mission,
                'face_id' => (int) $locked->face_id,
                'candidature_id' => (int) $locked->id,
                'amount' => $refundAmount,
                'freed' => $freed,
                'no_face_left' => ! $freed && ! $this->hasActiveSelectedFace($payment),
            ];
        });
    }

    /**
     * Retrait d'une Face après un changement de date de mission (réponse « se retirer » ou silence
     * à l'échéance) : même mécanisme que l'expiration B3 (candidature `expired`, place libérée ou
     * remboursée de `budget_par_face`, contrat d'image annulé), sans pénalité de note. Seules les
     * candidatures `Confirmed` / `InProgress` sont concernées. Prévient le Producteur (pas la Face).
     *
     * @param  (\Closure(Candidature, Mission): bool)|null  $guard  voir releaseOrRefundPlace()
     * @return bool true ssi la place a été libérée ou remboursée.
     */
    public function withdrawFaceAfterDateChange(Candidature $candidature, string $reason = 'date_change_withdrawn', ?\Closure $guard = null): bool
    {
        $result = $this->releaseOrRefundPlace(
            $candidature,
            [CandidatureStatus::Confirmed, CandidatureStatus::InProgress],
            $reason,
            fn (Mission $mission): string => "Mission : Face retirée après changement de date, {$mission->titre}",
            $guard,
        );

        if ($result === null) {
            return false;
        }

        /** @var Mission $mission */
        $mission = $result['mission'];
        /** @var Face|null $face */
        $face = Face::query()->find($result['face_id']);
        $faceName = trim((string) $face?->display_name) !== '' ? (string) $face?->display_name : 'Une Face';
        $formattedAmount = \App\Support\Money::format($result['amount']);
        $url = "/producer/missions/{$mission->uuid}?tab=candidatures";
        $producerUserId = $this->getUserIdForProducer((int) $mission->producer_id);

        if ($result['freed']) {
            $refundLabel = $this->formatShootingDayStart($mission);
            $message = "{$faceName} a quitté la mission « {$mission->titre} » après le changement de date : sa place est libérée. "
                ."Choisissez une remplaçante parmi les candidatures non retenues avant le {$refundLabel}, "
                ."sans frais supplémentaires ; sinon {$formattedAmount} seront crédités sur votre wallet.";
            $ctaLabel = 'Choisir une remplaçante';
        } else {
            $message = "{$faceName} a quitté la mission « {$mission->titre} » après le changement de date : sa place est libérée et {$formattedAmount} ont été crédités sur votre wallet.";
            $ctaLabel = 'Voir la mission';
        }

        $this->notifySafely(
            userId: $producerUserId,
            type: 'mission_date_change_withdrawn',
            data: [
                'message' => $message,
                'mission_id' => $mission->id,
                'candidature_id' => $result['candidature_id'],
                'montant' => $result['amount'],
                'url' => $url,
                'reason' => $reason,
            ],
        );
        $this->queueMailSafely(
            $producerUserId,
            fn () => new \App\Mail\DateChangeMail(
                "{$faceName} se retire : remplacez cette Face ou récupérez le budget de la place",
                'Une Face a quitté la mission',
                [$message],
                $ctaLabel,
                rtrim((string) config('app.frontend_url'), '/').$url,
            ),
            $mission,
            'DateChangeMail',
        );

        return true;
    }

    /**
     * Lot B4 : une place libérée peut-elle encore être pourvue ? Mission standard, jour du
     * tournage pas commencé, et au moins une candidature non retenue éligible.
     */
    public function canFreedPlaceBeReplaced(Mission $mission): bool
    {
        if ($mission->type_mission === MissionType::Ugc) {
            return false;
        }

        if (self::isTooLateToReplace($mission->shootingDayStartsAt())) {
            return false;
        }

        return $this->replacementCandidates($mission)->isNotEmpty();
    }

    public const TOO_LATE_TO_REPLACE_MESSAGE = 'Trop tard pour remplacer : le tournage commence dans moins de 12 h. La place sera remboursée.';

    /**
     * Lot B4 : le tournage commence-t-il dans moins de FACE_CONFIRMATION_MIN_HOURS (ou a-t-il commencé) ?
     * Une remplaçante choisie à ce moment aurait une échéance (plancher B3) après le début du tournage.
     */
    public static function isTooLateToReplace(?\Carbon\CarbonInterface $shootingStart): bool
    {
        return $shootingStart !== null
            && $shootingStart->lessThan(now()->addHours(self::FACE_CONFIRMATION_MIN_HOURS));
    }

    /**
     * Lot B4 (D2) : candidatures non retenues (rejected) de la mission pouvant reprendre une place
     * libérée : jamais sélectionnées (aucune entry), Face abonnée (palier non gratuit, règle des
     * missions standard) et compte actif.
     *
     * @return \Illuminate\Support\Collection<int, Candidature>
     */
    public function replacementCandidates(Mission $mission): \Illuminate\Support\Collection
    {
        return Candidature::query()
            ->where('mission_id', $mission->id)
            ->where('status', CandidatureStatus::Rejected->value)
            ->whereDoesntHave('paymentEntry')
            ->with('face.activeSubscription')
            ->get()
            ->filter(fn (Candidature $candidature): bool => $this->isEligibleReplacement($candidature))
            ->values();
    }

    public function isEligibleReplacement(Candidature $candidature): bool
    {
        $face = $candidature->face;

        if (! $face instanceof Face) {
            return false;
        }

        $faceUserActive = User::query()
            ->where('userable_type', Face::class)
            ->where('userable_id', $face->id)
            ->where('is_active', true)
            ->exists();

        return $faceUserActive
            && $this->faceEntitlementService->capabilities($face)->tier !== FaceSubscriptionTier::Free;
    }

    /**
     * Lot B4 : la sélection payée a-t-elle encore une Face engagée (acceptée, confirmée, en cours,
     * terminée) ou une place libérée en attente ? Faux = toutes les places ont été remboursées.
     */
    public function hasActiveSelectedFace(MissionPayment $payment): bool
    {
        $candidatureIds = $payment->entries()->pluck('candidature_id');

        $hasEngagedFace = Candidature::query()
            ->whereIn('id', $candidatureIds)
            ->whereIn('status', [
                CandidatureStatus::Accepted->value,
                CandidatureStatus::Confirmed->value,
                CandidatureStatus::InProgress->value,
                CandidatureStatus::Completed->value,
            ])
            ->exists();

        return $hasEngagedFace || $payment->entries()
            ->whereNotNull('freed_at')
            ->where('escrow_status', EscrowStatus::Locked->value)
            ->exists();
    }

    /** Lot B4 : toutes les places de la sélection ont été remboursées, prévient le Producer. */
    public function notifyAllPlacesRefunded(Mission $mission): void
    {
        $this->notifySafely(
            userId: $this->getUserIdForProducer((int) $mission->producer_id),
            type: 'mission_all_places_refunded',
            data: [
                'message' => "Aucune Face sélectionnée n'a confirmé sa participation à « {$mission->titre} » : toutes les places ont été remboursées sur votre wallet (hors frais de service).",
                'mission_id' => $mission->id,
                'url' => "/producer/missions/{$mission->uuid}?tab=candidatures",
            ],
        );
    }

    /** Début du jour de tournage affiché (« 30/10 à 00:00 », fuseau métier), « jour du tournage » sans date. */
    public function formatShootingDayStart(Mission $mission): string
    {
        $start = $mission->shootingDayStartsAt();

        if ($start === null) {
            return 'jour du tournage';
        }

        $local = $start->copy()->setTimezone((string) config('app.business_timezone'));

        return $local->format('d/m').' à '.$local->format('H:i');
    }

    /** Queue un email vers l'utilisateur donné, après commit : un échec est journalisé, jamais propagé. */
    private function queueMailSafely(?int $userId, \Closure $mailFactory, Mission $mission, string $label): void
    {
        if ($userId === null) {
            return;
        }

        try {
            $email = trim((string) User::query()->whereKey($userId)->value('email'));

            if ($email !== '') {
                Mail::to($email)->queue($mailFactory());
            }
        } catch (\Throwable $e) {
            Log::warning("{$label} queue failed", [
                'mission_id' => $mission->id,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    // -------------------------------------------------------------------------
    // Hybrid UGC mission candidature settlement (ugc-8-4, escrow par-Candidature)
    // -------------------------------------------------------------------------

    /**
     * Settle an approved hybrid per-Face payment from the FedaPay webhook (D-8.4.f).
     * Mirror of UgcCommissionPaymentService::markBookingCommissionPaid but owner =
     * Candidature: locks the parentless escrow entry (Pending → Locked), then under a
     * mission row lock flips the candidature `pending → accepted`, provisions the chat
     * and auto-closes the mission at capacity (calque accept produit-seul D-2.4.d).
     *
     * NEVER calls markAsPaid (which closes the mission + rejects the other pending
     * candidatures — catastrophic per-Face, D-8.4.f). Idempotent (a replay finds the
     * entry already Locked → no-op). NO-THROW: a missing Face/candidature/mission logs
     * critical and returns, so the webhook job is never poisoned into a retry storm.
     */
    public function markUgcMissionCandidaturePaid(MissionPaymentCandidature $entry, string $fedapayRef, ?int $paidAmount = null): void
    {
        /** @var Candidature|null $accepted */
        $accepted = DB::transaction(function () use ($entry, $fedapayRef, $paidAmount): ?Candidature {
            // Ordre de verrous aligné : mission → entry → candidature (comme delete / complete).
            $preMissionId = Candidature::query()->whereKey($entry->candidature_id)->value('mission_id');
            if ($preMissionId !== null) {
                Mission::query()->lockForUpdate()->find($preMissionId);
            }

            /** @var MissionPaymentCandidature|null $lockedEntry */
            $lockedEntry = MissionPaymentCandidature::query()->lockForUpdate()->find($entry->id);

            // Idempotent : un re-jeu trouve l'entry déjà Locked (ou supprimée par un
            // declined concurrent) → no-op, surtout pas de double notif / double lock.
            if ($lockedEntry === null || $lockedEntry->escrow_status !== EscrowStatus::Pending) {
                return null;
            }

            /** @var Candidature|null $candidature */
            $candidature = Candidature::query()->find($lockedEntry->candidature_id);

            if ($candidature === null) {
                Log::critical('UGC hybride: candidature introuvable au settlement du paiement — réconciliation requise', [
                    'entry_id' => $lockedEntry->id,
                    'candidature_id' => $lockedEntry->candidature_id,
                    'fedapay_ref' => $fedapayRef,
                ]);

                return null;
            }

            $mission = $candidature->mission;

            if (! $mission instanceof Mission) {
                Log::critical('UGC hybride: mission introuvable au settlement du paiement — réconciliation requise', [
                    'entry_id' => $lockedEntry->id,
                    'candidature_id' => $candidature->id,
                    'fedapay_ref' => $fedapayRef,
                ]);

                return null;
            }

            // Montant réellement débité par FedaPay (cash + 10 % de frais) : événement signé / transaction
            // récupérée ; à défaut, recalcul déterministe (frais Producteur indépendants du palier Face).
            $chargedAmount = $paidAmount !== null && $paidAmount > 0
                ? $paidAmount
                : (int) (new BookingPricing((int) $mission->montant_remuneration, 0.0))->totalProducerPays;

            if (User::isDeletedProfile(Producer::class, $mission->producer_id, lock: true)) {
                $this->markUgcMissionCandidatureFailed($lockedEntry, self::PRODUCER_ACCOUNT_DELETED);
                $this->creditDetachedPayment((string) $lockedEntry->fedapay_transaction_id, fn (): int => $chargedAmount, $fedapayRef);

                return null;
            }

            // Séquestre le cash de la Face (Pending → Locked).
            $lockedEntry->update([
                'escrow_status' => EscrowStatus::Locked,
                'locked_at' => now(),
            ]);

            // Sous lock mission : flip candidature pending→accepted + auto-close à capacité
            // (engagés [Accepted,Confirmed,InProgress,Completed]). Calque accept produit-seul.
            /** @var Mission $lockedMission */
            $lockedMission = Mission::query()->lockForUpdate()->findOrFail($mission->id);

            /** @var Candidature $lockedCandidature */
            $lockedCandidature = Candidature::query()->lockForUpdate()->findOrFail($candidature->id);

            // Prestation dont la période est finie (#335) : la Face ne peut plus venir, même chemin de remboursement.
            $periodOver = $lockedMission->prestationPeriodIsOver();

            if ($periodOver
                || $lockedCandidature->status !== CandidatureStatus::Pending
                || User::isDeletedProfile(Face::class, $lockedCandidature->face_id, lock: true)) {
                // La candidature n'est plus acceptable (refusée / annulée / déjà avancée, ou compte de la
                // Face supprimé) alors que
                // le paiement vient d'être approuvé : on ne laisse JAMAIS l'argent séquestré à vie —
                // remboursement au Producteur (chemin de refund existant, idempotent car l'entry
                // passe Refunded sous le verrou).
                Log::warning('UGC hybride: paiement approuvé sur une candidature non acceptable — remboursement du Producteur', [
                    'entry_id' => $lockedEntry->id,
                    'candidature_id' => $lockedCandidature->id,
                    'candidature_status' => $lockedCandidature->status->value,
                    'prestation_period_over' => $periodOver,
                    'fedapay_ref' => $fedapayRef,
                ]);

                $refundAmount = max($chargedAmount, (int) $lockedEntry->montant_face_recoit);
                $refundReason = $periodOver ? 'late_approval_period_over' : 'late_approval_candidature_unavailable';

                $returned = $this->refundToProducer(
                    $lockedEntry,
                    $lockedMission,
                    $refundReason,
                    walletLabel: $periodOver
                        ? 'Mission : paiement de '.\App\Support\Money::format($refundAmount)." reçu après la fin de la période - {$lockedMission->titre}"
                        : 'Mission : paiement de '.\App\Support\Money::format($refundAmount)." reçu pour une candidature plus disponible — {$lockedMission->titre}",
                    amountOverride: $refundAmount,
                );
                // Webhook : jamais d'exception ici (il serait rejoué sans fin), mais une alerte.
                if (! $returned) {
                    Log::critical('UGC hybride: paiement tardif non rendu, séquestre resté bloqué — réconciliation requise', [
                        'entry_id' => $lockedEntry->id,
                        'candidature_id' => $lockedCandidature->id,
                        'fedapay_ref' => $fedapayRef,
                    ]);

                    return null;
                }

                $this->notifySafely(
                    userId: $this->getUserIdForProducer($lockedMission->producer_id),
                    type: 'mission_candidature_refunded',
                    data: [
                        'message' => $periodOver
                            ? 'Votre paiement de '.\App\Support\Money::format($refundAmount)." pour la mission « {$lockedMission->titre} » est arrivé après la fin de la période de validité\u{00A0}: il est rendu en entier sur votre portefeuille WeAct."
                            : 'Votre paiement de '.\App\Support\Money::format($refundAmount)." est arrivé alors que la candidature n'était plus disponible : il vous a été intégralement remboursé.",
                        'mission_id' => $lockedMission->id,
                        'candidature_id' => $lockedCandidature->id,
                        'montant' => $refundAmount,
                        'reason' => $refundReason,
                    ],
                );

                return null;
            }

            // accepted_at (ugc-9-1, D-9.1.a/l) : ancre le sweep de reconfirmation 48h, posé au
            // flip Accepted comme pour l'accept produit-seul (uniformité des deux compensations).
            $lockedCandidature->update(['status' => CandidatureStatus::Accepted, 'accepted_at' => now()]);
            Conversation::firstOrCreate(['candidature_id' => $lockedCandidature->id]);

            $engagedCount = Candidature::query()
                ->where('mission_id', $lockedMission->id)
                ->whereIn('status', [
                    CandidatureStatus::Accepted->value,
                    CandidatureStatus::Confirmed->value,
                    CandidatureStatus::InProgress->value,
                    CandidatureStatus::Completed->value,
                ])
                ->count();

            if ($lockedMission->status === MissionStatus::Published
                && $engagedCount >= $lockedMission->nombre_faces_voulu) {
                $lockedMission->update(['status' => MissionStatus::Closed]);
            }

            return $lockedCandidature;
        }, 3);

        if ($accepted === null) {
            return;
        }

        // Post-commit : notif in-app + email Face (non-fataux, calque 8-2 accept:184-216).
        $accepted->loadMissing(['face.user', 'mission']);

        try {
            Notification::create([
                'user_id' => $accepted->face?->user?->id,
                'type' => 'candidature_accepted',
                'data' => [
                    'mission_title' => $accepted->mission?->titre,
                    'candidature_id' => $accepted->id,
                    // Place payée par le Producteur (hybride) : seul cas annoncé par WhatsApp.
                    'place_paid' => true,
                    'message' => PrestationRenounceText::toConfirm($accepted)
                        ?? 'Votre candidature a été acceptée — confirmez votre participation.',
                    'url' => "/face/missions/{$accepted->mission?->uuid}",
                ],
            ]);
        } catch (\Throwable) {
            // Non-fatal : l'acceptation et l'escrow sont déjà persistés.
        }

        try {
            $faceEmail = trim((string) $accepted->face?->user?->email);
            if ($faceEmail !== '') {
                Mail::to($faceEmail)->queue(new CandidatureAcceptedMail(
                    faceName: (string) $accepted->face?->prenom,
                    missionTitle: (string) $accepted->mission?->titre,
                    productName: (string) $accepted->mission?->nom_produit,
                    reconfirmUrl: rtrim((string) config('app.frontend_url'), '/')."/face/missions/{$accepted->mission?->uuid}",
                    reconfirmDeadline: $accepted->reconfirmDeadline(),
                    prestationLocation: $accepted->mission?->isPrestation() ? $accepted->mission->prestation_location : null,
                    renounceTerms: PrestationRenounceText::terms($accepted),
                ));
            }
        } catch (\Throwable $e) {
            Log::warning('CandidatureAcceptedMail queue failed (hybride)', [
                'candidature_id' => $accepted->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Record a failed/cancelled hybrid per-Face payment from the FedaPay webhook (D-8.4.f).
     * Deletes the parentless escrow entry (frees the in-flight reserved slot) so the
     * candidature stays `pending` and can be accepted again, then notifies the Producer.
     * Idempotent / safe: only a `Pending` entry is deleted — a Locked escrow (approved
     * won the race) is never destroyed. NO-THROW.
     */
    public function markUgcMissionCandidatureFailed(MissionPaymentCandidature $entry, string $reason): void
    {
        /** @var array{producerUserId: int|null, missionTitre: string, missionUuid: string|null}|null $notifyPayload */
        $notifyPayload = DB::transaction(function () use ($entry, $reason): ?array {
            /** @var MissionPaymentCandidature|null $lockedEntry */
            $lockedEntry = MissionPaymentCandidature::query()->lockForUpdate()->find($entry->id);

            // Idempotent : entry déjà supprimée (re-jeu) ou déjà Locked (approved a gagné
            // la course) → ne JAMAIS détruire un escrow séquestré.
            if ($lockedEntry === null || $lockedEntry->escrow_status !== EscrowStatus::Pending) {
                return null;
            }

            // Garde : jamais d'entry cash (rattachée à un MissionPayment) — la sélection d'un
            // checkout cash ne se détruit pas Face par Face (Producteur facturé de N Faces).
            if ($lockedEntry->mission_payment_id !== null) {
                Log::warning('MissionPaymentService::markUgcMissionCandidatureFailed — entry cash refusée', [
                    'entry_id' => $lockedEntry->id,
                    'candidature_id' => $lockedEntry->candidature_id,
                    'reason' => $reason,
                ]);

                return null;
            }

            /** @var Candidature|null $candidature */
            $candidature = Candidature::query()->with('mission')->find($lockedEntry->candidature_id);
            $mission = $candidature?->mission;
            $producerUserId = $mission instanceof Mission ? $this->getUserIdForProducer($mission->producer_id) : null;
            $missionTitre = $mission instanceof Mission ? $mission->titre : '';

            // Audit de la transaction détachée : un `approved` tardif ne trouvera plus d'entry
            // (webhook CRITICAL → réconciliation manuelle à partir de cet enregistrement).
            if ($lockedEntry->fedapay_transaction_id !== null) {
                $this->recordDetachedPayment(
                    'mission_payment_candidature',
                    $lockedEntry->id,
                    (string) $lockedEntry->fedapay_transaction_id,
                    null,
                    0,
                    [
                        'candidature_id' => $lockedEntry->candidature_id,
                        'face_id' => $lockedEntry->face_id,
                        'montant_face_recoit' => $lockedEntry->montant_face_recoit,
                        'mission_id' => $mission instanceof Mission ? $mission->id : null,
                        'producer_id' => $mission instanceof Mission ? $mission->producer_id : null,
                        'reason' => $reason,
                    ],
                );
            }

            // Supprime l'entry → libère le slot in-flight (la candidature reste pending).
            $lockedEntry->delete();

            Log::info('UGC hybride: paiement échoué — entry supprimée, slot in-flight libéré', [
                'entry_id' => $entry->id,
                'candidature_id' => $lockedEntry->candidature_id,
                'reason' => $reason,
            ]);

            return ['producerUserId' => $producerUserId, 'missionTitre' => $missionTitre, 'missionUuid' => $mission instanceof Mission ? $mission->uuid : null];
        }, 3);

        // ugc-9-1 (code-review D-9.1.i) : à la suppression de mission, le Producteur initie
        // lui-même l'action — ne pas lui envoyer un « paiement échoué — réessayez de l'accepter »
        // qui pointerait vers une mission qui n'existe plus. Toutes les autres raisons (webhook
        // decline, poll FedaPay, décline/annulation Face, sweep, release) conservent la notif.
        // Même chose quand un compte vient d'être supprimé : la Face ne peut plus être acceptée.
        if ($notifyPayload === null || in_array($reason, ['mission_deleted', self::FACE_ACCOUNT_DELETED, self::PRODUCER_ACCOUNT_DELETED], true)) {
            return;
        }

        $this->notifySafely(
            userId: $notifyPayload['producerUserId'],
            type: 'mission_candidature_payment_failed',
            data: [
                'message' => 'Le paiement du règlement d\'une Face a échoué. Vous pouvez réessayer de l\'accepter.',
                'mission_titre' => $notifyPayload['missionTitre'],
                'url' => $notifyPayload['missionUuid'] !== null ? "/producer/missions/{$notifyPayload['missionUuid']}?tab=candidatures" : '/producer/missions',
            ],
        );
    }

    /**
     * Fallback self-heal for a hybrid per-Face candidature payment (D-8.5.b/c).
     *
     * Mirror of UgcCommissionPaymentService::checkAndProcessMission, owner =
     * Candidature: when the FedaPay webhook is delayed or missed (sandbox, no
     * public ngrok), the producer's payment-status poll actively re-checks
     * FedaPay and settles. Reuses the webhook settlements markUgcMissionCandidaturePaid
     * / markUgcMissionCandidatureFailed (both idempotent under lock).
     *
     * Returns the derived payment_status as a VALUE (not a mutable field):
     * markUgcMissionCandidatureFailed DELETES the entry, so a 'failed' MUST be
     * reported on the very request that detects it — at the next poll the entry is
     * gone. This deliberately avoids the per-request singleton-state trap documented
     * on UgcCommissionPaymentService::$lastCommissionPaymentStatus.
     *
     * @return array{candidature: Candidature, payment_status: string, is_trackable: bool} payment_status: pending|paid|failed|refunded
     */
    public function checkAndProcessUgcMissionCandidature(Candidature $candidature): array
    {
        /** @var MissionPaymentCandidature|null $entry */
        $entry = $candidature->paymentEntry; // HasOne (Candidature.php:95)

        // Déjà réglée (candidature accepted, ou escrow Locked/Released) → idempotent.
        if ($candidature->status === CandidatureStatus::Accepted
            || ($entry !== null && in_array($entry->escrow_status, [EscrowStatus::Locked, EscrowStatus::Released], true))) {
            return ['candidature' => $candidature, 'payment_status' => 'paid', 'is_trackable' => false];
        }

        // Aucun paiement in-flight traçable (pas d'entry, entry non-Pending, ou pas de transaction FedaPay).
        if ($entry === null || $entry->escrow_status !== EscrowStatus::Pending || $entry->fedapay_transaction_id === null) {
            return ['candidature' => $candidature, 'payment_status' => 'pending', 'is_trackable' => false];
        }

        $transaction = FedapayPollCache::remember(
            (int) $entry->fedapay_transaction_id,
            fn () => $this->fedapayService->retrieveTransaction((int) $entry->fedapay_transaction_id),
        );

        if (FedapayService::isPaid((string) $transaction->status)) {
            $this->markUgcMissionCandidaturePaid(
                $entry,
                (string) ($transaction->reference ?? 'fedapay_poll'),
                isset($transaction->amount) ? (int) $transaction->amount : null,
            );

            // Approbation tardive sur une candidature plus acceptable : l'argent a été remboursé
            // au Producteur — ne jamais annoncer « paid ».
            // Place détachée pendant le règlement (retrait, compte supprimé) : même règle.
            $settledEntry = $entry->fresh();
            if ($settledEntry === null) {
                $this->creditDetachedPayment(
                    (string) $entry->fedapay_transaction_id,
                    fn (): ?int => isset($transaction->amount) ? (int) $transaction->amount : null,
                    isset($transaction->reference) ? (string) $transaction->reference : null,
                );
            }
            $status = $settledEntry === null || $settledEntry->escrow_status === EscrowStatus::Refunded ? 'refunded' : 'paid';

            return ['candidature' => $candidature->fresh() ?? $candidature, 'payment_status' => $status, 'is_trackable' => false];
        }

        if (in_array($transaction->status, FedapayService::TERMINAL_FAILED_STATUSES, true)) {
            $this->markUgcMissionCandidatureFailed($entry, 'fedapay_poll_'.$transaction->status);

            return ['candidature' => $candidature->fresh() ?? $candidature, 'payment_status' => 'failed', 'is_trackable' => false];
        }

        return ['candidature' => $candidature, 'payment_status' => 'pending', 'is_trackable' => true];
    }

    /**
     * Release a hybrid candidature's escrow to its Face on tunnel completion (D-8.4.g).
     * Reuses releaseToFace (credit Face wallet montant_face_recoit + escrow Released +
     * EscrowRelease event + candidature Confirmed → Completed). Idempotent (guarded on
     * escrow_status === Locked) and a no-op for a product-only candidature (no entry —
     * the candidature stays Confirmed, RH.3 AC3 preserved).
     *
     * MUST be called inside an existing DB::transaction().
     */
    public function releaseUgcCandidatureEscrow(Candidature $candidature): void
    {
        /** @var MissionPaymentCandidature|null $entry */
        $entry = MissionPaymentCandidature::query()
            ->where('candidature_id', $candidature->id)
            ->lockForUpdate()
            ->first();

        if ($entry === null) {
            return; // produit-seul : pas d'entry → rien à libérer (candidature reste Confirmed, RH.3)
        }

        if ($entry->escrow_status !== EscrowStatus::Locked) {
            return; // idempotent (déjà Released/Refunded)
        }

        $mission = $candidature->mission;

        if (! $mission instanceof Mission) {
            return;
        }

        $this->releaseToFace($entry, $mission, 'ugc_tunnel_completed');
    }

    /**
     * Refund a hybrid candidature's escrow to the Producer on Face failure — decline,
     * suspension or missed deadline (D-8.4.h/i/j). Reuses refundToProducer AS-IS: the
     * Producer is credited the net escrow (montant_face_recoit = cash − palier) and WeAct
     * keeps its commission (= mission-cash semantics, D-8.4.j). Idempotent (guarded on
     * escrow_status === Locked) and a no-op without an entry (product-only).
     *
     * `$ugcDisputeId` : remboursement décidé par un litige UGC. Même mouvement, avec le libellé
     * et l'audit du litige au lieu de ceux de l'absence.
     *
     * MUST be called inside an existing DB::transaction().
     *
     * @return bool true ssi le séquestre vient d'être rendu au Producteur
     */
    public function refundUgcCandidatureEscrow(Candidature $candidature, string $reason, ?int $ugcDisputeId = null): bool
    {
        /** @var MissionPaymentCandidature|null $entry */
        $entry = MissionPaymentCandidature::query()
            ->where('candidature_id', $candidature->id)
            ->lockForUpdate()
            ->first();

        if ($entry === null || $entry->escrow_status !== EscrowStatus::Locked) {
            return false; // pas d'entry (produit-seul) OU déjà settled (idempotent)
        }

        $mission = $candidature->mission;

        if (! $mission instanceof Mission) {
            return false;
        }

        // Garde : ce chemin ne dénoue QUE les entries hybrides UGC orphelines. Une entry cash
        // (rattachée à un MissionPayment) se règle exclusivement via releaseFunds / présences.
        if ($entry->mission_payment_id !== null || $mission->type_mission !== MissionType::Ugc) {
            Log::warning('MissionPaymentService::refundUgcCandidatureEscrow — entry cash ignorée', [
                'entry_id' => $entry->id,
                'candidature_id' => $candidature->id,
                'mission_id' => $mission->id,
                'reason' => $reason,
            ]);

            return false;
        }

        if ($ugcDisputeId === null) {
            return $this->refundToProducer(
                $entry,
                $mission,
                $reason,
                walletLabel: match (true) {
                    $reason === 'ugc_suspension' => WalletCreditMotif::UgcSuspensionRefund->label(),
                    $mission->isPrestation() => WalletCreditMotif::UgcPlaceReleased->label(),
                    default => null,
                },
            );
        }

        return $this->refundToProducer(
            $entry,
            $mission,
            $reason,
            ['refund_channel' => 'wallet', 'kind' => 'ugc_dispute', 'ugc_dispute_id' => $ugcDisputeId],
            WalletCreditMotif::UgcDisputeRefund->label(),
        );
    }

    /**
     * Rend au Producteur tout ce qu'il a payé pour une place UGC payante et n'a pas encore récupéré, part
     * de WeAct comprise (#330). Séquestre bloqué : le total en un seul crédit. Séquestre déjà rendu
     * (suspension de la Face) : le reste seulement. Tout le reste est sans effet : déjà rendu en entier,
     * versé à la Face, paiement en attente, produit seul, entry d'une mission cash.
     *
     * MUST be called inside an existing DB::transaction(), candidature et mission déjà verrouillées.
     *
     * @return int Montant crédité par cet appel ; 0 si rien n'a bougé (Producteur introuvable compris)
     */
    public function refundUgcPlaceInFull(Candidature $candidature, string $reason, WalletCreditMotif $motif, ?int $ugcDisputeId = null): int
    {
        /** @var MissionPaymentCandidature|null $entry */
        $entry = MissionPaymentCandidature::query()
            ->where('candidature_id', $candidature->id)
            ->lockForUpdate()
            ->first();
        $mission = $candidature->mission;

        if ($entry === null
            || ! in_array($entry->escrow_status, [EscrowStatus::Locked, EscrowStatus::Refunded], true)
            || $entry->mission_payment_id !== null
            || ! $mission instanceof Mission
            || $mission->type_mission !== MissionType::Ugc) {
            return 0;
        }

        $paid = $this->paidForUgcPlace($mission);
        $metadata = $ugcDisputeId === null
            ? []
            : ['refund_channel' => 'wallet', 'kind' => 'ugc_dispute', 'ugc_dispute_id' => $ugcDisputeId];

        if ($entry->escrow_status === EscrowStatus::Locked) {
            if ($paid < $entry->montant_face_recoit) {
                Log::critical('MissionPaymentService::refundUgcPlaceInFull — séquestre supérieur au montant payé, rien n\'est rendu', [
                    'entry_id' => $entry->id,
                    'candidature_id' => $candidature->id,
                    'mission_id' => $mission->id,
                ]);

                return 0;
            }
            if (! $this->refundToProducer($entry, $mission, $reason, $metadata, $motif->label(), $paid)) {
                return 0;
            }
            $entry->update(['refunded_total' => $paid]);

            return $paid;
        }

        return $this->refundRestOfUgcPlace($entry, $mission, $paid, $reason, $motif, $metadata);
    }

    /**
     * Séquestre déjà rendu : crédite ce qui manque pour arriver au montant payé. Ne passe pas par
     * refundToProducer, qui réécrirait la date et l'événement du premier remboursement.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function refundRestOfUgcPlace(MissionPaymentCandidature $entry, Mission $mission, int $paid, string $reason, WalletCreditMotif $motif, array $metadata): int
    {
        $alreadyReturned = $this->alreadyReturnedForUgcPlace($entry);
        $rest = $paid - $alreadyReturned;
        if ($rest <= 0) {
            return 0;
        }

        $producerUserId = $this->getUserIdForProducer($mission->producer_id);
        if ($producerUserId === null) {
            Log::warning('MissionPaymentService::refundUgcPlaceInFull — producer user not found', [
                'producer_id' => $mission->producer_id,
                'mission_id' => $mission->id,
            ]);

            return 0;
        }

        $this->walletService->creditDirect($producerUserId, $rest, $motif->label());
        $this->recordMissionAttendanceFinancialEvent(FinancialEventType::Refund, $entry, $rest, [
            'idempotency_key' => FinancialEvent::missionPlaceFeeRefundKey($entry->id),
            'metadata' => [...$metadata, 'reason' => $reason, 'already_refunded' => $alreadyReturned],
        ]);
        $entry->update(['refunded_total' => $paid]);

        return $rest;
    }

    /** Ce que le Producteur a déjà récupéré sur une place UGC dont le séquestre est rendu. */
    private function alreadyReturnedForUgcPlace(MissionPaymentCandidature $entry): int
    {
        // Un paiement arrivé trop tard a tout rendu sans poser `refunded_total` : le journal le dit. Lecture
        // verrouillante : l'instantané de l'appelant peut dater d'avant ce remboursement.
        return (int) ($entry->refunded_total
            ?? FinancialEvent::query()
                ->withIdempotencyKey(FinancialEvent::missionPlaceKeyPrefix(FinancialEventType::Refund).$entry->id)
                ->sharedLock()
                ->value('amount')
            ?? $entry->montant_face_recoit);
    }

    /**
     * Dernière garde avant de fermer une place payée ou de suspendre sa Face : relit le séquestre sous verrou.
     * Encore bloqué, ou une part encore due quand tout devait être rendu, l'exception annule tout.
     *
     * MUST be called inside an existing DB::transaction().
     *
     * @throws UgcPlaceRefundFailed
     */
    public function assertUgcPlaceMoneyReturned(Candidature $candidature, Mission $mission, string $reason, bool $inFull): void
    {
        /** @var MissionPaymentCandidature|null $entry */
        $entry = MissionPaymentCandidature::query()
            ->where('candidature_id', $candidature->id)
            ->lockForUpdate()
            ->first();

        $stillDue = match ($entry?->escrow_status) {
            EscrowStatus::Locked => true,
            EscrowStatus::Refunded => $inFull && $this->alreadyReturnedForUgcPlace($entry) < $this->paidForUgcPlace($mission),
            default => false,
        };
        if ($stillDue) {
            throw new UgcPlaceRefundFailed($candidature->id, $reason);
        }
    }

    /** Payé par le Producteur pour une place : le taux Face n'entre pas dans ce total. */
    private function paidForUgcPlace(Mission $mission): int
    {
        return (new BookingPricing((int) $mission->montant_remuneration, 0.0))->totalProducerPays;
    }

    /**
     * Dénoue une candidature mission UGC post-acceptation (ugc-9-1, D-9.1.d).
     *
     * Sous DB::transaction + lock candidature + lock mission : (1) dénouement argent —
     * une entry escrow `Locked` est remboursée au Producteur (refundUgcCandidatureEscrow),
     * une entry `Pending` in-flight est supprimée (markUgcMissionCandidatureFailed), un
     * produit-seul sans entry = no-op argent ; (2) flip candidature → Cancelled ; (3)
     * réouverture du slot (reopenMissionIfSlotFreed) ; (4) notifications Face (place libérée)
     * + Producteur (remboursement — hybride uniquement, D-9.1.m).
     *
     * Idempotent : no-op + `false` si la candidature est déjà terminale
     * (Cancelled/Rejected/Completed) — protège contre un double crédit sur re-run du sweep
     * ou double-clic release. Réutilisé par le sweep deadline (D-9.1.g), le release
     * Producteur (D-9.1.h) et la décline Face (D-9.1.k). Réutilise
     * refundUgcCandidatureEscrow / markUgcMissionCandidatureFailed (8-4) — 0 réécriture.
     *
     * `$ugcDisputeId` : place close par un litige UGC. Le crédit porte le libellé et l'audit du
     * litige, et aucune des deux notifications (4) ne part : la décision a les siennes.
     *
     * `$onlyBeforeShipment` : libération demandée par le Producteur, refusée (`false`) dès que
     * Candidature::canBeReleasedByProducer dit non : produit envoyé, ou prestation commencée. Relu sous le verrou de la candidature, le premier que prend l'envoi.
     *
     * `$onlyIfNotStarted` : libération qui ne vaut que si le deal n'a pas commencé (compte de la Face
     * supprimé). Autre question que la précédente, relue sous le même verrou (Candidature::dealHasNotStarted).
     *
     * `$fullRefundMotif` : rend tout ce qui a été payé pour la place, part de WeAct comprise, sous ce
     * libellé (refundUgcPlaceInFull). Null : séquestre seul, WeAct garde sa part.
     *
     * `$notify` : faux si l'appelant envoie ses propres messages.
     *
     * @return bool true ssi un dénouement effectif a eu lieu.
     *
     * @throws UgcPlaceRefundFailed si l'argent dû au Producteur n'a pas pu être rendu : rien n'a changé
     */
    public function unwindUgcCandidatureSlot(
        Candidature $candidature,
        PlaceClosedReason $reason,
        ?int $ugcDisputeId = null,
        bool $onlyBeforeShipment = false,
        bool $onlyIfNotStarted = false,
        ?WalletCreditMotif $fullRefundMotif = null,
        bool $notify = true,
    ): bool {
        return $this->closeUgcCandidatureSlot($candidature, $reason, $ugcDisputeId, $onlyBeforeShipment, $onlyIfNotStarted, $fullRefundMotif, $notify) !== null;
    }

    /**
     * Même dénouement que unwindUgcCandidatureSlot, pour l'appelant qui doit annoncer ou enregistrer le
     * montant rendu.
     *
     * @return int|null Montant crédité au Producteur par ce dénouement (0 sans mouvement d'argent) ; null
     *                  si la place n'a pas été libérée
     *
     * @throws UgcPlaceRefundFailed si l'argent dû au Producteur n'a pas pu être rendu : rien n'a changé
     */
    public function closeUgcCandidatureSlot(
        Candidature $candidature,
        PlaceClosedReason $reason,
        ?int $ugcDisputeId = null,
        bool $onlyBeforeShipment = false,
        bool $onlyIfNotStarted = false,
        ?WalletCreditMotif $fullRefundMotif = null,
        bool $notify = true,
    ): ?int {
        return DB::transaction(function () use ($candidature, $reason, $ugcDisputeId, $onlyBeforeShipment, $onlyIfNotStarted, $fullRefundMotif, $notify): ?int {
            /** @var Candidature $locked */
            $locked = Candidature::query()->lockForUpdate()->findOrFail($candidature->id);

            // Idempotence : candidature déjà dénouée / terminale → no-op (pas de double crédit).
            if (in_array($locked->status, [
                CandidatureStatus::Cancelled,
                CandidatureStatus::Rejected,
                CandidatureStatus::Completed,
            ], true)) {
                return null;
            }

            $locked->loadMissing('mission');
            $mission = $locked->mission;

            if (($onlyBeforeShipment && ! $locked->canBeReleasedByProducer())
                || ($onlyIfNotStarted && ! $locked->dealHasNotStarted())) {
                return null;
            }

            /** @var MissionPaymentCandidature|null $entry */
            $entry = $locked->paymentEntry; // HasOne, parentless si hybride

            // Dénouement réservé aux missions UGC : une candidature cash (entry rattachée à un
            // MissionPayment) ne se libère jamais par ce chemin — argent des autres Faces en jeu.
            if (! $mission instanceof Mission
                || $mission->type_mission !== MissionType::Ugc
                || ($entry !== null && $entry->mission_payment_id !== null)) {
                Log::warning('MissionPaymentService::unwindUgcCandidatureSlot — candidature non UGC ignorée', [
                    'candidature_id' => $locked->id,
                    'reason' => $reason->value,
                ]);

                return null;
            }
            // Avant le séquestre et le portefeuille : même ordre que la décision d'un litige sur une
            // autre place de la mission, sinon les deux s'attendent.
            /** @var Mission $lockedMission */
            $lockedMission = Mission::query()->lockForUpdate()->findOrFail($mission->id);
            $refundedAmount = 0;

            if ($fullRefundMotif !== null && $entry !== null && $entry->escrow_status !== EscrowStatus::Pending) {
                // Tout le reste dû, séquestre bloqué ou déjà rendu.
                $refundedAmount = $this->refundUgcPlaceInFull($locked, $reason->value, $fullRefundMotif, $ugcDisputeId);
            } elseif ($entry !== null && $entry->escrow_status === EscrowStatus::Locked) {
                // Hybride réglé : crédite le Producteur du net escrow, escrow Refunded.
                if ($this->refundUgcCandidatureEscrow($locked, $reason->value, $ugcDisputeId)) {
                    $refundedAmount = (int) $entry->montant_face_recoit;
                }
            } elseif ($entry !== null && $entry->escrow_status === EscrowStatus::Pending) {
                // Hybride in-flight : supprime l'entry → libère le slot in-flight.
                $this->markUgcMissionCandidatureFailed($entry, $reason->value);
            }
            // Sinon (produit-seul / pas d'entry) : aucun mouvement d'argent.
            if ($entry !== null) {
                $this->assertUgcPlaceMoneyReturned($locked, $mission, $reason->value, $fullRefundMotif !== null);
            }

            // La raison reste avec la place : son état seul ne dit pas si la Face a renoncé ou n'est pas venue (#341).
            $locked->update([
                'status' => CandidatureStatus::Cancelled,
                'place_closed_reason' => $reason->value,
                'place_closed_at' => now(),
            ]);

            $this->reopenMissionIfSlotFreed($lockedMission);

            if ($ugcDisputeId !== null || ! $notify) {
                return $refundedAmount;
            }

            // Une place prestation dit pourquoi elle est close par ses propres phrases (PrestationPlaceClosure).
            $rawReason = $lockedMission->isPrestation() ? [] : ['reason' => $reason->value];

            // Notifs (D-9.1.m). Ne PAS réutiliser candidature_reset_from_accepted (cash-only).
            $this->notifySafely(
                userId: $this->getUserIdForFace($locked->face_id),
                type: 'mission_candidature_slot_released',
                data: [
                    'message' => 'Votre place sur la mission a été libérée.',
                    'mission_id' => $lockedMission->id,
                    'candidature_id' => $locked->id,
                    'url' => "/face/missions/{$lockedMission->uuid}",
                ] + $rawReason,
            );

            if ($refundedAmount > 0) {
                $wallet = $fullRefundMotif === null && ! $lockedMission->isPrestation() ? 'votre portefeuille' : 'votre portefeuille WeAct';
                $this->notifySafely(
                    userId: $this->getUserIdForProducer($lockedMission->producer_id),
                    type: 'mission_candidature_refunded',
                    data: [
                        'message' => \App\Support\Money::format($refundedAmount)." ont été crédités sur {$wallet} pour la place libérée sur la mission « {$lockedMission->titre} ».",
                        'mission_id' => $lockedMission->id,
                        'candidature_id' => $locked->id,
                        'montant' => $refundedAmount,
                    ] + $rawReason,
                );
            }

            return $refundedAmount;
        }, 3);
    }

    /** FedaPay indique `pending` depuis plus longtemps que cela : plus personne ne doit rester piégé. */
    public const CASH_CHECKOUT_PENDING_MAX_HOURS = 24;

    /** Fenêtre d'initiation : une row sans transaction plus jeune que cela est peut-être en cours d'appel FedaPay. */
    public const CASH_CHECKOUT_INITIATION_GRACE_MINUTES = 10;

    public const CHECKOUT_IN_FLIGHT = 'in_flight';

    public const CHECKOUT_RESETTABLE = 'resettable';

    public const CHECKOUT_SETTLED = 'settled';

    public const CHECKOUT_UNVERIFIABLE = 'unverifiable';

    /** Lot B1 — le Producteur a 24 h (depuis la création du MissionPayment) pour payer sa sélection. */
    public const SELECTION_PAYMENT_WINDOW_HOURS = 24;

    /** Lot B3 : délai laissé à une Face sélectionnée (mission cash payée) pour confirmer sa participation. */
    public const FACE_CONFIRMATION_WINDOW_HOURS = 48;

    /** Lot B3 : délai minimal de confirmation, même quand le tournage arrive avant les 48 h. */
    public const FACE_CONFIRMATION_MIN_HOURS = 12;

    /** Lot B3 : la relance de confirmation part quand il reste au plus ce nombre d'heures. */
    public const FACE_CONFIRMATION_REMINDER_HOURS = 24;

    /** Fenêtre de relance : entre 12 h et 20 h après la création du paiement. */
    public const SELECTION_REMINDER_MIN_AGE_HOURS = 12;

    public const SELECTION_REMINDER_MAX_AGE_HOURS = 20;

    /** À l'échéance, un checkout FedaPay ouvert/repris depuis moins de cela n'est pas réinitialisé par le cron. */
    public const SELECTION_OPEN_CHECKOUT_GRACE_MINUTES = 60;

    public const SELECTION_SETTLED = 'settled';

    public const SELECTION_RESET = 'reset';

    /** Payée, puis annulée et rendue au Producteur : une Face de la sélection a supprimé son compte. */
    public const SELECTION_REFUNDED = 'refunded';

    public const SELECTION_REFUNDED_MESSAGE = "Une Face de cette sélection n'est plus disponible\u{00A0}: la sélection est annulée et votre paiement vous est remboursé sur votre portefeuille.";

    public const SELECTION_IN_FLIGHT = 'in_flight';

    public const SELECTION_UNVERIFIABLE = 'unverifiable';

    public const SELECTION_NOOP = 'noop';

    /** Échéance de paiement d'une sélection : created_at + 24 h (une reprise du checkout ne la repousse pas). */
    public function selectionExpiresAt(MissionPayment $payment): CarbonInterface
    {
        return ($payment->created_at ?? now())->copy()->addHours(self::SELECTION_PAYMENT_WINDOW_HOURS);
    }

    /**
     * Règle une sélection de mission en attente de paiement : payée côté FedaPay → settled ; morte,
     * abandonnée ou annulée par le Producteur → reset ; sinon rien. MUST be called OUTSIDE any DB
     * transaction (appel HTTP FedaPay, markAsPaid).
     *
     * @return string une des constantes SELECTION_* (settled|reset|in_flight|unverifiable|noop)
     */
    public function settleOrResetPendingSelection(
        MissionPayment $payment,
        string $reason,
        bool $respectOpenCheckout,
        bool $callerHoldsLock = false,
    ): string {
        /** @var MissionPayment|null $payment */
        $payment = MissionPayment::query()->find($payment->id);

        if ($payment === null || $payment->status !== MissionPaymentStatus::Pending) {
            return self::SELECTION_NOOP;
        }

        /** @var Mission|null $mission */
        $mission = Mission::query()->find($payment->mission_id);

        if ($mission === null || $mission->status !== MissionStatus::PendingPayment) {
            return self::SELECTION_NOOP;
        }

        if (! $callerHoldsLock && $this->isMissionPaymentLockHeld($payment->mission_id)) {
            return self::SELECTION_IN_FLIGHT;
        }

        $transactionId = $payment->fedapay_transaction_id !== null ? (int) $payment->fedapay_transaction_id : null;
        $fedapayStatus = null;
        $fedapayCreatedAt = null;
        $reference = '';

        if ($transactionId === null) {
            if ($payment->created_at === null
                || $payment->created_at->gt(now()->subMinutes(self::CASH_CHECKOUT_INITIATION_GRACE_MINUTES))) {
                return self::SELECTION_IN_FLIGHT;
            }
        } else {
            try {
                $transaction = $this->fedapayService->retrieveTransaction($transactionId);
                $fedapayStatus = (string) $transaction->status;
                $fedapayCreatedAt = isset($transaction->created_at)
                    ? \Illuminate\Support\Carbon::parse((string) $transaction->created_at)
                    : null;
                $reference = (string) ($transaction->reference ?? $transactionId);
            } catch (\Throwable $e) {
                Log::warning('MissionPaymentService::settleOrResetPendingSelection — FedaPay indisponible, refus par prudence', [
                    'payment_id' => $payment->id,
                    'transaction_id' => $transactionId,
                    'error' => $e->getMessage(),
                ]);

                return self::SELECTION_UNVERIFIABLE;
            }

            if (FedapayService::isPaid($fedapayStatus)) {
                $this->markAsPaid($payment, $reference);

                // Disparue : une Face de la sélection a supprimé son compte, l'argent a été rendu.
                return MissionPayment::query()->whereKey($payment->id)->exists()
                    ? self::SELECTION_SETTLED
                    : self::SELECTION_REFUNDED;
            }

            if (! in_array($fedapayStatus, FedapayService::TERMINAL_FAILED_STATUSES, true) && $respectOpenCheckout) {
                $threshold = now()->subMinutes(self::SELECTION_OPEN_CHECKOUT_GRACE_MINUTES);

                if (($fedapayCreatedAt !== null && $fedapayCreatedAt->gt($threshold))
                    || ($payment->updated_at !== null && $payment->updated_at->gt($threshold))) {
                    return self::SELECTION_IN_FLIGHT;
                }
            }
        }

        $reset = DB::transaction(fn (): bool => $this->resetSelectionForPayment(
            $payment->id,
            $reason,
            $transactionId,
            $fedapayStatus,
        ));

        if (! $reset) {
            return self::SELECTION_NOOP;
        }

        if ($reason === 'selection_payment_expired') {
            $this->queueSelectionExpiredMail($mission, (int) $payment->producer_id);
        }

        return self::SELECTION_RESET;
    }

    /** Email « sélection annulée » : après commit, jamais bloquant. */
    private function queueSelectionExpiredMail(Mission $mission, int $producerId): void
    {
        try {
            /** @var User|null $user */
            $user = User::where('userable_type', Producer::class)
                ->where('userable_id', $producerId)
                ->first();
            $email = trim((string) $user?->email);

            if ($email !== '') {
                Mail::to($email)->queue(new MissionSelectionExpiredMail($mission));
            }
        } catch (\Throwable $e) {
            Log::warning('MissionPaymentService: selection expired email queue failed', [
                'mission_id' => $mission->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Paiement cash Pending auquel la candidature appartient (entry Pending d'un MissionPayment Pending), sinon null. */
    public function pendingCashPaymentFor(Candidature $candidature, bool $lockingRead = false): ?MissionPayment
    {
        // $lockingRead : dans une transaction MySQL (REPEATABLE READ), une lecture simple relit
        // l'instantané pris à la première lecture et ignore une sélection commitée depuis ; une
        // lecture verrouillante voit toujours le dernier état commité.
        $entry = MissionPaymentCandidature::query()
            ->where('candidature_id', $candidature->id)
            ->where('escrow_status', EscrowStatus::Pending->value)
            ->whereNotNull('mission_payment_id')
            ->when($lockingRead, fn ($query) => $query->sharedLock())
            ->first();

        if ($entry === null) {
            return null;
        }

        return MissionPayment::query()
            ->whereKey($entry->mission_payment_id)
            ->where('status', MissionPaymentStatus::Pending->value)
            ->when($lockingRead, fn ($query) => $query->sharedLock())
            ->first();
    }

    /**
     * Whether a parentless hybrid UGC entry is Pending with a FedaPay transaction on this candidature.
     */
    public function hasInFlightHybridPayment(Candidature $candidature): bool
    {
        return MissionPaymentCandidature::query()
            ->where('candidature_id', $candidature->id)
            ->whereNull('mission_payment_id')
            ->where('escrow_status', EscrowStatus::Pending->value)
            ->whereNotNull('fedapay_transaction_id')
            ->exists();
    }

    /**
     * Assesses the cash checkout (Pending MissionPayment) a candidature belongs to, against
     * FedaPay's real status (server-side API, never a browser hint). MUST be called OUTSIDE any
     * DB transaction / row lock (it performs an HTTP call and may settle the payment).
     *
     * - approved / transferred → the payment is settled here (markAsPaid) → `settled`.
     * - pending / created      → `in_flight`, unless pending for > CASH_CHECKOUT_PENDING_MAX_HOURS
     *                            since FedaPay's own creation timestamp → `resettable`.
     * - declined / canceled / expired / refunded → `resettable`.
     * - FedaPay API error      → `unverifiable` (fail closed).
     * - no transaction yet     → initiation window: `in_flight` if the row is younger than
     *                            CASH_CHECKOUT_INITIATION_GRACE_MINUTES or the mission payment
     *                            cache lock is held, else `resettable`.
     *
     * @return array{kind: string, payment_id: int, transaction_id: int|null, fedapay_status: string|null}|null
     *                                                                                                          null when the candidature is not part of a Pending cash selection.
     */
    public function assessCashCheckout(Candidature $candidature): ?array
    {
        /** @var MissionPaymentCandidature|null $entry */
        $entry = MissionPaymentCandidature::query()
            ->where('candidature_id', $candidature->id)
            ->where('escrow_status', EscrowStatus::Pending->value)
            ->whereNotNull('mission_payment_id')
            ->first();

        if ($entry === null) {
            return null;
        }

        /** @var MissionPayment|null $payment */
        $payment = MissionPayment::query()
            ->whereKey($entry->mission_payment_id)
            ->where('status', MissionPaymentStatus::Pending->value)
            ->first();

        if ($payment === null) {
            return null;
        }

        $transactionId = $payment->fedapay_transaction_id !== null ? (int) $payment->fedapay_transaction_id : null;
        $result = fn (string $kind, ?string $status = null): array => [
            'kind' => $kind,
            'payment_id' => $payment->id,
            'transaction_id' => $transactionId,
            'fedapay_status' => $status,
        ];

        if ($transactionId === null) {
            $young = $payment->created_at === null
                || $payment->created_at->gt(now()->subMinutes(self::CASH_CHECKOUT_INITIATION_GRACE_MINUTES));

            return $result($young || $this->isMissionPaymentLockHeld($payment->mission_id)
                ? self::CHECKOUT_IN_FLIGHT
                : self::CHECKOUT_RESETTABLE);
        }

        try {
            $transaction = $this->fedapayService->retrieveTransaction($transactionId);
            $status = (string) $transaction->status;

            if (FedapayService::isPaid($status)) {
                $this->markAsPaid($payment, (string) ($transaction->reference ?? $transactionId));

                // Annulée et rendue au lieu d'être réglée (Face supprimée) : plus de sélection en cours.
                return MissionPayment::query()->whereKey($payment->id)->exists() ? $result(self::CHECKOUT_SETTLED, $status) : null;
            }

            if (in_array($status, FedapayService::TERMINAL_FAILED_STATUSES, true)) {
                return $result(self::CHECKOUT_RESETTABLE, $status);
            }

            $createdAt = isset($transaction->created_at) ? \Illuminate\Support\Carbon::parse((string) $transaction->created_at) : null;

            // Ancre = max(création FedaPay, dernière reprise du checkout) : un Producteur qui reprend
            // son paiement le jour 2 ne doit pas voir sa sélection réinitialisée en plein checkout.
            if ($createdAt !== null && $payment->updated_at !== null && $payment->updated_at->gt($createdAt)) {
                $createdAt = $payment->updated_at;
            }

            if ($createdAt !== null && $createdAt->lt(now()->subHours(self::CASH_CHECKOUT_PENDING_MAX_HOURS))) {
                return $result(self::CHECKOUT_RESETTABLE, $status);
            }

            return $result(self::CHECKOUT_IN_FLIGHT, $status);
        } catch (\Throwable $e) {
            Log::warning('MissionPaymentService::assessCashCheckout — FedaPay indisponible, refus par prudence', [
                'payment_id' => $payment->id,
                'transaction_id' => $transactionId,
                'error' => $e->getMessage(),
            ]);

            return $result(self::CHECKOUT_UNVERIFIABLE);
        }
    }

    private function isMissionPaymentLockHeld(int $missionId): bool
    {
        $lock = Cache::lock("mission_payment_{$missionId}", 5);

        if ($lock->get()) {
            $lock->release();

            return false;
        }

        return true;
    }

    /**
     * Locks a cash selection in markAsPaid's order (payment → entries). Call it BEFORE locking the
     * mission / candidature in the withdraw / reject paths. MUST be inside a DB::transaction().
     */
    public function lockCashSelection(int $paymentId): void
    {
        MissionPayment::query()->lockForUpdate()->find($paymentId);
        MissionPaymentCandidature::query()->where('mission_payment_id', $paymentId)->lockForUpdate()->get();
    }

    /**
     * Resets an abandoned cash selection (see assessCashCheckout → resettable): deletes the Pending
     * MissionPayment and its Pending entries, puts the mission back to Published (selection cleared —
     * candidatures stay Pending), records the PaymentDetached audit if a transaction was attached, and
     * tells the Producer to redo the selection. A late FedaPay approval then hits the webhook's
     * detached-payment path (Producer wallet credit + CRITICAL escalation).
     *
     * MUST be called inside an existing DB::transaction(). Returns false (nothing done) if, under the
     * lock, the payment is no longer Pending or its transaction changed since the assessment.
     *
     * @param  array{kind: string, payment_id: int, transaction_id: int|null, fedapay_status: string|null}  $assessment
     */
    public function resetPendingCashSelection(Candidature $candidature, string $reason, array $assessment): bool
    {
        return $this->resetSelectionForPayment(
            $assessment['payment_id'],
            $reason,
            $assessment['transaction_id'],
            $assessment['fedapay_status'],
        );
    }

    /** Annule une sélection pas encore payée, sans attendre FedaPay (compte supprimé). MUST be inside a DB::transaction(). */
    public function resetPendingSelection(MissionPayment $payment, string $reason): bool
    {
        return $this->resetSelectionForPayment(
            $payment->id,
            $reason,
            $payment->fedapay_transaction_id !== null ? (int) $payment->fedapay_transaction_id : null,
            null,
        );
    }

    /**
     * Corps du reset au niveau paiement (voir resetPendingCashSelection). MUST be inside a DB::transaction().
     * Notification Producteur selon la raison : `selection_payment_expired` → message d'échéance 24 h
     * (l'email part après commit, côté appelant) ; `producer_cancelled_selection` → aucune (c'est lui
     * qui a agi) ; toute autre raison → message historique.
     */
    private function resetSelectionForPayment(int $paymentId, string $reason, ?int $expectedTransactionId, ?string $fedapayStatus): bool
    {
        // Ordre de verrous (aligné sur markAsPaid) : payment → entries → mission.
        $this->lockCashSelection($paymentId);

        /** @var MissionPayment|null $payment */
        $payment = MissionPayment::query()->find($paymentId);

        if ($payment === null
            || $payment->status !== MissionPaymentStatus::Pending
            || ($payment->fedapay_transaction_id !== null ? (int) $payment->fedapay_transaction_id : null) !== $expectedTransactionId) {
            return false;
        }

        /** @var Mission|null $mission */
        $mission = Mission::query()->lockForUpdate()->find($payment->mission_id);

        if ($payment->fedapay_transaction_id !== null) {
            $this->recordDetachedPayment(
                'mission_payment',
                $payment->id,
                (string) $payment->fedapay_transaction_id,
                $fedapayStatus,
                (int) $payment->montant_total_producteur,
                ['mission_id' => $payment->mission_id, 'producer_id' => $payment->producer_id, 'reason' => $reason],
            );
        }

        $payment->entries()->delete();
        $payment->delete();

        if ($mission instanceof Mission && $mission->status === MissionStatus::PendingPayment) {
            $mission->update(['status' => MissionStatus::Published]);
        }

        if ($reason === 'producer_cancelled_selection') {
            return true;
        }

        $url = $mission instanceof Mission ? "/producer/missions/{$mission->uuid}?tab=candidatures" : '/producer/missions';
        $message = $reason === 'face_withdrew_during_payment'
            ? 'Une Face a retiré sa candidature pendant le paiement : votre sélection sur « '.($mission instanceof Mission ? $mission->titre : 'votre mission').' » a été annulée. Refaites-la depuis la page Candidatures. Si un paiement aboutit malgré tout, son montant sera crédité sur votre wallet WeAct.'
            : ($reason === 'selection_payment_expired'
            ? 'Le délai de 24 h pour payer votre sélection sur « '.($mission instanceof Mission ? $mission->titre : 'votre mission').' » est dépassé : la sélection a été annulée. Vous pouvez en refaire une.'
            : 'Le paiement de votre sélection n\'a pas abouti : la sélection a été annulée, veuillez la refaire.');

        $this->notifySafely(
            userId: $this->getUserIdForProducer((int) $payment->producer_id),
            type: 'mission_selection_reset',
            data: [
                'message' => $message,
                'mission_id' => $payment->mission_id,
                'reason' => $reason,
                'url' => $url,
            ],
        );

        return true;
    }

    /** Clé d'idempotence du crédit d'un paiement détaché, aussi lue pour savoir s'il a déjà été rendu. */
    public static function detachedCreditKey(string $transactionId): string
    {
        return "detached_cash_late_credit:{$transactionId}";
    }

    /**
     * Resolves a late approval against the PaymentDetached audit of this transaction: credits the
     * Producer (idempotent) and reports what happened.
     *
     * @param  \Closure(): ?int  $paidAmountResolver  amount FedaPay charged, from the signed event
     * @return int|null amount credited to the Producer wallet (now OR by an earlier delivery),
     *                  null when nothing could be credited (no audit / no amount / not creditable)
     */
    public function creditDetachedPayment(string $transactionId, \Closure $paidAmountResolver, ?string $fedapayRef = null): ?int
    {
        /** @var FinancialEvent|null $detachment */
        $detachment = FinancialEvent::query()
            ->where('fedapay_ref', $transactionId)
            ->where('type', FinancialEventType::PaymentDetached->value)
            ->first();

        if ($detachment === null) {
            return null;
        }

        $already = FinancialEvent::query()
            ->where('idempotency_key', self::detachedCreditKey($transactionId))
            ->first();

        if ($already !== null) {
            return (int) $already->amount;
        }

        $paidAmount = $paidAmountResolver();

        if ($paidAmount === null) {
            return null;
        }

        $this->creditProducerForDetachedCashPayment($detachment, $paidAmount, $transactionId, $fedapayRef);

        return FinancialEvent::query()
            ->where('idempotency_key', self::detachedCreditKey($transactionId))
            ->exists() ? $paidAmount : null;
    }

    /**
     * Closes the loop on a late approval of a transaction recorded as PaymentDetached for a cash
     * selection: credits the Producer's wallet with the amount FedaPay actually charged (from the
     * signed webhook event). Idempotent on the transaction id. The detached selection itself is
     * NEVER settled. Returns true only when a credit was made now.
     */
    public function creditProducerForDetachedCashPayment(FinancialEvent $detachment, int $paidAmount, string $transactionId, ?string $fedapayRef = null): bool
    {
        /** @var array<string, mixed> $metadata */
        $metadata = is_array($detachment->metadata) ? $detachment->metadata : [];

        if (! in_array($metadata['entity_type'] ?? null, ['mission_payment', 'mission_payment_candidature'], true) || $paidAmount <= 0) {
            return false;
        }

        $producerUserId = isset($metadata['producer_id']) ? $this->getUserIdForProducer((int) $metadata['producer_id']) : null;

        if ($producerUserId === null) {
            return false;
        }

        $credited = DB::transaction(function () use ($transactionId, $paidAmount, $producerUserId, $metadata, $fedapayRef): bool {
            if (User::isDeletedAccount($producerUserId, lock: true)) {
                $this->manualRefunds->record($transactionId, $paidAmount, $fedapayRef ?? $transactionId, [
                    'mission_id' => $metadata['mission_id'] ?? null,
                    'candidature_id' => $metadata['candidature_id'] ?? null,
                ]);

                return false;
            }

            $event = FinancialEvent::firstOrCreate(
                ['idempotency_key' => self::detachedCreditKey($transactionId)],
                [
                    'type' => FinancialEventType::Refund,
                    'booking_id' => null,
                    'amount' => $paidAmount,
                    'fedapay_ref' => $transactionId,
                    'status' => 'completed',
                    'metadata' => array_merge($metadata, ['reason' => 'detached_payment_late_approval']),
                ],
            );

            if (! $event->wasRecentlyCreated) {
                return false;
            }

            $this->walletService->creditDirect(
                $producerUserId,
                $paidAmount,
                'Paiement de sélection reçu après annulation de la sélection — remboursement de '.\App\Support\Money::format($paidAmount).'',
            );

            return true;
        }, 3);

        if ($credited) {
            $this->notifySafely(
                userId: $producerUserId,
                type: 'mission_detached_payment_credited',
                data: [
                    'message' => 'Votre paiement de '.\App\Support\Money::format($paidAmount)." est arrivé après l'annulation de la sélection : il a été crédité sur votre portefeuille.",
                    'mission_id' => $metadata['mission_id'] ?? null,
                    'url' => '/producer/wallet',
                    'montant' => $paidAmount,
                ],
            );
        }

        return $credited;
    }

    /**
     * Réouvre une mission UGC `Closed` quand un slot vient de se libérer (ugc-9-1, D-9.1.e).
     *
     * Sous le lock mission déjà tenu par l'appelant : repasse `Closed → Published` SSI il
     * reste de la capacité (engagedCandidaturesCount < nombre_faces_voulu) ET la deadline de
     * candidature n'est pas dépassée : Mission::freePlaceOpenUntil, aussi lue pour annoncer la
     * réouverture avant une décision de litige. Réouverture interne programmatique — distincte de
     * MissionService::reopenMission (HTTP, sans garde capacité/deadline). Garde conservatrice :
     * une deadline nulle (indéfinie) ne rouvre PAS.
     */
    private function reopenMissionIfSlotFreed(Mission $lockedMission): void
    {
        if ($lockedMission->status === MissionStatus::Closed && $lockedMission->freePlaceOpenUntil() !== null) {
            $lockedMission->update(['status' => MissionStatus::Published]);
        }
    }

    /**
     * Check if the mission has a paid payment (guard for progression).
     */
    public function hasPaidPayment(Mission $mission): bool
    {
        return MissionPayment::where('mission_id', $mission->id)
            ->where('status', MissionPaymentStatus::Paid)
            ->exists();
    }

    public function hasUnconfirmedSelectedFaces(Mission $mission): bool
    {
        /** @var MissionPayment|null $payment */
        $payment = $mission->payment;

        if (! $payment) {
            return false;
        }

        $selectedCandidatureIds = $payment->entries()->pluck('candidature_id');

        if ($selectedCandidatureIds->isEmpty()) {
            return false;
        }

        return Candidature::whereIn('id', $selectedCandidatureIds)
            ->where('status', CandidatureStatus::Accepted->value)
            ->exists();
    }

    /**
     * Get the User ID for a given Face profile ID.
     */
    private function getUserIdForFace(int $faceId): ?int
    {
        /** @var User|null $user */
        $user = User::where('userable_type', Face::class)
            ->where('userable_id', $faceId)
            ->first();

        return $user?->id;
    }

    /**
     * Get the User ID for a given Producer profile ID.
     */
    private function getUserIdForProducer(int $producerId): ?int
    {
        /** @var User|null $user */
        $user = User::where('userable_type', Producer::class)
            ->where('userable_id', $producerId)
            ->first();

        return $user?->id;
    }

    /**
     * Create a notification silently (non-fatal on failure).
     *
     * @param  array<string, mixed>  $data
     */
    private function notifySafely(?int $userId, string $type, array $data): void
    {
        if ($userId === null) {
            return;
        }

        try {
            Notification::create([
                'user_id' => $userId,
                'type' => $type,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            Log::warning('MissionPaymentService: notification failed', [
                'user_id' => $userId,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
