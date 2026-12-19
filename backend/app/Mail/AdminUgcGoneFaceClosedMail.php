<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;

/**
 * Prévient les administrateurs qu'un booking UGC est clos parce que la Face est partie (suspendue sans
 * reprise, compte supprimé, ou passage jamais confirmé) et que l'argent a été rendu au Producteur. Ne
 * reçoit que des textes, jamais le booking.
 */
final class AdminUgcGoneFaceClosedMail extends BaseMail
{
    public function __construct(
        public readonly string $dealName,
        public readonly string $reasonLabel,
        public readonly string $producerName,
        public readonly string $amount,
        public readonly string $bookingUrl,
    ) {}

    protected function subjectLine(): string
    {
        return "Booking UGC clos\u{00A0}: {$this->dealName}";
    }

    public function content(): Content
    {
        return new Content(view: 'emails.admin-ugc-gone-face-closed');
    }
}
