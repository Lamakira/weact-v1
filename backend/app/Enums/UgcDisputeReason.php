<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Motif d'un litige, visible de l'autre partie, contrairement au message : celui du Producteur
 * qui conteste une réception, ou celui de la Face qui signale un produit abîmé ou différent. Un
 * produit non reçu n'a pas de motif. `forType()` dit quels motifs vont avec quel litige.
 */
enum UgcDisputeReason: string
{
    case PhotosDoNotShowProduct = 'photos_do_not_show_product';
    case DifferentProduct = 'different_product';
    case Other = 'other';
    case DamagedProduct = 'damaged_product';
    case NotTheAnnouncedProduct = 'not_the_announced_product';
    case MissingPart = 'missing_part';

    public function label(): string
    {
        return match ($this) {
            self::PhotosDoNotShowProduct => 'Les photos ne montrent pas mon produit',
            self::DifferentProduct => 'Le produit est différent de celui envoyé',
            self::Other => 'Autre',
            self::DamagedProduct => 'Le produit est abîmé',
            self::NotTheAnnouncedProduct => 'Ce n’est pas le produit annoncé',
            self::MissingPart => 'Il manque une partie du produit',
        };
    }

    /**
     * Motifs offerts pour un type de litige, dans l'ordre du formulaire. Vide : pas de motif.
     *
     * @return list<self>
     */
    public static function forType(UgcDisputeType $type): array
    {
        return match ($type) {
            UgcDisputeType::ReceptionContested => [self::PhotosDoNotShowProduct, self::DifferentProduct, self::Other],
            UgcDisputeType::ProductDamaged => [self::DamagedProduct, self::NotTheAnnouncedProduct, self::MissingPart],
            UgcDisputeType::ProductNotReceived => [],
        };
    }
}
