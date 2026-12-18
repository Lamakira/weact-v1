<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Booking;
use App\Models\Mission;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Une demande UGC retenue par la vérification de prix part enfin (#316) : validée par l'admin, ou
 * renvoyée par le Producteur avec une preuve. Envoyé après le commit.
 */
class UgcPriceReviewReleased
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Booking|Mission $owner,
    ) {}
}
