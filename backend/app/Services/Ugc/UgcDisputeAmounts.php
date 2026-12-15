<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\EscrowStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\ValueObjects\BookingPricing;
use Carbon\CarbonInterface;

/**
 * Montants d'un deal UGC en litige. Lit les relations `escrowTransaction` (booking),
 * `mission` et `paymentEntry` (candidature).
 */
class UgcDisputeAmounts
{
    /**
     * Total payé par le Producteur pour ce deal. Null pour une mission produit seul : la
     * commission y est payée une fois pour toutes les places, aucune part ne revient au deal.
     */
    public function paid(Booking|Candidature $deal): ?int
    {
        if ($deal instanceof Booking) {
            return (int) $deal->montant_total_producteur;
        }

        $remuneration = $deal->mission?->montant_remuneration;

        // Le taux Face n'entre pas dans le total payé par le Producteur.
        return $remuneration === null ? null : (new BookingPricing((int) $remuneration, 0.0))->totalProducerPays;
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
}
