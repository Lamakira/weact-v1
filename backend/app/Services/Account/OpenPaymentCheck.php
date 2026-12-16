<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Enums\BookingStatus;
use App\Enums\EscrowStatus;
use App\Enums\FaceSubscriptionStatus;
use App\Enums\FinancialEventType;
use App\Enums\MissionPaymentStatus;
use App\Enums\MissionStatus;
use App\Models\Booking;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\MissionPayment;
use App\Models\MissionPaymentCandidature;
use App\Models\Producer;
use App\Models\User;
use App\Services\FedapayService;
use App\Services\MissionPaymentService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Un compte ne se supprime pas pendant qu'un paiement FedaPay peut encore aboutir : l'argent
 * arriverait sur un compte que plus personne ne lit. Un paiement abandonné ne bloque que
 * BLOCKING_HOURS : FedaPay peut laisser une transaction ouverte sans fin.
 *
 * Complète AccountDeletionGuard, qui lit seulement la base. Appelle FedaPay : jamais dans une
 * transaction de base de données.
 */
final class OpenPaymentCheck
{
    public const BLOCKING_HOURS = 24;

    public function __construct(private readonly FedapayService $fedapay) {}

    /** Phrase à montrer si un paiement empêche la suppression, null sinon. */
    public function blocker(User $user): ?string
    {
        foreach ($this->openTransactions($user) as $transactionId => $openedAt) {
            $blocker = $this->blockerFor((int) $transactionId, $openedAt);

            if ($blocker !== null) {
                return $blocker;
            }
        }

        return null;
    }

    private function blockerFor(int $transactionId, ?CarbonInterface $openedAt): ?string
    {
        try {
            $transaction = $this->fedapay->retrieveTransaction($transactionId);
        } catch (\Throwable $e) {
            Log::warning('Suppression de compte : paiement FedaPay impossible à vérifier, refus par prudence', [
                'transaction_id' => $transactionId,
                'error' => $e->getMessage(),
            ]);

            // La ligne est écrite après l'ouverture du paiement : ancienne, le paiement l'est aussi.
            if (! $this->isRecent($openedAt)) {
                return null;
            }

            return "Impossible de vérifier un paiement en cours auprès de FedaPay\u{00A0}: réessayez dans quelques minutes.";
        }

        $status = (string) $transaction->status;

        if (in_array($status, FedapayService::TERMINAL_FAILED_STATUSES, true)) {
            return null;
        }

        if (in_array($status, ['approved', 'transferred'], true)) {
            return "Un paiement vient d'être reçu et n'est pas encore enregistré\u{00A0}: réessayez dans quelques minutes. Si ce message reste, contactez le support.";
        }

        if (isset($transaction->created_at)) {
            $openedAt = Carbon::parse((string) $transaction->created_at);
        }

        return $this->isRecent($openedAt)
            ? "Un paiement est ouvert et concerne ce compte\u{00A0}: attendez qu'il aboutisse, ou réessayez dans 24 heures."
            : null;
    }

    private function isRecent(?CarbonInterface $openedAt): bool
    {
        return $openedAt === null || $openedAt->gt(now()->subHours(self::BLOCKING_HOURS));
    }

