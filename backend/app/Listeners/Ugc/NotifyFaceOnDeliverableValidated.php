<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Enums\DeliverableKind;
use App\Events\DeliverableValidated;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Notification;
use App\Support\UgcPrestation;
use Illuminate\Support\Facades\Log;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: DeliverableValidated::class)]
class NotifyFaceOnDeliverableValidated
{
    use ResolvesUgcOwnerRecipients;

    /**
     * Notifie la Face que son livrable est validé. Message kind-aware : Unboxing
     * validé → « déposez votre Avis (14 j) » ; Avis validé → « deal terminé ».
     * Non-fatal : la validation est déjà persistée (try/catch + Log::warning).
     */
    public function handle(DeliverableValidated $event): void
    {
        try {
            $deliverable = $event->deliverable;
            $owner = $deliverable->owner;

            if ($owner instanceof Booking) {
                $productName = (string) $owner->nom_produit;
                $url = "/face/bookings/{$owner->uuid}";
            } elseif ($owner instanceof Candidature) {
                $owner->loadMissing('mission');
                $mission = $owner->mission;

                if ($mission === null) {
                    return;
                }

                $productName = (string) $mission->nom_produit;
                $url = "/face/missions/{$mission->uuid}";
            } else {
                return;
            }

            $faceUser = $this->faceUserFor($owner);
            if ($faceUser === null) {
                return;
            }

            $message = match (true) {
                // Prestation (#320) : la vidéo sur place, et le délai de l'avis d'une prestation.
                $deliverable->kind === DeliverableKind::Unboxing && UgcPrestation::is($owner) => "Votre vidéo sur place « {$productName} » est validée\u{00A0}: vous pouvez maintenant déposer votre Avis ("
                    .(int) config('ugc.deliverable_days.prestation_avis', 7)."\u{00A0}jours).",
                $deliverable->kind === DeliverableKind::Unboxing => "Votre Unboxing « {$productName} » est validé\u{00A0}: vous pouvez maintenant déposer votre Avis (14\u{00A0}jours).",
                default => "Votre deal UGC « {$productName} » est terminé\u{00A0}: bravo, votre Avis est validé\u{00A0}!",
            };

            Notification::create([
                'user_id' => $faceUser->id,
                'type' => 'ugc_deliverable_validated',
                'data' => [
                    'message' => $message,
                    'deliverable_id' => $deliverable->uuid,
                    'kind' => $deliverable->kind->value,
                    'url' => $url,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('DeliverableValidated notification failed', [
                'deliverable_id' => $event->deliverable->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
