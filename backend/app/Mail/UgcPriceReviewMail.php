<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;

/**
 * Décision de l'admin sur une demande UGC sans preuve de prix (#316) : validée, ou refusée avec le
 * motif ; ou expiration de cette demande. Pour le Producteur.
 */
final class UgcPriceReviewMail extends BaseMail
{
    public function __construct(
        public readonly string $subjectText,
        public readonly string $text,
        public readonly string $reason,
        public readonly string $url,
        public readonly string $cta,
    ) {}

    protected function subjectLine(): string
    {
        return $this->subjectText;
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ugc-price-review',
            with: [
                'heading' => $this->subjectText,
                'text' => $this->text,
                'reason' => $this->reason,
                'actionUrl' => rtrim((string) config('app.frontend_url'), '/').$this->url,
                'cta' => $this->cta,
            ],
        );
    }
}
