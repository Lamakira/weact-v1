<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Motif choisi par le Producteur qui conteste une réception. Visible de la Face,
 * contrairement au message. Un produit non reçu n'a pas de motif.
 */
enum UgcDisputeReason: string
{
    case PhotosDoNotShowProduct = 'photos_do_not_show_product';
    case DifferentProduct = 'different_product';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::PhotosDoNotShowProduct => 'Les photos ne montrent pas mon produit',
            self::DifferentProduct => 'Le produit est différent de celui envoyé',
            self::Other => 'Autre',
        };
    }
}
