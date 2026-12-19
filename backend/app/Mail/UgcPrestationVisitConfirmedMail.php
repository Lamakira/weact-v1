<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;

/**
 * E-mail Producteur (vouvoiement) : la Face a confirmé son passage sur un booking prestation (#320).
 * Les photos se voient sur le deal ; la réponse de la Face à la question de valeur n'y figure jamais.
 */
final class UgcPrestationVisitConfirmedMail extends BaseMail
{
    public function __construct(
        public readonly string $producerName,
        public readonly string $faceName,
        public readonly string $prestationName,
        public readonly string $dealUrl,
        public readonly int $photosCount,
        public readonly int $onSiteDays,
    ) {}

    protected function subjectLine(): string
    {
        return ($this->faceName !== '' ? $this->faceName : 'La Face').' a confirmé son passage';
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ugc-prestation-visit-confirmed',
            with: [
                'producerName' => $this->producerName,
                'faceName' => $this->faceName,
                'prestationName' => $this->prestationName,
                'dealUrl' => $this->dealUrl,
                'photosCount' => $this->photosCount,
                'onSiteDays' => $this->onSiteDays,
            ],
        );
    }
}
