<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Type d'un litige UGC. Le type dit aussi qui l'ouvre : ne jamais le déduire de
 * `opened_by_user_id`, vidé si le compte disparaît.
 */
enum UgcDisputeType: string
{
    case ReceptionContested = 'reception_contested';
    case ProductNotReceived = 'product_not_received';
    case ProductDamaged = 'product_damaged';
    /** Prestation, booking (#321) ou place de mission (#340) : le Producteur dit que la Face n'est pas venue. */
    case FalseVisitConfirmation = 'false_visit_confirmation';
    /** Prestation, booking (#321) ou place de mission (#340) : la Face n'a pas pu recevoir la prestation. */
    case PrestationNotProvided = 'prestation_not_provided';

    public function label(): string
    {
        return match ($this) {
            self::ReceptionContested => 'Réception contestée',
            self::ProductNotReceived => 'Produit non reçu',
            self::ProductDamaged => 'Produit abîmé ou différent',
            self::FalseVisitConfirmation => 'Fausse confirmation de passage',
            self::PrestationNotProvided => 'Prestation non assurée',
        };
    }

    /** Litige d'une prestation : ses motifs dépendent du lieu, sur place ou à domicile. */
    public function isAboutPrestation(): bool
    {
        return match ($this) {
            self::FalseVisitConfirmation, self::PrestationNotProvided => true,
            self::ReceptionContested, self::ProductNotReceived, self::ProductDamaged => false,
        };
    }

    /**
     * @return 'producer'|'face'
     */
    public function openedBy(): string
    {
        return match ($this) {
            self::ReceptionContested, self::FalseVisitConfirmation => 'producer',
            self::ProductNotReceived, self::ProductDamaged, self::PrestationNotProvided => 'face',
        };
    }

    /**
     * Le choix qui clôt le deal donne raison à la Face : la faute vient du Producteur, WeAct garde sa
     * commission (même sur un booking produit seul) et le booking passe « annulé par le Producteur ».
     * Faux pour la réception contestée et la fausse confirmation de passage, closes quand le Producteur
     * a raison.
     */
    public function closesInFavorOfFace(): bool
    {
        return match ($this) {
            self::ReceptionContested, self::FalseVisitConfirmation => false,
            self::ProductNotReceived, self::ProductDamaged, self::PrestationNotProvided => true,
        };
    }

    /**
     * Son auteur peut-il le retirer ? Oui pour une contestation, un produit abîmé et les litiges de
     * prestation (#321). Un « produit non reçu » n'a pas de retrait manuel : la Face confirme la réception.
     */
    public function canBeWithdrawnByItsAuthor(): bool
    {
        return match ($this) {
            self::ReceptionContested, self::ProductDamaged, self::FalseVisitConfirmation, self::PrestationNotProvided => true,
            self::ProductNotReceived => false,
        };
    }

    /**
     * Les délais de la Face s'arrêtent tant que ce litige est ouvert. Seul le produit abîmé le fait :
     * les autres, prestation comprise (#321), ne bloquent rien (ADR 0002).
     */
    public function pausesDeadlines(): bool
    {
        return $this === self::ProductDamaged;
    }
}
