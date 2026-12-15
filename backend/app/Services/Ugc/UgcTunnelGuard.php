<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\CompensationType;
use App\Enums\EscrowStatus;
use App\Enums\MissionType;
use App\Models\Booking;
use App\Models\Candidature;

/**
 * Le deal peut-il encore avancer dans son tunnel (expédier, recevoir) ? Lue par la confirmation
 * d'expédition, par celle de la réception et par la réception enregistrée sur décision de l'admin :
 * là où la Face ne pourrait pas confirmer, l'admin n'enregistre pas à sa place.
 */
class UgcTunnelGuard
{
    /**
     * @return 'invalid_status'|'refund_in_progress'|null Null si rien ne s'y oppose.
     */
    public function blocker(Booking|Candidature $deal): ?string
    {
        return $deal instanceof Booking ? $this->guardBooking($deal) : $this->guardCandidature($deal);
    }

    /**
     * @return 'invalid_status'|'refund_in_progress'|null
     */
    private function guardBooking(Booking $booking): ?string
    {
        if ($booking->type_contenu !== 'UGC' || $booking->status !== BookingStatus::Accepted) {
            return 'invalid_status';
        }

        // Propagation D-2.5.h (action #5 rétro) : refund demandé OU réglé
        // hors-procédure → on n'expédie pas un deal en cours de remboursement.
        if ($booking->commission_refund_requested_at !== null || $booking->commission_refunded_at !== null) {
            return 'refund_in_progress';
        }

        return null;
    }

    /**
     * @return 'invalid_status'|'refund_in_progress'|null
     */
    private function guardCandidature(Candidature $candidature): ?string
    {
        $mission = $candidature->mission;

        // Gate paiement type-aware (ugc-8-4, D-8.4.d) : hybride = escrow Locked par-Face
        // (la mission hybride est publiée sans paiement → commission_paid_at null pour
        // toujours) ; produit-seul = commission_paid_at (gate publication inchangé).
        $paymentSettled = $mission?->type_compensation === CompensationType::Hybrid
            ? ($candidature->paymentEntry?->escrow_status === EscrowStatus::Locked)
            : ($mission?->commission_paid_at !== null);

        // PAS de garde Published : une mission auto-close à capacité (2.4)
        // porte des engagements actifs expédiables (piège n°1).
        if ($candidature->status !== CandidatureStatus::Confirmed
            || $mission === null
            || $mission->type_mission !== MissionType::Ugc
            || ! $paymentSettled) {
            return 'invalid_status';
        }

        if ($mission->commission_refund_requested_at !== null || $mission->commission_refunded_at !== null) {
            return 'refund_in_progress';
        }

        return null;
    }
}
