<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Vérification par l'admin d'une demande UGC envoyée sans preuve de prix (#316, contrat C9).
 * Colonne `price_review_status` de `bookings` et `missions` ; null = pas de vérification.
 */
enum PriceReviewStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Refused = 'refused';

    /** Tant que la demande attend l'admin ou a été refusée : ni paiement, ni Face, ni publication. */
    public function holdsRequest(): bool
    {
        return $this !== self::Approved;
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'À vérifier par l\'admin',
            self::Approved => 'Validée',
            self::Refused => 'Refusée',
        };
    }
}
