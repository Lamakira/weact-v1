<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\BookingStatus;
use App\Enums\EscrowStatus;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\ImageContract;
use App\Models\UgcDispute;
use App\Services\EscrowService;
use App\Services\WalletService;

/**
 * Clôture d'un booking par un litige tranché en faveur du Producteur : ce qui lui revient
 * (`plan`), puis le mouvement lui-même (`closeForProducer`). L'écran de l'admin lit `plan`, la
 * décision aussi : le montant annoncé et le montant crédité ont une seule source.
 *
 * @phpstan-type Plan array{case: self::*, refund: int}
 */
class UgcDisputeSettlement
{
    /** Le deal est déjà terminé : la décision s'enregistre, rien d'autre ne change. */
    public const DEAL_ENDED = 'deal_ended';

    /** L'argent dû est là : il est rendu par la décision. */
    public const DUE = 'due';

    /** L'argent dû a déjà été rendu (Face suspendue entre-temps) : 0 F, le deal est clos. */
    public const ALREADY_RETURNED = 'already_returned';

    /** Ni bloqué, ni déjà rendu : anomalie, la décision est refusée plutôt que close à 0 F. */
    public const MONEY_MISSING = 'money_missing';

    public function __construct(
        private readonly UgcDisputeAmounts $amounts,
        private readonly UgcDisputeEligibility $eligibility,
        private readonly EscrowService $escrow,
        private readonly UgcRefundService $refunds,
        private readonly WalletService $wallet,
    ) {}

    /**
     * Lit `shipment` et `escrowTransaction` du booking (fraîches et sous verrou pour décider).
     *
     * @return Plan
     */
    public function plan(Booking $deal): array
    {
        return match (true) {
            $this->eligibility->dealEnded($deal) => ['case' => self::DEAL_ENDED, 'refund' => 0],
            $this->amounts->returned($deal) > 0 => ['case' => self::ALREADY_RETURNED, 'refund' => 0],
            $this->holdsTheMoney($deal) => [
                'case' => self::DUE,
                'refund' => (int) ($this->amounts->isPaidFormula($deal) ? $deal->montant_face_recoit : $deal->montant_total_producteur),
            ],
            default => ['case' => self::MONEY_MISSING, 'refund' => 0],
        };
    }

    /**
     * Rend l'argent dû et clôt le deal. Sous les verrous Shipment, UgcDispute, Booking et
     * séquestre de l'appelant, dans sa transaction : toute exception annule l'ensemble.
     *
     * Statut posé directement, sans l'annulation par la Face (90 %, malus) ni ses événements.
     * `cancellation_reason` et `settlement_due_at` restent null : personne n'a annulé.
     *
     * @return int Montant réellement crédité par cette décision.
     */
    public function closeForProducer(Booking $deal, UgcDispute $dispute): int
    {
        $plan = $this->plan($deal);
        if (! in_array($plan['case'], [self::DUE, self::ALREADY_RETURNED], true)) {
            throw new \LogicException("Clôture par litige impossible (booking {$deal->id}, {$plan['case']}).");
        }

        $credited = $plan['case'] === self::DUE ? $this->refund($deal, $dispute) : 0;
        if ($credited !== $plan['refund']) {
            throw new \RuntimeException("Litige UGC {$dispute->id} : {$plan['refund']} F annoncés, {$credited} F crédités.");
        }

        $deal->update(['status' => BookingStatus::CancelledByFace]);
        $deal->shipment?->update(['tunnel_status' => UgcTunnelStatus::ClosedByDispute]);
        // Le service d'argent écrit sur sa propre instance : ne pas laisser l'ancienne aux listeners.
        $deal->unsetRelation('escrowTransaction');
        ImageContract::voidForBooking($deal->id);

        return $credited;
    }

    private function refund(Booking $deal, UgcDispute $dispute): int
    {
        if (! $this->amounts->isPaidFormula($deal)) {
            return $this->refunds->settleDisputeOnProductOnlyBooking($deal, $dispute->id);
        }

        return $this->escrow->refundUgcDisputeToProducer($deal, $this->wallet, $dispute->id)
            ? (int) $deal->montant_face_recoit
            : 0;
    }

    /** Payant : part de la Face bloquée, au montant du booking. Produit seul : commission encaissée. */
    private function holdsTheMoney(Booking $deal): bool
    {
        if (! $this->amounts->isPaidFormula($deal)) {
            return $deal->commission_paid_at !== null
                && (int) $deal->commission_ugc > 0
                && (int) $deal->montant_face_recoit === 0;
        }

        $escrow = $this->amounts->escrow($deal);

        return $escrow !== null
            && $escrow['status'] === EscrowStatus::Locked
            && $escrow['amount'] > 0
            && $escrow['amount'] === (int) $deal->montant_face_recoit;
    }
}
