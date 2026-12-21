<?php

declare(strict_types=1);

namespace App\Services\Mail;

use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;

/**
 * Identifiant du job de file en cours. Il reste le même quand la file réessaie le job, alors que
 * le Message-ID de l'e-mail est régénéré à chaque essai.
 */
final class CurrentQueueJob
{
    /** @var list<string> Pile : un job peut en exécuter un autre en synchrone. */
    private array $ids = [];

    public function started(JobProcessing $event): void
    {
        $this->ids[] = (string) ($event->job->uuid() ?? $event->job->getJobId());
    }

    public function ended(JobAttempted $event): void
    {
        array_pop($this->ids);
    }

    /** Null hors de la file (envoi direct pendant une requête). */
    public function id(): ?string
    {
        return $this->ids === [] ? null : $this->ids[array_key_last($this->ids)];
    }
}
