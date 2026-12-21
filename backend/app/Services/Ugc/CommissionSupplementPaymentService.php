<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\CommissionSupplementStatus;
use App\Enums\FinancialEventType;
use App\Models\CommissionSupplement;
use App\Models\FinancialEvent;
use App\Models\User;
use App\Services\Account\ManualRefundLedger;
use App\Services\FedapayService;
use App\Support\FedapayPollCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Paiement du complément de commission (#318, contrat C10), calqué sur la commission de publication
 * d'une mission UGC (UgcCommissionPaymentService::initiateForMission / markMissionCommissionPaid) :
 * checkout FedaPay, règlement par le webhook ou, en secours, par le polling.
 *
 * Le règlement ne lève jamais d'exception sur un statut inattendu (il journalise), `transferred`
 * vaut payé (le webhook le ramène à `approved`), et il est idempotent sous verrou : un second
 * webhook ne crédite rien deux fois. Payé : le complément compte dans les revenus admin
 * (PlatformRevenueService) avec un FinancialEvent, et le Producteur retrouve l'accès aux UGC si
 * rien d'autre ne le bloque. Annulé (commission du deal rendue, ou décision de l'admin) : il ne se paie plus, et un paiement
 * reçu quand même est noté à rembourser à la main (ManualRefundLedger) sans rien régler.
 *
 * Ne pas enregistrer en singleton : `lastPaymentStatus` est propre à la requête.
 */
class CommissionSupplementPaymentService
{
    /** Clé d'idempotence du FinancialEvent d'un complément payé ; l'id du complément suit. */
    public const PAID_EVENT_KEY = 'commission_supplement_paid:';

    /** Clé d'idempotence du FinancialEvent d'un complément payé puis rendu avec la commission (UgcRefundService). */
    public const REFUNDED_EVENT_KEY = 'commission_supplement_refund:';

    /** Complément annulé, rien d'encaissé : état final. */
    public const STATUS_CANCELLED = 'cancelled';

    /** Complément annulé mais payé : état final, le paiement est à rendre au Producteur. */
    public const STATUS_CANCELLED_TO_REFUND = 'cancelled_to_refund';

    private string $lastPaymentStatus = 'pending';

    public function __construct(
        private readonly FedapayService $fedapayService,
        private readonly ManualRefundLedger $manualRefunds,
    ) {}

