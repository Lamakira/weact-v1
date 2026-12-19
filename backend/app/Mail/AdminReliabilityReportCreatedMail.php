<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;

/**
 * Prévient les administrateurs qu'un signalement de fiabilité attend leur classement : la Face a répondu
 * « Non » à la question de valeur.
 */
final class AdminReliabilityReportCreatedMail extends BaseMail
{
    public function __construct(
        public readonly string $productName,
        public readonly string $faceName,
        public readonly string $producerName,
        public readonly string $declaredValue,
        public readonly string $reportUrl,
    ) {}

    protected function subjectLine(): string
    {
        return "Signalement de fiabilité à classer\u{00A0}: {$this->producerName}";
    }

    public function content(): Content
    {
        return new Content(view: 'emails.admin-reliability-report-created');
    }
}
