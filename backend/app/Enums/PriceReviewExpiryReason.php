<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Pourquoi une demande UGC retenue par la vérification de prix expire : la première de ces échéances
 * atteinte (PriceReviewService::expiry).
 */
enum PriceReviewExpiryReason
{
    /** Booking prestation : sa période de validité est finie. */
    case PeriodOver;

    /** Mission : sa date limite de candidature est passée. */
    case DeadlinePassed;

    /** Demande refusée, jamais renvoyée dans le délai de correction. */
    case NotCorrected;
}
