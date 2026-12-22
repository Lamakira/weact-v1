<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;

/**
 * Email Face (tutoiement, D-7.1.e) : la commission est réglée → accepte le deal pour recevoir le produit (ugc-7-3, D-7.3.d).
 * Booking prestation (#319) : pas de colis, le créneau se fixe dans la conversation.
 */
final class UgcCommissionPaidMail extends BaseMail
{
    public function __construct(
        public readonly string $faceName,
        public readonly string $producerName,
        public readonly string $productName,
        public readonly string $dealUrl,
        public readonly bool $prestation = false,
        public readonly bool $hasPay = false,
    ) {}

    protected function subjectLine(): string
    {
        return "C'est réglé : acceptez votre deal UGC 🎁";
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ugc-commission-paid',
            with: [
                'faceName' => $this->faceName,
                'producerName' => $this->producerName,
                'productName' => $this->productName,
                'dealUrl' => $this->dealUrl,
                'prestation' => $this->prestation,
                'due' => $this->hasPay ? 'le paiement' : 'la commission',
            ],
        );
    }
}
