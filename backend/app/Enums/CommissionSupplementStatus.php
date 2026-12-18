<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Complément de commission dû après une sous-déclaration prouvée (#318) : à payer, puis payé par
 * FedaPay. Impayé, il bloque la création de tout nouvel UGC.
 */
enum CommissionSupplementStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
}
