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
use App\Events\UgcDisputeOpened;
use App\Events\UgcDisputeResolved;
use App\Events\UgcDisputeWithdrawn;
use App\Models\Booking;
use Illuminate\Support\Facades\Log;

/**
 * Relaie les événements métier de transition vers le canal temps réel du booking.
 * Un litige UGC ouvert, retiré ou tranché sur un booking compte aussi : il change ce que
 * chaque partie peut faire, et une décision peut clore le deal.
 * Jamais bloquant : un échec de diffusion ne doit pas faire échouer la transition.
 */
class BroadcastBookingStatusChange
{
    public function handle(
        BookingAccepted|BookingRefused|BookingPaid|BookingPartiallyConfirmed|BookingCompleted|BookingCommissionPaid|BookingDisputeSettled|UgcDisputeOpened|UgcDisputeWithdrawn|UgcDisputeResolved $event,
    ): void {
        $booking = match (true) {
            $event instanceof UgcDisputeOpened,
            $event instanceof UgcDisputeWithdrawn,
            $event instanceof UgcDisputeResolved => $event->dispute->owner,
            default => $event->booking,
        };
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
