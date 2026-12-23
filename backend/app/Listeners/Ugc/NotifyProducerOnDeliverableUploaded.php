<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Enums\DeliverableKind;
use App\Events\DeliverableUploaded;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Notification;
use App\Support\UgcPrestation;
use Illuminate\Support\Facades\Log;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: DeliverableUploaded::class)]
class NotifyProducerOnDeliverableUploaded
{
    use ResolvesUgcOwnerRecipients;

    /**
     * Notifie le Producteur qu'une vidéo (Unboxing, sur place ou Avis) attend sa validation.
     * Non-fatal : l'upload est déjà persisté, une notif ratée ne doit pas
     * faire échouer le flux (try/catch + Log::warning, calque
     * NotifyProducerOnProductReceived ; leçon webhook no-throw + post-commit).
     */
    public function handle(DeliverableUploaded $event): void
    {
        try {
            $deliverable = $event->deliverable;
            $owner = $deliverable->owner;

            if ($owner instanceof Booking) {
                $productName = (string) $owner->nom_produit;
                $url = "/producer/bookings/{$owner->uuid}";
            } elseif ($owner instanceof Candidature) {
                $owner->loadMissing('mission');
                $mission = $owner->mission;

                if ($mission === null) {
                    return;
                }

                $productName = (string) $mission->nom_produit;
                $url = "/producer/missions/{$mission->uuid}?tab=livrables";
            } else {
                return;
            }

            $producerUser = $this->producerUserFor($owner);
            if ($producerUser === null) {
                return;
            }

            // Prestation (#320) : l'Unboxing est la vidéo sur place.
            $videoName = $deliverable->kind === DeliverableKind::Unboxing && UgcPrestation::is($owner)
                ? 'sur place'
                : $deliverable->kind->label();

            Notification::create([
                'user_id' => $producerUser->id,
                'type' => 'ugc_deliverable_uploaded',
                'data' => [
                    'message' => "Une nouvelle vidéo {$videoName} a été déposée pour « {$productName} »\u{00A0}: à valider sous 48\u{00A0}h",
                    'deliverable_id' => $deliverable->uuid,
                    'kind' => $deliverable->kind->value,
                    'url' => $url,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('DeliverableUploaded notification failed', [
                'deliverable_id' => $event->deliverable->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
