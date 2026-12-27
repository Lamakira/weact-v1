<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Ce que le Producteur offre en échange de la vidéo d'un booking ou d'une mission UGC (#319, #332) : un
 * produit expédié, ou une prestation sur place ou à domicile. Tout ce qui existait avant est un produit.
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
