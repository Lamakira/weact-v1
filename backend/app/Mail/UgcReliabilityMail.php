<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;

/**
 * Sanction de fiabilité (#318) : avertissement, blocage des nouveaux UGC ou complément de commission
 * à payer, pour le Producteur. Mêmes mots que la notification dans l'app.
 */
final class UgcReliabilityMail extends BaseMail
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
            view: 'emails.ugc-reliability',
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
