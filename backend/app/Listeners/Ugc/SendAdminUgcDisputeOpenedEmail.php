<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Events\UgcDisputeOpened;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Mail\AdminUgcDisputeOpenedMail;
use App\Models\Booking;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * E-mail aux adresses d'alerte admin (ADMIN_ALERT_EMAILS), en file d'attente. Aucune adresse :
 * rien ne part. Un échec est journalisé en warning, adresse par adresse, et n'annule rien ;
 * jamais en critical, ce niveau écrit lui-même à ces adresses.
 */
#[AsEventListener(event: UgcDisputeOpened::class)]
final class SendAdminUgcDisputeOpenedEmail
{
    use ResolvesUgcOwnerRecipients;

    public function handle(UgcDisputeOpened $event): void
    {
        /** @var list<string> $recipients */
        $recipients = config('alerts.critical.recipients', []);

        foreach ($recipients as $recipient) {
            try {
                Mail::to($recipient)->queue($this->mailFor($event));
            } catch (\Throwable $e) {
                Log::warning('AdminUgcDisputeOpenedMail queue failed', [
                    'ugc_dispute_id' => $event->dispute->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function mailFor(UgcDisputeOpened $event): AdminUgcDisputeOpenedMail
    {
        $dispute = $event->dispute;
        $deal = $dispute->owner;
        $face = $this->faceSubjectFor($deal);
        $producer = $this->producerSubjectFor($deal);

        return new AdminUgcDisputeOpenedMail(
            typeLabel: $dispute->type->label(),
            openedByName: $dispute->type->openedBy() === 'producer' ? $producer : $face,
            faceName: $face,
            producerName: $producer,
            formula: $dispute->formulaLabel().', '.($deal instanceof Booking ? 'booking' : 'mission'),
            disputeUrl: rtrim((string) config('app.frontend_url'), '/').'/admin/ugc/disputes?litige='.$dispute->uuid,
        );
    }
}
