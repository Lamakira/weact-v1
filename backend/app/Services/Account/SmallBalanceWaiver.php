<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Enums\FinancialEventType;
use App\Exceptions\AccountDeletionRefusedException;
use App\Http\Requests\Booking\WithdrawWalletRequest;
use App\Models\FinancialEvent;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use App\Support\Money;

/**
 * Solde sous le minimum de retrait : il ne peut pas être versé, et bloquait donc la suppression du compte
 * pour toujours. La personne peut y renoncer (décision du Product Owner, 2026-12-17), elle seule : ni
 * l'admin, ni l'application à sa place.
 *
 * L'argent reste sur le compte FedaPay de WeAct. Il n'entre ni dans les retraits ni dans les commissions
 * montrés à l'admin : il a sa propre ligne dans les finances.
 */
final class SmallBalanceWaiver
{
    public const REFUSED_CODE = 'BALANCE_WAIVER_REQUIRED';

    public function __construct(private readonly WalletService $wallet) {}

    /**
     * Ce à quoi la personne peut renoncer ; null si son solde est nul ou peut être retiré.
     *
     * @return array{amount: int, minimum: int}|null
     */
    public static function offer(User $user): ?array
    {
        $balance = (int) $user->balance;

        return $balance > 0 && $balance < WithdrawWalletRequest::MIN_AMOUNT
            ? ['amount' => $balance, 'minimum' => WithdrawWalletRequest::MIN_AMOUNT]
            : null;
    }

    /**
     * @param  int|null  $accepted  Montant auquel la personne a dit renoncer
     *
     * @throws AccountDeletionRefusedException Pas de renoncement, ou pour un autre montant que le solde
     */
    public static function assertAccepted(User $user, ?int $accepted): void
    {
        $balance = max(0, (int) $user->balance);
        $offer = self::offer($user);

        if ($accepted === ($offer['amount'] ?? null) && ($balance === 0 || $offer !== null)) {
            return;
        }

        throw new AccountDeletionRefusedException(
            $accepted !== null
                ? "Votre solde a changé\u{00A0}: il est maintenant de ".Money::format($balance).'. Vérifiez-le avant de supprimer votre compte.'
                : 'Votre portefeuille contient encore '.Money::format($balance)."\u{00A0}: cochez la case pour y renoncer, ou gardez votre compte.",
            self::REFUSED_CODE,
            details: ['waivable_balance' => $offer],
        );
    }

    /** Pour l'admin : il ne peut pas renoncer à la place de la personne. */
    public static function refuseForAdmin(?User $user): void
    {
        $offer = $user === null ? null : self::offer($user);

        if ($offer !== null) {
            throw new AccountDeletionRefusedException(
                'Ce compte contient encore '.Money::format($offer['amount']).', sous le minimum de retrait de '.Money::format($offer['minimum'])
                    .". Seule la personne peut y renoncer\u{00A0}: demandez-lui de supprimer son compte elle-même, dans son profil, section «\u{00A0}Mes données personnelles\u{00A0}».",
            );
        }
    }

    /**
     * Sous le verrou de la ligne `users`, dans la transaction de la suppression : relit le solde, et le
     * met à zéro par un mouvement du portefeuille.
     */
    public function settle(User $locked, ?int $accepted): void
    {
        self::assertAccepted($locked, $accepted);

        if ($accepted === null) {
            return;
        }

        $movement = $this->wallet->debit($locked->id, $accepted, WalletTransaction::WAIVED_DESCRIPTION, status: 'completed');

        FinancialEvent::create([
            'type' => FinancialEventType::BalanceWaived,
            'booking_id' => null,
            'amount' => $accepted,
            'idempotency_key' => 'balance_waived_'.$movement->reference,
            'status' => 'completed',
            'metadata' => ['wallet_transaction_id' => $movement->id, 'user_id' => $locked->id],
        ]);
    }
}
