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

    public function label(): string
    {
        return match ($this) {
            self::ReceptionContested => 'Réception contestée',
            self::ProductNotReceived => 'Produit non reçu',
            self::ProductDamaged => 'Produit abîmé ou différent',
        };
    }

    /**
     * @return 'producer'|'face'
     */
    public function openedBy(): string
    {
        return match ($this) {
            self::ReceptionContested => 'producer',
            self::ProductNotReceived, self::ProductDamaged => 'face',
        };
    }

    /**
     * Le choix qui clôt le deal donne raison à la Face : la faute vient du Producteur, WeAct garde sa
     * commission (même sur un booking produit seul) et le booking passe « annulé par le Producteur ».
     * Faux pour la réception contestée, close quand le Producteur a raison.
     */
    public function closesInFavorOfFace(): bool
    {
        return match ($this) {
            self::ReceptionContested => false,
            self::ProductNotReceived, self::ProductDamaged => true,
        };
    }

    /**
     * Les délais de la Face s'arrêtent tant que ce litige est ouvert. Seul le produit abîmé le fait :
     * les autres ne bloquent rien (ADR 0002).
     */
    public function pausesDeadlines(): bool
    {
        return $this === self::ProductDamaged;
    }
}
