<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Events\UgcCommissionRefunded;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Mail\AdminUgcGoneFaceClosedMail;
use App\Models\Booking;
use App\Support\Money;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Booking UGC clos parce que la Face est partie (UgcRefundReason::closesDealOfGoneFace()) : e-mail aux
 * adresses d'alerte admin (ADMIN_ALERT_EMAILS), en file d'attente. Aucune adresse : rien ne part. Un
 * échec est journalisé en warning, adresse par adresse, et n'annule rien ; jamais en critical, ce niveau
 * écrit lui-même à ces adresses.
 */
#[AsEventListener(event: UgcCommissionRefunded::class)]
final class SendAdminUgcGoneFaceClosedEmail
{
    use ResolvesUgcOwnerRecipients;

    public function handle(UgcCommissionRefunded $event): void
    {
        $booking = $event->owner;
        if (! $booking instanceof Booking || $booking->commission_refund_reason?->closesDealOfGoneFace() !== true) {
            return;
        }

        /** @var list<string> $recipients */
        $recipients = config('alerts.critical.recipients', []);

        foreach ($recipients as $recipient) {
            try {
                Mail::to($recipient)->queue($this->mailFor($event, $booking));
            } catch (\Throwable $e) {
                Log::warning('AdminUgcGoneFaceClosedMail queue failed', [
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function mailFor(UgcCommissionRefunded $event, Booking $booking): AdminUgcGoneFaceClosedMail
    {
        return new AdminUgcGoneFaceClosedMail(
            dealName: (string) $booking->nom_produit,
            reasonLabel: (string) $booking->commission_refund_reason?->label(),
            producerName: $this->producerSubjectFor($booking),
            amount: Money::format($event->credited ?? (int) $booking->montant_total_producteur),
            bookingUrl: rtrim((string) config('app.frontend_url'), '/').'/admin/bookings/'.$booking->uuid,
        );
    }
}
