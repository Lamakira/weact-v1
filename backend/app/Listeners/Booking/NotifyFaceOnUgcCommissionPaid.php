<?php

declare(strict_types=1);

namespace App\Listeners\Booking;

use App\Events\BookingCommissionPaid;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Models\Notification;
use Illuminate\Support\Facades\Log;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: BookingCommissionPaid::class)]
class NotifyFaceOnUgcCommissionPaid
{
    use ResolvesUgcOwnerRecipients;

    /**
     * Notifie la Face que la commission du deal UGC est réglée — elle peut
     * désormais accepter le booking (UGC 2.4, enablement annoncé en 1.5).
     * Non-fatal : le statut commission_paid est déjà persisté.
     */
    public function handle(BookingCommissionPaid $event): void
    {
        try {
            $booking = $event->booking;
            $faceUser = $this->faceUserFor($booking);
            if ($faceUser === null) {
                return;
            }

            $booking->loadMissing('producer.userable');
            $producerName = (string) data_get($booking, 'producer.userable.display_name', 'Le producteur');

            // Phrase connue de DeletedNameInNotifications, qui en retire le nom d'un compte supprimé.
            $due = $booking->hasUgcPay() ? 'le paiement' : 'la commission WeAct';

            Notification::create([
                'user_id' => $faceUser->id,
                'type' => 'ugc_commission_paid',
                'data' => [
                    'message' => "{$producerName} a réglé {$due}\u{00A0}: acceptez le deal UGC pour "
                        .($booking->isPrestation() ? 'profiter de la prestation.' : 'recevoir le produit.'),
                    'booking_id' => $booking->id,
                    'url' => "/face/bookings/{$booking->uuid}",
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('BookingCommissionPaid face notification failed', [
                'booking_id' => $event->booking->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
