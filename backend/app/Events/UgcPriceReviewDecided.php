<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Booking;
use App\Models\Mission;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * L'admin a validé ou refusé une demande UGC envoyée sans preuve de prix (#316). Le Producteur est
 * prévenu (in-app et e-mail). Envoyé après le commit.
 */
class UgcPriceReviewDecided
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Booking|Mission $owner,
    ) {}
}
