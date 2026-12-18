<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Events\UgcDisputeOpened;
use App\Events\UgcDisputeResolved;
use App\Events\UgcDisputeWithdrawn;
use App\Mail\UgcDisputeMail;
use App\Services\Ugc\UgcDisputeNotices;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * E-mail aux parties à l'ouverture, au retrait et à la décision d'un litige UGC : mêmes mots
 * que la notification dans l'app. Non bloquant, destinataire par destinataire.
 */
final class SendUgcDisputeEmails
{
    public function __construct(private readonly UgcDisputeNotices $notices) {}

    public function handle(UgcDisputeOpened|UgcDisputeWithdrawn|UgcDisputeResolved $event): void
    {
        foreach ($this->notices->recipients($event) as $recipient) {
            try {
                $notice = $this->notices->for($event, $recipient);
                if ($notice === null || $notice->email === '') {
                    continue;
                }

                Mail::to($notice->email)->queue(new UgcDisputeMail($notice));
                // Vidéo retirée (#313) : la Face ne le sait que par l'app.
                $withdrawn = $event instanceof UgcDisputeResolved && $recipient === UgcDisputeNotices::PRODUCER
                    ? $this->notices->videoWithdrawn($event, $recipient)
                    : null;
                if ($withdrawn !== null && $withdrawn->email !== '') {
                    Mail::to($withdrawn->email)->queue(new UgcDisputeMail($withdrawn));
                }
            } catch (\Throwable $e) {
                Log::warning('UGC dispute email failed', [
                    'ugc_dispute_id' => $event->dispute->id,
                    'event' => $event::class,
                    'recipient' => $recipient,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
