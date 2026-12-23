<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Enums\DeliverableKind;
use App\Events\DeliverableRejected;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Notification;
use App\Support\UgcPrestation;
use Illuminate\Support\Facades\Log;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: DeliverableRejected::class)]
class NotifyFaceOnDeliverableRejected
{
    use ResolvesUgcOwnerRecipients;

    /**
     * Notifie la Face que son livrable a été refusé, avec le motif (review_note).
     * La fenêtre d'upload du même kind est rouverte (chrono conservé, D-4.3.b).
     * Non-fatal : le rejet est déjà persisté (try/catch + Log::warning).
     */
    public function handle(DeliverableRejected $event): void
    {
        try {
            $deliverable = $event->deliverable;
            $owner = $deliverable->owner;

            if ($owner instanceof Booking) {
                $url = "/face/bookings/{$owner->uuid}";
            } elseif ($owner instanceof Candidature) {
                $owner->loadMissing('mission');
                $mission = $owner->mission;

                if ($mission === null) {
                    return;
                }

                $url = "/face/missions/{$mission->uuid}";
            } else {
                return;
            }

            $faceUser = $this->faceUserFor($owner);
            if ($faceUser === null) {
                return;
            }

            Notification::create([
                'user_id' => $faceUser->id,
                'type' => 'ugc_deliverable_rejected',
                'data' => [
                    // Prestation (#320) : la vidéo sur place, au féminin.
                    'message' => UgcPrestation::is($deliverable) && $deliverable->kind === DeliverableKind::Unboxing
                        ? "Votre vidéo sur place a été refusée\u{00A0}: {$deliverable->review_note}. Déposez une nouvelle version."
                        : "Votre {$deliverable->kind->label()} a été refusé\u{00A0}: {$deliverable->review_note}. Déposez une nouvelle version.",
                    'deliverable_id' => $deliverable->uuid,
                    'kind' => $deliverable->kind->value,
                    'url' => $url,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('DeliverableRejected notification failed', [
                'deliverable_id' => $event->deliverable->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
