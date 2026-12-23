<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionPaymentStatus;
use App\Enums\MissionStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Mission;
use App\Models\MissionPayment;
use App\Models\MissionPaymentCandidature;
use App\Models\Producer;
use App\Models\UgcDispute;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WithdrawalRequest;
use App\Services\Account\OpenPaymentCheck;
use App\Services\Account\SmallBalanceWaiver;

/**
 * Source unique des raisons pour lesquelles un compte (User + Face/Producer)
 * ne peut pas être supprimé : argent détenu, dû ou en vol. Utilisée par la
 * suppression self-service (UserDataController) ET par les suppressions admin
 * (Face / Producer), pour que les deux chemins refusent exactement pareil.
 * Seul écart : un litige UGC ouvert ne retient que les suppressions admin (adminBlockers).
 *
 * Un paiement FedaPay encore ouvert se vérifie auprès de FedaPay : App\Services\Account\OpenPaymentCheck,
 * appelé à côté de cette garde par les mêmes chemins.
 *
 * Lecture pure : aucun mouvement d'argent. Les séquestres `Locked` passent par
 * LockedEscrowGuard (même règle que la garde admin historique).
 */
final class AccountDeletionGuard
{
    /**
     * Phrases françaises, une par raison de blocage ; vide = suppression possible.
     *
     * @return list<string>
     */
    public static function blockers(User $user): array
    {
        $blockers = [];

        $balance = (int) $user->balance;
        // Sous le minimum de retrait, la personne peut y renoncer : SmallBalanceWaiver, après toutes ces raisons.
        if ($balance > 0 && SmallBalanceWaiver::offer($user) === null) {
            $blockers[] = 'Votre portefeuille contient encore '.\App\Support\Money::format($balance).' : retirez-les avant de supprimer votre compte.';
        }

        $hasPendingWithdrawal = WithdrawalRequest::query()
            ->where('user_id', $user->id)
            ->where('status', 'pending')
            ->exists();

        // Auto FedaPay withdrawal: the debit stays `pending` until the payout settles;
        // a payout.failed would re-credit the (anonymized) wallet.
        $hasPendingWalletDebit = WalletTransaction::query()
            ->where('user_id', $user->id)
            ->where('type', 'debit')
            ->where('status', 'pending')
            ->exists();

        if ($hasPendingWithdrawal || $hasPendingWalletDebit) {
            $blockers[] = 'Une demande de retrait est en cours de traitement : attendez son traitement avant de supprimer votre compte.';
        }

        if (self::hasMoneyInPlay($user)) {
            $blockers[] = 'Un booking ou une mission est en cours avec de l\'argent en jeu : terminez-le ou contactez le support.';
        }

        if (self::hasPaidUgcCommissionInFlight($user)) {
            $blockers[] = 'Une commission UGC est en cours sur une mission ou un booking : attendez sa clôture ou contactez le support.';
        }

        if (self::isInSelectionBeingPaid($user)) {
            $blockers[] = "Un Producteur est en train de payer une sélection où vous figurez\u{00A0}: réessayez dans 24 heures.";
        }

        return $blockers;
    }

    /**
     * Raisons de refuser la suppression d'un profil par l'admin : celles de la suppression
     * self-service, plus un litige UGC ouvert, que l'admin peut trancher lui-même avant.
     *
     * @return list<string>
     */
    public static function adminBlockers(User $user): array
    {
        $blockers = self::blockers($user);

        if (UgcDispute::query()->open()->involving($user)->exists()) {
            $blockers[] = "Un litige UGC est ouvert sur un deal de ce compte\u{00A0}: tranchez-le avant de supprimer le profil.";
        }

        return $blockers;
    }

