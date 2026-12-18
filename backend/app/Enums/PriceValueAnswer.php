<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Réponse de la Face à « La valeur annoncée correspond-elle ? », à la confirmation de réception
 * d'un produit ou de passage d'une prestation (#317). Seul « Non » crée un signalement de fiabilité.
 * Jamais montrée au Producteur.
 */
enum PriceValueAnswer: string
{
    case Yes = 'yes';
    case No = 'no';
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::Yes => 'Oui',
            self::No => 'Non',
            self::Unknown => 'Je ne sais pas',
        };
    }
}
