<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Complément de commission dû après une sous-déclaration prouvée (#318) : à payer, puis payé par
 * FedaPay. Impayé, il bloque la création de tout nouvel UGC. Annulé quand la commission du deal est
 * rendue avant son paiement (UgcRefundService), ou par l'admin (ReliabilityReportService) : plus rien n'est dû, il ne se paie plus.
 * Rendu quand la commission du deal est rendue après son paiement (UgcRefundService, décision du PO du
 * 2026-12-21) : crédité sur le portefeuille du Producteur, une fois ; il ne se paie plus et ne compte plus dans les revenus.
 */
enum CommissionSupplementStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';
}
