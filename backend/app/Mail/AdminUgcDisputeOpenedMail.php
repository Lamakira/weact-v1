<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;

/**
 * Prévient les administrateurs qu'un litige UGC attend leur décision. Ne reçoit que des
 * textes, jamais le UgcDispute : le message du signalement ne sort pas du back-office.
 */
final class AdminUgcDisputeOpenedMail extends BaseMail
{
    public function __construct(
        public readonly string $typeLabel,
        public readonly string $openedByName,
        public readonly string $faceName,
        public readonly string $producerName,
        public readonly string $formula,
        public readonly string $disputeUrl,
    ) {}

    protected function subjectLine(): string
    {
        return "Litige UGC à trancher\u{00A0}: {$this->typeLabel}";
    }

    public function content(): Content
    {
        return new Content(view: 'emails.admin-ugc-dispute-opened');
    }
}
