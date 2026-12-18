<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\UgcDisputeType;

/**
 * Livrables d'un deal dont les délais sont arrêtés par un signalement « produit abîmé » (#314) :
 * aucune décision du Producteur avant celle de l'administrateur. Même phrase pour le refus du
 * serveur (UgcDeliverableValidationController) et pour l'explication de l'inbox de validation.
 */
final class UgcDamagePauseBlock
{
    public const MESSAGE = "Un signalement est en cours\u{00A0}: la décision sur cette vidéo attend celle de l'administrateur.";

    /**
     * @return array{reason: string, title: string, message: string}
     */
    public static function block(): array
    {
        return [
            'reason' => UgcDisputeType::ProductDamaged->value,
            'title' => 'Décision en attente du litige',
            'message' => self::MESSAGE,
        ];
    }
}
