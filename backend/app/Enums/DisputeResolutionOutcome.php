<?php

declare(strict_types=1);

namespace App\Enums;

enum DisputeResolutionOutcome: string
{
    case FavorFace = 'favor_face';
    case FavorProducer = 'favor_producer';

    /** Décision telle que l'admin la lit : choix possible, puis litige tranché. */
    public function label(): string
    {
        return match ($this) {
            self::FavorFace => 'La Face a raison',
            self::FavorProducer => 'Le Producteur a raison',
        };
    }

    /** Version courte, pour la colonne « Décision » de l'historique. */
    public function shortLabel(): string
    {
        return match ($this) {
            self::FavorFace => 'Raison à la Face',
            self::FavorProducer => 'Raison au Producteur',
        };
    }

    /** Bouton qui prend cette décision. */
    public function actionLabel(): string
    {
        return match ($this) {
            self::FavorFace => 'Donner raison à la Face',
            self::FavorProducer => 'Donner raison au Producteur',
        };
    }
}
