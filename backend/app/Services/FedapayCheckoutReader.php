<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Où en est, chez FedaPay, un paiement que la base n'a pas encore vu aboutir. Un paiement abandonné
 * ne retient rien au-delà de ABANDONED_AFTER_HOURS : FedaPay peut laisser une transaction ouverte sans fin.
 *
 * Appelle FedaPay : jamais dans une transaction de base de données.
 */
final class FedapayCheckoutReader
{
    public const ABANDONED_AFTER_HOURS = 24;

    /** Refusé, annulé ou expiré. */
    public const DEAD = 'dead';

    /** Encaissé, pas encore enregistré chez nous. */
    public const RECEIVED = 'received';

    public const OPEN = 'open';

    public const ABANDONED = 'abandoned';

    public const UNREACHABLE = 'unreachable';

    public const UNREACHABLE_MESSAGE = "Impossible de vérifier un paiement en cours auprès de FedaPay\u{00A0}: réessayez dans quelques minutes.";

    public function __construct(private readonly FedapayService $fedapay) {}

    /**
     * @param  CarbonInterface|null  $openedAt  repli si FedaPay ne date pas la transaction
     * @return self::DEAD|self::RECEIVED|self::OPEN|self::ABANDONED|self::UNREACHABLE
     */
    public function read(int $transactionId, ?CarbonInterface $openedAt = null): string
    {
        try {
            $transaction = $this->fedapay->retrieveTransaction($transactionId);
        } catch (\Throwable $e) {
            Log::warning('Paiement FedaPay impossible à vérifier avant une suppression', [
                'transaction_id' => $transactionId,
                'error' => $e->getMessage(),
            ]);

            return self::UNREACHABLE;
        }

        $status = (string) $transaction->status;

        if (in_array($status, FedapayService::TERMINAL_FAILED_STATUSES, true)) {
            return self::DEAD;
        }

        if (in_array($status, ['approved', 'transferred'], true)) {
            return self::RECEIVED;
        }

        if (isset($transaction->created_at)) {
            $openedAt = Carbon::parse((string) $transaction->created_at);
        }

        return self::isRecent($openedAt) ? self::OPEN : self::ABANDONED;
    }

    public static function isRecent(?CarbonInterface $openedAt): bool
    {
        return $openedAt === null || $openedAt->gt(now()->subHours(self::ABANDONED_AFTER_HOURS));
    }
}
