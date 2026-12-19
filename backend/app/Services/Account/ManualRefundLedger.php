<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Enums\FinancialEventType;
use App\Models\FinancialEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Argent payé par un Producteur dont le compte a été supprimé entre-temps. Son portefeuille n'est
 * plus lu par personne : rien n'est crédité, rien ne s'ouvre. L'encaissement est noté ici, l'admin
 * reçoit une alerte et rembourse à la main (docs/runbook-ugc-commission-refund.md, § 8).
 * Même registre pour un paiement encaissé sur un complément de commission annulé : le Producteur est
 * toujours là, mais il ne devait plus rien.
 */
final class ManualRefundLedger
{
    public const STATUS_DUE = 'manual_refund_due';

    public const STATUS_DONE = 'manual_refund_done';

    public const REASON_PRODUCER_DELETED = 'producer_account_deleted';

    public const REASON_SUPPLEMENT_CANCELLED = 'commission_supplement_cancelled';

    /**
     * Note l'encaissement et alerte l'admin, une seule fois par transaction FedaPay. À appeler
     * dans la transaction qui constate le paiement ; l'alerte part après le commit.
     *
     * @param  array<string, mixed>  $context  ids de l'objet payé
     * @param  bool  $knownTransaction  faux si aucune transaction FedaPay n'est connue : $transactionId est
     *                                  alors une clé à nous, à passer telle quelle à markRefunded()
     * @param  self::REASON_*  $reason  pourquoi l'argent est à rendre ; choisit les mots de l'alerte
     */
    public function record(string $transactionId, int $amount, string $fedapayRef, array $context, ?int $bookingId = null, bool $knownTransaction = true, string $reason = self::REASON_PRODUCER_DELETED): void
    {
        $event = FinancialEvent::firstOrCreate(
            ['idempotency_key' => self::STATUS_DUE.":{$transactionId}"],
            [
                'type' => FinancialEventType::PaymentConfirmed,
                'booking_id' => $bookingId,
                'amount' => $amount,
                'fedapay_ref' => $transactionId,
                'status' => self::STATUS_DUE,
                'metadata' => [
                    ...$context,
                    'fedapay_transaction_id' => $knownTransaction ? $transactionId : null,
                    'fedapay_reference' => $fedapayRef,
                    'reason' => $reason,
                ],
            ],
        );

        if (! $event->wasRecentlyCreated) {
            return;
        }

        if (! $knownTransaction) {
            DB::afterCommit(fn () => Log::critical(
                'Argent dû à un Producteur au compte supprimé, sans transaction FedaPay connue — à rembourser par dépôt Mobile Money, puis à noter avec markRefunded (runbook remboursement commission UGC, § 8). Rien n\'a été crédité.',
                ['ligne_a_cloturer' => $transactionId, 'montant' => $amount, 'booking_id' => $bookingId, ...$context],
            ));

            return;
        }

        $received = $reason === self::REASON_SUPPLEMENT_CANCELLED
            ? 'Paiement reçu sur un complément de commission annulé'
            : 'Paiement reçu d\'un Producteur au compte supprimé';

        DB::afterCommit(fn () => Log::critical(
            $received.' — à rembourser à la main : bouton « Rembourser » de FedaPay si le paiement vient de MTN, dépôt Mobile Money sinon. Rien n\'a été crédité ni ouvert.',
            [
                'transaction_fedapay' => $transactionId,
                'reference_fedapay' => $fedapayRef,
                'montant' => $amount,
                'booking_id' => $bookingId,
                ...$context,
            ],
        ));
    }

    public function isRecorded(string $transactionId): bool
    {
        return FinancialEvent::existsForKey(self::STATUS_DUE.":{$transactionId}");
    }

    /** Le remboursement fait dans FedaPay est confirmé par son webhook. Faux si rien n'était à rembourser. */
    public function markRefunded(string $transactionId): bool
    {
        $due = FinancialEvent::query()->withIdempotencyKey(self::STATUS_DUE.":{$transactionId}")->first();

        if ($due === null) {
            return false;
        }

        FinancialEvent::firstOrCreate(
            ['idempotency_key' => self::STATUS_DONE.":{$transactionId}"],
            [
                'type' => FinancialEventType::Refund,
                'booking_id' => $due->booking_id,
                'amount' => $due->amount,
                'fedapay_ref' => $transactionId,
                'status' => self::STATUS_DONE,
                'metadata' => $due->metadata,
            ],
        );

        return true;
    }
}
