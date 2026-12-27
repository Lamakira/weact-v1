<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\EscrowStatus;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;

/**
 * Part d'argent de la Face sur un deal UGC expédié : dit aux écrans qu'elle a été rendue au
 * Producteur, donc que finir les vidéos ne paie plus rien. Ne dit jamais pourquoi (suspension) :
 * l'information est aussi lue par le Producteur. Un deal clos par litige a ses propres textes.
 */
final class UgcFacePay
{
    public static function wasReturned(Booking|Candidature $owner): bool
    {
        $shipment = $owner->shipment;
        // Prestation en attente de passage : aucune vidéo n'est attendue, il n'y a rien à dire de sa paie.
        if ($shipment === null || $shipment->isClosedByDispute() || $shipment->tunnel_status === UgcTunnelStatus::AwaitingVisit) {
            return false;
        }

        return $owner instanceof Booking
            ? $owner->escrowTransaction?->status === EscrowStatus::Refunded->value
            : $owner->paymentEntry?->escrow_status === EscrowStatus::Refunded;
    }

    /** Relations déjà chargées : pas de requête par ligne dans une liste. */
    public static function isLoaded(Booking|Candidature $owner): bool
    {
        return $owner->relationLoaded('shipment')
            && $owner->relationLoaded($owner instanceof Booking ? 'escrowTransaction' : 'paymentEntry');
    }
}
