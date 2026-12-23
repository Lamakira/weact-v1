<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\EscrowStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\UgcDispute;
use App\ValueObjects\BookingPricing;
use Carbon\CarbonInterface;

/**
 * Montants d'un deal UGC en litige. Lit les relations `escrowTransaction` (booking),
 * `mission` et `paymentEntry` (candidature).
 */
class UgcDisputeAmounts
{
    /** UGC payant (la Face touche une rémunération), par opposition au produit seul. */
    public function isPaidFormula(Booking|Candidature $deal): bool
    {
        return $this->remuneration($deal) !== null;
    }

    /**
     * Total payé par le Producteur pour ce deal. Null pour une mission produit seul : la
     * commission y est payée une fois pour toutes les places, aucune part ne revient au deal.
     */
    public function paid(Booking|Candidature $deal): ?int
    {
        if ($deal instanceof Booking) {
            return (int) $deal->montant_total_producteur;
        }

        $remuneration = $this->remuneration($deal);

        // Le taux Face n'entre pas dans le total payé par le Producteur.
        return $remuneration === null ? null : (new BookingPricing($remuneration, 0.0))->totalProducerPays;
    }

    /**
     * Total déjà revenu au Producteur pour ce deal, quelle qu'en soit la cause (suspension,
     * litige) : tout ce qu'il a payé si le règlement a été remboursé, le total noté sur une place de
     * mission rendue en entier (#330), sinon le séquestre rendu.
     */
    public function returned(Booking|Candidature $deal): int
    {
        if ($deal instanceof Booking && $deal->commission_refunded_at !== null) {
            return (int) $deal->montant_total_producteur;
        }

        $escrow = $this->escrow($deal);
        if ($escrow === null || $escrow['status'] !== EscrowStatus::Refunded) {
            return 0;
        }

        return ($deal instanceof Candidature ? $deal->paymentEntry?->refunded_total : null) ?? $escrow['amount'];
    }

    /**
     * Ce que WeAct garde une fois `$refund` rendu en plus : payé moins tout ce qui est revenu au
     * Producteur. Null s'il n'y a rien à en dire : mission produit seul (la commission couvre toute
     * la mission), ou booking produit seul dont la commission est rendue.
     */
    public function kept(Booking|Candidature $deal, int $refund = 0): ?int
    {
        $paid = $this->paid($deal);
        if ($paid === null) {
            return null;
        }

        $kept = $paid - $this->returned($deal) - $refund;

        return $kept > 0 || $this->isPaidFormula($deal) ? $kept : null;
    }

    /**
     * Les deux parts de ce que WeAct garde sur un deal payant, lues sur les montants du deal :
     * frais du Producteur et part de palier de la Face.
     *
     * @return array{fees: int, tier: int}
     */
    public function keptParts(Booking|Candidature $deal): array
    {
        $remuneration = (int) $this->remuneration($deal);

        return [
            'fees' => (int) $this->paid($deal) - $remuneration,
            'tier' => $remuneration - ($this->escrow($deal)['amount'] ?? 0),
        ];
    }

    /**
     * Bilan d'un deal clos par ce litige, pour le Producteur : rendu par la décision, rendu
     * avant elle, gardé par WeAct, payé. Null tant que le deal n'est pas clos par litige.
     *
     * @return array{refunded: int, already_refunded: int, kept: int|null, paid: int|null}|null
     */
    public function closingBalance(Booking|Candidature $deal, UgcDispute $dispute): ?array
    {
        if (! $dispute->hasClosed($deal)) {
            return null;
        }

        $refunded = (int) $dispute->refunded_amount;

        return [
            'refunded' => $refunded,
            // Le séquestre rendu par la décision compte déjà dans `returned`.
            'already_refunded' => $this->returned($deal) - $refunded,
            'kept' => $this->kept($deal),
            'paid' => $this->paid($deal),
        ];
    }

    /**
     * Part de la Face, et ce qu'elle est devenue. Null si le deal n'a pas de séquestre
     * (produit seul).
     *
     * @return array{amount: int, status: EscrowStatus, settled_at: CarbonInterface|null}|null
     */
    public function escrow(Booking|Candidature $deal): ?array
    {
        $entry = $deal instanceof Booking ? $deal->escrowTransaction : $deal->paymentEntry;
        if ($entry === null) {
            return null;
        }

        $status = $deal instanceof Booking ? EscrowStatus::from($entry->status) : $entry->escrow_status;

        return [
            'amount' => (int) ($deal instanceof Booking ? $entry->amount : $entry->montant_face_recoit),
            'status' => $status,
            'settled_at' => match ($status) {
                EscrowStatus::Refunded => $entry->refunded_at,
                EscrowStatus::Released => $entry->released_at,
                default => null,
            },
        ];
    }

    private function remuneration(Booking|Candidature $deal): ?int
    {
        $amount = $deal instanceof Booking ? $deal->montant_remuneration : $deal->mission?->montant_remuneration;

        return $amount === null ? null : (int) $amount;
    }
}
