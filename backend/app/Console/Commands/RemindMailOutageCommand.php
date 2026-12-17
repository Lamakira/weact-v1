<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Mail\MailOutageTracker;
use Illuminate\Console\Command;

/**
 * Rappelle aux admins, par web push, qu'une panne d'envoi d'e-mails dure encore (au plus un rappel par 24 h),
 * et envoie l'annonce de panne ou de rétablissement retenue parce que la précédente était trop récente.
 */
class RemindMailOutageCommand extends Command
{
    protected $signature = 'mail:outage-remind';

    protected $description = 'Send the daily web push reminder to admins while an e-mail sending outage is ongoing.';

    public function handle(MailOutageTracker $tracker): int
    {
        $tracker->announceIfHeld();

        $this->info($tracker->remindIfDue() ? 'Reminder sent.' : 'No reminder due.');

        return self::SUCCESS;
    }
}
