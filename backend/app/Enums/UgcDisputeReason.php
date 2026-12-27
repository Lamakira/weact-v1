<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Motif d'un litige, visible de l'autre partie, contrairement au message : celui du Producteur
 * qui conteste une réception ou un passage, ou celui de la Face qui signale un produit abîmé ou
 * différent ou une prestation non assurée. Un produit non reçu n'a pas de motif. `forType()` dit
 * quels motifs vont avec quel litige.
 */
enum UgcDisputeReason: string
{
    case PhotosDoNotShowProduct = 'photos_do_not_show_product';
    case DifferentProduct = 'different_product';
    case Other = 'other';
    case DamagedProduct = 'damaged_product';
    case NotTheAnnouncedProduct = 'not_the_announced_product';
    case MissingPart = 'missing_part';
    case FaceDidNotCome = 'face_did_not_come';
    case PhotosNotFromUs = 'photos_not_from_us';
    case ProducerCouldNotReceive = 'producer_could_not_receive';
    case ProducerUnreachable = 'producer_unreachable';
    case PlaceClosed = 'place_closed';

    /** @param  bool  $atFaceHome  prestation à domicile : le Producteur se déplace, pas la Face */
    public function label(bool $atFaceHome = false): string
    {
        $atHome = $atFaceHome ? match ($this) {
            self::FaceDidNotCome => 'Le passage n’a pas eu lieu',
            self::PhotosNotFromUs => 'Ces photos ne viennent pas de notre prestation',
            self::ProducerCouldNotReceive => 'Le Producteur n’est pas venu',
            default => null,
        } : null;

        return $atHome ?? match ($this) {
            self::PhotosDoNotShowProduct => 'Les photos ne montrent pas mon produit',
            self::DifferentProduct => 'Le produit est différent de celui envoyé',
            self::Other => 'Autre',
            self::DamagedProduct => 'Le produit est abîmé',
            self::NotTheAnnouncedProduct => 'Ce n’est pas le produit annoncé',
            self::MissingPart => 'Il manque une partie du produit',
            // Sans prénom : la Face et l'admin lisent aussi ce motif (le formulaire du Producteur le nomme).
            self::FaceDidNotCome => 'La Face n’est pas venue',
            self::PhotosNotFromUs => 'Ces photos ne viennent pas de chez nous',
            self::ProducerCouldNotReceive => 'Le Producteur n’a pas pu me recevoir',
            self::ProducerUnreachable => 'Le Producteur ne répond plus pour fixer un créneau',
            self::PlaceClosed => 'L’établissement était fermé',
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
            UgcDisputeType::FalseVisitConfirmation => [self::FaceDidNotCome, self::PhotosNotFromUs, self::Other],
            UgcDisputeType::PrestationNotProvided => [self::ProducerCouldNotReceive, self::ProducerUnreachable, self::PlaceClosed, self::Other],
            UgcDisputeType::ProductNotReceived => [],
        };
    }
}
