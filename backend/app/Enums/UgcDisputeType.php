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

    public function label(): string
    {
        return match ($this) {
            self::ReceptionContested => 'Réception contestée',
            self::ProductNotReceived => 'Produit non reçu',
        };
    }

    /**
     * @return 'producer'|'face'
     */
    public function openedBy(): string
    {
        return match ($this) {
            self::ReceptionContested => 'producer',
            self::ProductNotReceived => 'face',
        };
    }
}
