<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Events\UgcDisputeOpened;
use App\Events\UgcDisputeResolved;
use App\Events\UgcDisputeWithdrawn;
use App\Models\Notification;
use App\Services\Ugc\UgcDisputeNotices;
use Illuminate\Support\Facades\Log;

/**
 * Notification dans l'app (et push, par NotificationObserver) à l'ouverture, au retrait et à
 * la décision d'un litige UGC. Synchrone. Chaque destinataire est protégé : un échec est
 * journalisé et n'empêche ni l'autre partie ni les autres listeners.
 */
final class NotifyPartiesOnUgcDispute
{
    public function __construct(private readonly UgcDisputeNotices $notices) {}

    public function handle(UgcDisputeOpened|UgcDisputeWithdrawn|UgcDisputeResolved $event): void
    {
        foreach ($this->notices->recipients($event) as $recipient) {
            try {
                $this->notify($event, $recipient);
            } catch (\Throwable $e) {
                Log::warning('UGC dispute notification failed', [
                    'ugc_dispute_id' => $event->dispute->id,
                    'event' => $event::class,
                    'recipient' => $recipient,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function notify(UgcDisputeOpened|UgcDisputeWithdrawn|UgcDisputeResolved $event, string $recipient): void
    {
        $notice = $this->notices->for($event, $recipient);
        if ($notice === null || $notice->userId === null) {
            return;
        }

        $data = [
            'message' => $notice->message(),
            'ugc_dispute_id' => $event->dispute->uuid,
            'url' => $notice->url,
        ];

        // Types en littéral : les listes push et WhatsApp sont vérifiées en lisant ce code.
        match (true) {
            $event instanceof UgcDisputeOpened => Notification::create([
                'user_id' => $notice->userId, 'type' => 'ugc_dispute_opened', 'data' => $data,
            ]),
            $event instanceof UgcDisputeWithdrawn => Notification::create([
                'user_id' => $notice->userId, 'type' => 'ugc_dispute_withdrawn', 'data' => $data,
            ]),
            $event instanceof UgcDisputeResolved => Notification::create([
                'user_id' => $notice->userId, 'type' => 'ugc_dispute_resolved', 'data' => $data,
            ]),
        };
    }
}
