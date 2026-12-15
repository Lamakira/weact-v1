<?php

declare(strict_types=1);

namespace App\Listeners\Booking;

use App\Events\BookingAccepted;
use App\Events\BookingCommissionPaid;
use App\Events\BookingCompleted;
use App\Events\BookingDisputeSettled;
use App\Events\BookingPaid;
use App\Events\BookingPartiallyConfirmed;
use App\Events\BookingRefused;
use App\Events\BookingStatusChanged;
use App\Events\UgcDisputeResolved;
use App\Models\Booking;
use Illuminate\Support\Facades\Log;

/**
 * Relaie les événements métier de transition vers le canal temps réel du booking.
 * Un litige UGC tranché sur un booking compte aussi : il peut clore le deal.
 * Jamais bloquant : un échec de diffusion ne doit pas faire échouer la transition.
 */
class BroadcastBookingStatusChange
{
    public function handle(
        BookingAccepted|BookingRefused|BookingPaid|BookingPartiallyConfirmed|BookingCompleted|BookingCommissionPaid|BookingDisputeSettled|UgcDisputeResolved $event,
    ): void {
        $booking = $event instanceof UgcDisputeResolved ? $event->dispute->owner : $event->booking;
        if (! $booking instanceof Booking) {
            return;
        }

        try {
            BookingStatusChanged::dispatch($booking);
        } catch (\Throwable $e) {
            Log::warning('BookingStatusChanged broadcast failed', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