    /**
     * Escrow locked, absence/late-cancellation awaiting settlement, open dispute,
     * or a payment that FedaPay may still settle (checkout started, not paid yet).
     */
    private static function hasMoneyInPlay(User $user): bool
    {
        $userable = $user->userable;

        if ($userable instanceof Face && LockedEscrowGuard::forFace($userable)) {
            return true;
        }
        if ($userable instanceof Producer && LockedEscrowGuard::forProducer($userable)) {
            return true;
        }

        // Bookings.face_id / producer_id are users.id.
        $hasUnsettledBooking = Booking::query()
            ->where(fn ($q) => $q->where('face_id', $user->id)->orWhere('producer_id', $user->id))
            ->where(function ($q) use ($user): void {
                $q->whereHas('escrowTransaction', fn ($e) => $e->where('status', EscrowStatus::Locked->value))
                    ->orWhere(fn ($b) => $b->pendingSettlement())
                    ->orWhere(fn ($b) => $b->whereNotNull('disputed_at')->whereNull('dispute_resolved_at'))
                    // FedaPay checkout started while the booking still awaits payment.
                    ->orWhere(fn ($b) => $b->whereNotNull('fedapay_transaction_id')
                        ->where('status', BookingStatus::Accepted->value)
                        // La règle vise un booking classique pas encore payé. Un booking UGC accepté a payé
                        // sa commission : sa Face peut partir, la suppression clôt le deal et rend la
                        // commission au Producteur (spec #308, décision 1 du PO, 2026-12-17).
                        ->when($user->userable_type === Face::class, fn ($q) => $q->where(fn ($unpaid) => $unpaid
                            ->whereNull('commission_paid_at')
                            ->orWhereRaw("BINARY type_contenu <> 'UGC'"))));
            })
            ->exists();

        if ($hasUnsettledBooking) {
            return true;
        }

        // Mission / paid UGC candidature escrow (face_id = faces.id, producer_id = producers.id).
        // A paid UGC place still being paid is OpenPaymentCheck's: it blocks for 24 h at most.
        $entries = MissionPaymentCandidature::query()->where('escrow_status', EscrowStatus::Locked->value);

        if ($user->userable_type === Face::class && $user->userable_id !== null) {
            // Lot B4 : une place libérée (Face expirée) garde l'argent du Producer, pas celui de la Face.
            return (clone $entries)->where('face_id', $user->userable_id)->whereNull('freed_at')->exists();
        }

        if ($user->userable_type === Producer::class && $user->userable_id !== null) {
            if ((clone $entries)->whereHas('missionPayment', fn ($q) => $q->where('producer_id', $user->userable_id))->exists()) {
                return true;
            }

            // Mission payment pending with a FedaPay transaction opened.
            return MissionPayment::query()
                ->where('producer_id', $user->userable_id)
                ->where('status', MissionPaymentStatus::Pending->value)
                ->whereNotNull('fedapay_transaction_id')
                ->where('created_at', '>', now()->subHours(OpenPaymentCheck::BLOCKING_HOURS))
                ->exists();
        }

        return false;
    }

    /**
     * Face figurant dans une sélection de mission classique en cours de paiement : le Producteur
     * paierait une place que plus personne ne peut tenir. Passé 24 h, OpenPaymentCheck interroge FedaPay.
     */
    private static function isInSelectionBeingPaid(User $user): bool
    {
        return $user->userable_type === Face::class
            && MissionPaymentCandidature::query()
                ->where('face_id', $user->userable_id)
                ->where('escrow_status', EscrowStatus::Pending->value)
                ->whereHas('missionPayment', fn ($q) => $q
                    ->where('status', MissionPaymentStatus::Pending->value)
                    ->where('created_at', '>', now()->subHours(OpenPaymentCheck::BLOCKING_HOURS)))
                ->exists();
    }

    /**
     * Producer whose UGC commission was paid and not refunded yet, on a mission or
     * booking that is not terminal: a later expiry / refund would credit the
     * anonymized wallet. Une place prestation retenue ou confirmée (#335) compte aussi, même mission
     * clôturée : la Face doit encore venir, comme sur un booking accepté.
     */
    private static function hasPaidUgcCommissionInFlight(User $user): bool
    {
        if ($user->userable_type !== Producer::class || $user->userable_id === null) {
            return false;
        }

        $missionInFlight = Mission::query()
            ->where('producer_id', $user->userable_id)
            ->whereNotNull('commission_paid_at')
            ->whereNull('commission_refunded_at')
            ->whereNotIn('status', [MissionStatus::Closed->value, MissionStatus::Completed->value])
            ->exists();

        if ($missionInFlight) {
            return true;
        }

        $prestationPlaceInFlight = Candidature::query()
            ->whereIn('status', [CandidatureStatus::Accepted->value, CandidatureStatus::Confirmed->value])
            ->whereIn('mission_id', Mission::query()->where('producer_id', $user->userable_id)->offersPrestation()->select('id'))
            ->exists();

        if ($prestationPlaceInFlight) {
            return true;
        }

        return Booking::query()
            ->where('producer_id', $user->id)
            ->whereNotNull('commission_paid_at')
            ->whereNull('commission_refunded_at')
            ->whereNotIn('status', [
                BookingStatus::Completed->value,
                BookingStatus::Refused->value,
                BookingStatus::Expired->value,
                BookingStatus::CancelledByFace->value,
                BookingStatus::CancelledByProducer->value,
                BookingStatus::NoShow->value,
            ])
            ->exists();
    }
}