    /**
     * Transactions dont l'issue n'est pas connue ici. Les bookings acceptés, et les
     * sélections de moins de 24 h, sont déjà retenus par AccountDeletionGuard.
     *
     * @return Collection<array-key, CarbonInterface|null> id de transaction => dernière écriture de la ligne
     */
    private function openTransactions(User $user): Collection
    {
        $places = MissionPaymentCandidature::query()
            ->whereNull('mission_payment_id')
            ->where('escrow_status', EscrowStatus::Pending->value)
            ->whereNotNull('fedapay_transaction_id');

        $selections = MissionPayment::query()
            ->where('status', MissionPaymentStatus::Pending->value)
            ->whereNotNull('fedapay_transaction_id');

        $ugcBookings = Booking::query()
            ->where('status', BookingStatus::Pending->value)
            ->whereNull('commission_paid_at')
            ->whereNotNull('fedapay_transaction_id');

        if ($user->userable_type === Face::class) {
            return $ugcBookings->where('face_id', $user->id)->pluck('updated_at', 'fedapay_transaction_id')
                ->union($places->where('face_id', $user->userable_id)->pluck('updated_at', 'fedapay_transaction_id'))
                ->union($selections
                    ->whereHas('entries', fn ($q) => $q->where('face_id', $user->userable_id))
                    ->pluck('created_at', 'fedapay_transaction_id'))
                ->union($this->openSubscriptionPayments((int) $user->userable_id));
        }

        if ($user->userable_type !== Producer::class) {
            return new Collection;
        }

        // Fermé pendant que le paiement était ouvert : une approbation tardive est due au Producteur.
        $closedBookings = Booking::query()
            ->where('producer_id', $user->id)
            ->whereIn('status', [
                BookingStatus::Expired->value,
                BookingStatus::Refused->value,
                BookingStatus::CancelledByFace->value,
                BookingStatus::CancelledByProducer->value,
            ])
            ->whereNull('commission_paid_at')
            ->whereNotNull('fedapay_transaction_id')
            ->where('updated_at', '>=', now()->subHours(self::BLOCKING_HOURS))
            ->whereNotIn('id', FinancialEvent::query()
                ->select('booking_id')
                ->whereNotNull('booking_id')
                ->where('type', FinancialEventType::PaymentConfirmed->value));

        // Sélection ou place annulée pendant que son paiement était ouvert, et pas encore dénouée.
        $detached = FinancialEvent::query()
            ->where('type', FinancialEventType::PaymentDetached->value)
            ->where('metadata->producer_id', $user->userable_id)
            ->where('created_at', '>=', now()->subHours(self::BLOCKING_HOURS))
            ->pluck('created_at', 'fedapay_ref')
            ->reject(fn (mixed $at, int|string $transactionId): bool => FinancialEvent::existsForKey(MissionPaymentService::detachedCreditKey((string) $transactionId)));

        return $ugcBookings->where('producer_id', $user->id)->pluck('updated_at', 'fedapay_transaction_id')
            ->union($closedBookings->pluck('updated_at', 'fedapay_transaction_id'))
            ->union($detached)
            ->union($selections->where('producer_id', $user->userable_id)->pluck('created_at', 'fedapay_transaction_id'))
            ->union($places
                ->whereHas('candidature.mission', fn ($q) => $q->where('producer_id', $user->userable_id))
                ->pluck('updated_at', 'fedapay_transaction_id'))
            ->union(Mission::query()
                ->where('producer_id', $user->userable_id)
                ->where('status', MissionStatus::PendingPayment->value)
                ->whereNull('commission_paid_at')
                ->whereNotNull('fedapay_transaction_id')
                ->pluck('updated_at', 'fedapay_transaction_id'));
    }

    /** @return Collection<array-key, CarbonInterface|null> */
    private function openSubscriptionPayments(int $faceId): Collection
    {
        // Annulé par la Face elle-même il y a peu : son paiement peut encore aboutir.
        $cancelled = FaceSubscription::query()
            ->where('face_id', $faceId)
            ->where('status', FaceSubscriptionStatus::Failed->value)
            ->where('metadata->cancellation_source', 'user_self_cancel')
            ->whereNull('metadata->late_approved_after_local_failure_at')
            ->whereNotNull('provider_reference')
            ->where('updated_at', '>=', now()->subHours(self::BLOCKING_HOURS))
            ->pluck('updated_at', 'provider_reference');

        return FaceSubscription::query()
            ->where('face_id', $faceId)
            ->where('status', FaceSubscriptionStatus::PendingPayment->value)
            ->whereNotNull('provider_reference')
            ->pluck('updated_at', 'provider_reference')
            ->union($cancelled);
    }
}
