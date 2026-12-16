<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Events\FaceUgcReactivated;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Models\Face;
use App\Models\Notification;
use Illuminate\Support\Facades\Log;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Notifie la Face que son compte UGC est réactivé (épic 5, story 5.3) — quel que
 * soit le chemin (complétion tardive / appel accepté / admin). suspension.face_id
 * est faces.id → résolu en users.id (piège 2.4, calque NotifyFaceOnDeliverableValidated).
 */
#[AsEventListener(event: FaceUgcReactivated::class)]
class NotifyFaceOnUgcReactivated
{
    use ResolvesUgcOwnerRecipients;

    public function handle(FaceUgcReactivated $event): void
    {
        try {
            $faceUser = $this->userOfProfile(Face::class, $event->suspension->face_id);
            if ($faceUser === null) {
                return;
            }

            Notification::create([
                'user_id' => $faceUser->id,
                'type' => 'ugc_account_reactivated',
                'data' => [
                    'message' => 'Votre compte UGC est réactivé — vous pouvez de nouveau accéder aux opportunités UGC.',
                    'url' => '/face/dashboard',
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('FaceUgcReactivated notification failed', [
                'suspension_id' => $event->suspension->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
