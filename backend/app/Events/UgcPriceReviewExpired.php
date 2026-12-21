<?php

declare(strict_types=1);

namespace App\Events;

use App\Enums\PriceReviewExpiryReason;
use App\Models\Booking;
use App\Models\Mission;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Une demande UGC retenue par la vérification de prix a expiré (booking) ou a été clôturée (mission).
 * Le Producteur seul est prévenu : la Face n'a jamais vu la demande, donc jamais BookingExpired ici.
 * Envoyé après le commit.
 */
class UgcPriceReviewExpired
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Booking|Mission $owner,
        public readonly PriceReviewExpiryReason $reason,
    ) {}
}
