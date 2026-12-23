<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;

/**
 * E-mail Producteur : une Face a renoncé à sa place dans une mission prestation (#337). Mêmes phrases que la
 * notification dans l'app.
 */
final class UgcPlaceRenouncedMail extends BaseMail
{
    public function __construct(
        public readonly string $producerName,
        public readonly string $faceName,
        public readonly string $missionTitle,
        /** Ce qui est crédité ; null pour une prestation seule, où aucun argent ne bouge. */
        public readonly ?string $money,
        public readonly string $opening,
        public readonly string $actionUrl,
        public readonly string $actionLabel,
    ) {}

    protected function subjectLine(): string
    {
        return ($this->faceName !== '' ? $this->faceName : 'La Face').' a renoncé à sa place';
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ugc-place-renounced',
            with: [
                'producerName' => $this->producerName,
                'faceName' => $this->faceName,
                'missionTitle' => $this->missionTitle,
                'money' => $this->money,
                'opening' => $this->opening,
                'actionUrl' => $this->actionUrl,
                'actionLabel' => $this->actionLabel,
            ],
        );
    }
}
