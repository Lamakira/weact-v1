<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Events\ShipmentConfirmed;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Notification;
use Illuminate\Support\Facades\Log;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: ShipmentConfirmed::class)]
class NotifyFaceOnShipmentConfirmed
{
    use ResolvesUgcOwnerRecipients;

    /**
     * Notifie la Face que son produit est en route (numéro de suivi inclus).
     * Non-fatal : le shipment est déjà persisté.
     */
    public function handle(ShipmentConfirmed $event): void
    {
        try {
            $shipment = $event->shipment;
            $owner = $shipment->owner;

            if ($owner instanceof Booking) {
                $owner->loadMissing('producer.userable');
                $producerName = (string) data_get($owner, 'producer.userable.display_name', 'Le producteur');
                $productName = (string) $owner->nom_produit;
                $url = "/face/bookings/{$owner->uuid}";
            } elseif ($owner instanceof Candidature) {
                $owner->loadMissing('mission.producer');
                $mission = $owner->mission;
                $producerName = (string) data_get($mission, 'producer.display_name', 'Le producteur');
                $productName = (string) ($mission->nom_produit ?? '');
                $url = $mission !== null ? "/face/missions/{$mission->uuid}" : '/face/missions';
            } else {
                return;
            }

            $faceUser = $this->faceUserFor($owner);
            if ($faceUser === null) {
                return;
            }

            Notification::create([
                'user_id' => $faceUser->id,
                'type' => 'ugc_shipment_confirmed',
                'data' => [
                    'message' => "{$producerName} a expédié votre produit « {$productName} » via {$shipment->transporteur} — numéro de suivi : {$shipment->numero_suivi}.",
                    'shipment_id' => $shipment->uuid, // identifiant public (parité ShipmentResource: id = uuid)
                    'url' => $url,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('ShipmentConfirmed notification failed', [
                'shipment_id' => $event->shipment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
