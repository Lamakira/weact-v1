<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Events\PrestationVisitConfirmed;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Models\Booking;
use App\Models\Notification;
use Illuminate\Support\Facades\Log;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Prévient le Producteur dans l'app que la Face a confirmé son passage (#320), avec le nombre de
 * photos jointes, visibles sur le deal. Non fatal : le passage est déjà enregistré.
 */
#[AsEventListener(event: PrestationVisitConfirmed::class)]
class NotifyProducerOnPrestationVisitConfirmed
{
    use ResolvesUgcOwnerRecipients;

    public function handle(PrestationVisitConfirmed $event): void
    {
        try {
            $shipment = $event->shipment;
            $booking = $this->ugcOwnerFrom($shipment);
            $producerUser = $this->producerUserFor($booking);

            if (! $booking instanceof Booking || $producerUser === null) {
                return;
            }

            $faceName = $this->faceNameFor($booking);
            $photosCount = $shipment->receptionPhotos()->count();
            $days = (int) config('ugc.deliverable_days.prestation_on_site', 3);

            Notification::create([
                'user_id' => $producerUser->id,
                'type' => 'ugc_visit_confirmed',
                'data' => [
                    'message' => ($faceName !== '' ? $faceName : 'La Face')
                        ." a confirmé son passage pour « {$booking->nom_produit} ». "
                        .$photosCount.' photo'.($photosCount > 1 ? 's' : '').' jointe'.($photosCount > 1 ? 's' : '').'. '
                        ."La vidéo sur place est attendue sous {$days}\u{00A0}jours.",
                    'shipment_id' => $shipment->uuid,
                    'reception_photos_count' => $photosCount,
                    'url' => "/producer/bookings/{$booking->uuid}",
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('PrestationVisitConfirmed notification failed', [
                'shipment_id' => $event->shipment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
