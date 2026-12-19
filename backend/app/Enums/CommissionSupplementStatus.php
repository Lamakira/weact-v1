<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Complément de commission dû après une sous-déclaration prouvée (#318) : à payer, puis payé par
 * FedaPay. Impayé, il bloque la création de tout nouvel UGC. Annulé quand la commission du deal est
 * rendue avant son paiement (UgcRefundService), ou par l'admin (ReliabilityReportService) : plus rien n'est dû, il ne se paie plus.
 */
enum CommissionSupplementStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Cancelled = 'cancelled';
}
