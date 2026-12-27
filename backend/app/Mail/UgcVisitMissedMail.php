<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;

/**
 * Place d'une mission prestation close sans passage (#338), pour la Face ou pour le Producteur. Mêmes mots
 * que la notification dans l'app : le Producteur n'y apprend jamais la suspension de la Face.
 */
final class UgcVisitMissedMail extends BaseMail
{
    public function __construct(
        public readonly string $heading,
        public readonly string $recipientName,
        public readonly string $text,
        public readonly string $action,
        public readonly string $url,
    ) {}

    protected function subjectLine(): string
    {
        return $this->heading;
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ugc-visit-missed',
            with: [
                'heading' => $this->heading,
                'recipientName' => $this->recipientName,
                'text' => $this->text,
                'action' => $this->action,
                'actionUrl' => rtrim((string) config('app.frontend_url'), '/').$this->url,
            ],
        );
    }
}
