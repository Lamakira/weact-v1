<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Events\UgcPriceReviewDecided;
use App\Events\UgcPriceReviewExpired;
use App\Models\Booking;
use App\Models\Notification;
use App\Services\Ugc\PriceReviewNotices;
use Illuminate\Support\Facades\Log;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Prévient le Producteur, dans l'app, que l'admin a validé ou refusé (avec le motif) sa demande UGC
 * sans preuve de prix (#316), ou qu'elle a expiré. Non-fatal : l'état est déjà enregistré.
 */
#[AsEventListener(event: UgcPriceReviewDecided::class)]
#[AsEventListener(event: UgcPriceReviewExpired::class, method: 'handleExpired')]
final class NotifyProducerOnUgcPriceReviewDecided
{
    public function handle(UgcPriceReviewDecided $event): void
    {
        try {
            $owner = $event->owner;
            $notice = PriceReviewNotices::forProducer($owner);

            if ($notice === null) {
                return;
            }

            $message = $notice['reason'] !== ''
                ? $notice['text']."\nMotif\u{00A0}: ".$notice['reason']
                : $notice['text'];

            if ($notice['type'] === PriceReviewNotices::TYPE_APPROVED) {
                Notification::create([
                    'user_id' => $notice['recipient']->id,
                    'type' => 'ugc_price_review_approved',
                    'data' => [
                        'message' => $message,
                        $owner instanceof Booking ? 'booking_id' : 'mission_id' => $owner->id,
                        'url' => $notice['url'],
                    ],
                ]);
            } else {
                Notification::create([
                    'user_id' => $notice['recipient']->id,
                    'type' => 'ugc_price_review_refused',
                    'data' => [
                        'message' => $message,
                        $owner instanceof Booking ? 'booking_id' : 'mission_id' => $owner->id,
                        'url' => $notice['url'],
                    ],
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('UgcPriceReviewDecided notification failed', [
                'owner' => $event->owner::class,
                'owner_id' => $event->owner->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function handleExpired(UgcPriceReviewExpired $event): void
    {
        try {
            $owner = $event->owner;
            $notice = PriceReviewNotices::expired($owner, $event->reason);

            if ($notice === null) {
                return;
            }

            Notification::create([
                'user_id' => $notice['recipient']->id,
                'type' => 'ugc_price_review_expired',
                'data' => [
                    'message' => $notice['text'],
                    $owner instanceof Booking ? 'booking_id' : 'mission_id' => $owner->id,
                    'url' => $notice['url'],
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('UgcPriceReviewExpired notification failed', [
                'owner' => $event->owner::class,
                'owner_id' => $event->owner->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
