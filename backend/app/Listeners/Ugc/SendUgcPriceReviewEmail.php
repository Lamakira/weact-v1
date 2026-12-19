<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Events\UgcPriceReviewDecided;
use App\Events\UgcPriceReviewExpired;
use App\Mail\UgcPriceReviewMail;
use App\Services\Ugc\PriceReviewNotices;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Canal e-mail de la décision de l'admin sur une demande UGC sans preuve de prix (#316), et de son
 * expiration. Non-fatal.
 */
#[AsEventListener(event: UgcPriceReviewDecided::class)]
#[AsEventListener(event: UgcPriceReviewExpired::class)]
final class SendUgcPriceReviewEmail
{
    public function handle(UgcPriceReviewDecided|UgcPriceReviewExpired $event): void
    {
        try {
            $notice = $event instanceof UgcPriceReviewExpired
                ? PriceReviewNotices::expired($event->owner, $event->reason)
                : PriceReviewNotices::forProducer($event->owner);

            if ($notice === null) {
                return;
            }

            $email = trim((string) $notice['recipient']->email);

            if ($email === '') {
                return;
            }

            Mail::to($email)->queue(new UgcPriceReviewMail(
                subjectText: $notice['subject'],
                text: $notice['text'],
                reason: $notice['reason'],
                url: $notice['url'],
                cta: $notice['cta'],
            ));
        } catch (\Throwable $e) {
            Log::warning('UgcPriceReviewMail queue failed', [
                'owner' => $event->owner::class,
                'owner_id' => $event->owner->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
