<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;

/**
 * Prévient les administrateurs qu'une demande UGC envoyée sans preuve de prix attend leur vérification.
 */
final class AdminUgcPriceReviewRequestedMail extends BaseMail
{
    public function __construct(
        public readonly string $title,
        public readonly string $kindLabel,
        public readonly string $producerName,
        public readonly string $declaredValue,
        public readonly string $reviewUrl,
    ) {}

    protected function subjectLine(): string
    {
        return "Demande UGC à vérifier\u{00A0}: {$this->title}";
    }

    public function content(): Content
    {
        return new Content(view: 'emails.admin-ugc-price-review-requested');
    }
}