    /**
     * @return array{supplement: CommissionSupplement, checkout_url: string}
     *
     * @throws ValidationException
     */
    public function initiate(CommissionSupplement $supplement, User $producer): array
    {
        $lock = Cache::lock("commission_supplement_{$supplement->id}", 30);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'status' => ['Un paiement est déjà en cours pour ce complément.'],
            ]);
        }

        try {
            /** @var CommissionSupplement $supplement */
            $supplement = CommissionSupplement::query()->findOrFail($supplement->id);

            $this->assertPayable($supplement);

            if ($supplement->fedapay_transaction_id !== null) {
                $existing = $this->fedapayService->retrieveTransaction((int) $supplement->fedapay_transaction_id);

                if (! in_array($existing->status, FedapayService::TERMINAL_FAILED_STATUSES, true)) {
                    $regenerated = $this->fedapayService->regenerateTokenFromTransaction($existing);

                    return ['supplement' => $supplement, 'checkout_url' => $regenerated['checkout_url']];
                }

                $supplement->update(['fedapay_transaction_id' => null]);
            }

            $result = $this->fedapayService->initiatePaymentForCommissionSupplement($supplement, $producer, Str::uuid()->toString());

            return DB::transaction(function () use ($supplement, $result): array {
                /** @var CommissionSupplement $locked */
                $locked = CommissionSupplement::query()->lockForUpdate()->findOrFail($supplement->id);
                // Annulé pendant l'appel à FedaPay : l'adresse de paiement n'est jamais donnée.
                $this->assertPayable($locked);

                if ($locked->fedapay_transaction_id === null) {
                    $locked->update(['fedapay_transaction_id' => (string) $result['fedapay_transaction_id']]);
                }

                return ['supplement' => $locked->fresh() ?? $locked, 'checkout_url' => $result['checkout_url']];
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertPayable(CommissionSupplement $supplement): void
    {
        $refusal = match ($supplement->status) {
            CommissionSupplementStatus::Pending => null,
            CommissionSupplementStatus::Paid => 'Ce complément est déjà payé.',
            CommissionSupplementStatus::Cancelled => $supplement->cancelledByAdmin()
                ? 'Ce complément a été annulé par un administrateur. Vous n\'avez rien à payer.'
                : "Ce complément est annulé\u{00A0}: la commission de ce deal vous a été rendue. Vous n'avez rien à payer.",
            CommissionSupplementStatus::Refunded => 'Ce complément vous a été rendu.',
        };

        if ($refusal !== null) {
            throw ValidationException::withMessages(['status' => [$refusal]]);
        }
    }

    /**
     * Règle un paiement approuvé (ou `transferred`). Idempotent sous verrou ; ne lève jamais
     * d'exception sur un complément déjà payé, rendu ou annulé.
     */
    public function markPaid(CommissionSupplement $supplement, string $fedapayRef): CommissionSupplement
    {
        return DB::transaction(function () use ($supplement, $fedapayRef): CommissionSupplement {
            /** @var CommissionSupplement|null $locked */
            $locked = CommissionSupplement::query()->lockForUpdate()->find($supplement->id);

            if ($locked === null) {
                Log::critical('Complément de commission introuvable au règlement — argent encaissé, rien de réglé, réconciliation manuelle requise', [
                    'commission_supplement_id' => $supplement->id,
                    'fedapay_ref' => $fedapayRef,
                ]);

                return $supplement;
            }

            if (in_array($locked->status, [CommissionSupplementStatus::Paid, CommissionSupplementStatus::Refunded], true)) {
                // idempotent : `transferred` après `approved`, webhook rejoué, polling ; rendu, il ne redevient pas payé
                return $locked;
            }

            if ($locked->status === CommissionSupplementStatus::Cancelled) {
                // Une ligne et une alerte par transaction FedaPay : un webhook rejoué n'ajoute rien.
                $this->manualRefunds->record(
                    (string) $locked->fedapay_transaction_id,
                    (int) $locked->amount,
                    $fedapayRef,
                    ['commission_supplement_id' => $locked->id, 'producer_user_id' => $locked->producer_user_id],
                    reason: ManualRefundLedger::REASON_SUPPLEMENT_CANCELLED,
                );

                return $locked;
            }

            $locked->update(['status' => CommissionSupplementStatus::Paid, 'paid_at' => now()]);

            $report = $locked->reliabilityReport;
            FinancialEvent::firstOrCreate(
                ['idempotency_key' => self::PAID_EVENT_KEY.$locked->id],
                [
                    'type' => FinancialEventType::PaymentConfirmed,
                    'booking_id' => null,
                    'amount' => $locked->amount,
                    'fedapay_ref' => $fedapayRef,
                    'status' => 'confirmed',
                    'metadata' => [
                        'kind' => 'commission_supplement',
                        'commission_supplement_id' => $locked->id,
                        'reliability_report_id' => $locked->reliability_report_id,
                        'producer_user_id' => $locked->producer_user_id,
                        'deal_type' => $report->owner_type,
                        'deal_id' => $report->owner_id,
                        'fedapay_transaction_id' => $locked->fedapay_transaction_id,
                    ],
                ],
            );

            Log::info('Complément de commission payé', [
                'commission_supplement_id' => $locked->id,
                'fedapay_ref' => $fedapayRef,
            ]);

            return $locked->fresh() ?? $locked;
        });
    }

    /** Paiement refusé ou annulé : le complément garde son statut ; encore dû, le Producteur peut recommencer. */
    public function markFailed(CommissionSupplement $supplement, string $fedapayRef, string $reason): void
    {
        Log::info('Complément de commission : paiement non abouti, statut du complément inchangé', [
            'commission_supplement_id' => $supplement->id,
            'fedapay_ref' => $fedapayRef,
            'reason' => $reason,
            'status' => $supplement->status->value,
        ]);
    }

    /**
     * Secours du webhook : lit FedaPay et règle si le paiement est encaissé. Un complément annulé répond
     * toujours un état final : le Producteur n'attend plus rien, un paiement tardif est noté à rembourser.
     */
    public function checkAndProcess(CommissionSupplement $supplement): CommissionSupplement
    {
        // Rendu avec la commission du deal : il a été payé, plus rien à lire chez FedaPay.
        if (in_array($supplement->status, [CommissionSupplementStatus::Paid, CommissionSupplementStatus::Refunded], true)) {
            $this->lastPaymentStatus = 'paid';

            return $supplement;
        }

        $isCancelled = $supplement->status === CommissionSupplementStatus::Cancelled;

        if ($isCancelled && $supplement->fedapay_transaction_id !== null
            && $this->manualRefunds->isRecorded((string) $supplement->fedapay_transaction_id)) {
            $this->lastPaymentStatus = self::STATUS_CANCELLED_TO_REFUND;

            return $supplement;
        }

        if ($supplement->fedapay_transaction_id === null) {
            $this->lastPaymentStatus = $isCancelled ? self::STATUS_CANCELLED : 'pending';

            return $supplement;
        }

        $transaction = FedapayPollCache::remember(
            (int) $supplement->fedapay_transaction_id,
            fn () => $this->fedapayService->retrieveTransaction((int) $supplement->fedapay_transaction_id),
        );

        if (FedapayService::isPaid((string) $transaction->status)) {
            $settled = $this->markPaid($supplement, (string) ($transaction->reference ?? 'fedapay_poll'));
            // Relu sous verrou : le complément a pu être annulé entre-temps.
            $this->lastPaymentStatus = $settled->status === CommissionSupplementStatus::Cancelled
                ? self::STATUS_CANCELLED_TO_REFUND
                : 'paid';

            return $settled;
        }

        if ($isCancelled) {
            $this->lastPaymentStatus = self::STATUS_CANCELLED;

            return $supplement;
        }

        $this->lastPaymentStatus = in_array($transaction->status, FedapayService::TERMINAL_FAILED_STATUSES, true)
            ? 'failed'
            : 'pending';

        return $supplement;
    }

    public function lastPaymentStatus(): string
    {
        return $this->lastPaymentStatus;
    }
}
