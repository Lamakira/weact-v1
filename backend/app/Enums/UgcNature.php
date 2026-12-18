<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Ce que le Producteur offre en échange de la vidéo d'un booking UGC (#319) : un produit expédié,
 * ou une prestation sur place ou à domicile. Les bookings créés avant la prestation sont des produits.
 */
enum UgcNature: string
{
    case Product = 'product';
    case Prestation = 'prestation';

    public function label(): string
    {
        return match ($this) {
            self::Product => 'Produit',
            self::Prestation => 'Prestation',
        };
    }
}
