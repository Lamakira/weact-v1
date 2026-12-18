<?php

declare(strict_types=1);

namespace App\Listeners\Booking;

use App\Events\BookingCreated;
use App\Events\UgcPriceReviewReleased;
use App\Models\Booking;
use App\Models\Notification;
use Illuminate\Support\Facades\Log;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: BookingCreated::class)]
#[AsEventListener(event: UgcPriceReviewReleased::class, method: 'handleReleased')]
class NotifyFaceOnBookingReceived
{
    /**
     * Handle the event — notify the Face of a new booking request.
     * Non-fatal: booking is already persisted. Notification failure only logs a warning.
     */
    public function handle(BookingCreated $event): void
    {
        // Demande sans preuve de prix (#316) : la Face n'en entend parler qu'une fois la demande partie.
        if ($event->booking->isHeldForPriceReview()) {
            return;
        }

        $this->notify($event->booking);
    }

    /**
     * Demande retenue par la vérification de prix, puis validée par l'admin ou renvoyée avec une
     * preuve (#316) : elle part vers la Face, qui la reçoit comme une demande neuve.
     */
    public function handleReleased(UgcPriceReviewReleased $event): void
    {
        if ($event->owner instanceof Booking) {
            $this->notify($event->owner);
        }
    }

    private function notify(Booking $booking): void
    {
        try {

            $booking->loadMissing('producer.userable');
            $producerName = (string) data_get($booking, 'producer.userable.display_name', 'Le Producteur');
            // A UGC dotation has no shoot date/location → omit them from the message.
            $formattedDate = $booking->date_debut?->format('d/m/Y');
            $dateSuffix = $formattedDate ? " le {$formattedDate}" : '';
            $locationSuffix = $booking->lieu ? " à {$booking->lieu}" : '';
            // Lot B10 : échéance de réponse (demandes cash ; l'UGC répond après la commission).
            $deadlineLabel = $booking->faceResponseDeadlineLabel();
            $deadlineSuffix = $deadlineLabel !== null ? ". Répondez avant le {$deadlineLabel}." : '';

            Notification::create([
                'user_id' => $booking->face_id,
                'type' => 'booking_received',
                'data' => [
                    'message' => "{$producerName} souhaite vous booker pour {$booking->type_contenu}{$dateSuffix}{$locationSuffix}{$deadlineSuffix}",
                    'booking_id' => $booking->id,
                    'url' => "/face/bookings/{$booking->uuid}",
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('BookingReceived notification failed', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
