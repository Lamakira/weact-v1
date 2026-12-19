<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Booking;
use App\Models\Mission;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Une demande UGC arrive à vérifier par l'admin : créée sans preuve de prix, ou renvoyée toujours sans
 * preuve (#316). Les adresses d'alerte sont prévenues. Envoyé après le commit.
 */
class UgcPriceReviewRequested
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Booking|Mission $owner,
    ) {}
}
