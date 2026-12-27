<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Micro-tunnel UGC post-expédition, porté par Shipment.tunnel_status (D2/AR2).
 * L'amont (paiement, acceptation) se lit sur BookingStatus/CandidatureStatus.
 * Écriture par story : Shipped = 3.1 ; Received = 3.3 ; UnboxingInReview = 4.1 ;
 * AvisPending / AvisInReview / Completed = 4.3 (validation Producteur Unboxing →
 * chrono Avis → clôture, + branche reject/retouche) ; Overdue / Suspended
 * réservés au moteur de deadlines (4.5/5.1) ; ClosedByDispute = état FINAL posé par
 * la décision de l'admin sur un litige UGC (plus aucune action, échéance ni rappel).
 * AwaitingVisit = premier état d'une prestation, posé à l'acceptation d'un booking (#319) ou à la
 * confirmation d'une place de mission (#335), sans aucune donnée d'expédition : ni retard, ni rappel,
 * ni suspension tant que la Face n'est pas passée.
 * JAMAIS dans une Rule::in sur input
 * client (pas de values(), délibéré) ; pas de match exhaustif hors label()
 * (toujours un default).
 */
enum UgcTunnelStatus: string
{
    case AwaitingVisit = 'awaiting_visit';
    case Shipped = 'shipped';
    case Received = 'received';
    case UnboxingInReview = 'unboxing_in_review';
    case AvisPending = 'avis_pending';
    case AvisInReview = 'avis_in_review';
    case Completed = 'completed';
    case Overdue = 'overdue';
    case Suspended = 'suspended';
    case ClosedByDispute = 'closed_by_dispute';

    public function label(): string
    {
        return match ($this) {
            self::AwaitingVisit => 'En attente de passage',
            self::Shipped => 'Produit expédié',
            self::Received => 'Produit reçu',
            self::UnboxingInReview => 'Unboxing en validation',
            self::AvisPending => 'Avis attendu',
            self::AvisInReview => 'Avis en validation',
            self::Completed => 'Terminé',
            self::Overdue => 'Délai dépassé',
            self::Suspended => 'Suspendu',
            self::ClosedByDispute => 'Clos par litige',
        };
    }

    /** Libellé selon la nature du deal : une prestation (#320) a un passage, pas un produit reçu. */
    public function labelFor(bool $prestation): string
    {
        if (! $prestation) {
            return $this->label();
        }

        return match ($this) {
            self::Received => 'Passage confirmé',
            self::UnboxingInReview => 'Vidéo sur place en validation',
            default => $this->label(),
        };
    }
}
