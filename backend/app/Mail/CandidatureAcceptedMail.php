<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\PrestationLocation;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Mail\Mailables\Content;

/** Email Face (tutoiement) : sa candidature UGC est acceptée → confirmer (ugc-8-2, D-8.2.g). */
final class CandidatureAcceptedMail extends BaseMail
{
    public function __construct(
        public readonly string $faceName,
        public readonly string $missionTitle,
        public readonly string $productName,
        public readonly string $reconfirmUrl,
        public readonly ?CarbonInterface $reconfirmDeadline = null,
        /** Mission prestation (#335) : où elle a lieu. Null pour un produit. L'adresse exacte n'est jamais ici. */
        public readonly ?PrestationLocation $prestationLocation = null,
        /** Mission prestation : jusqu'à quand renoncer sans sanction, ou l'avertissement (PrestationRenounceText::terms). */
        public readonly ?string $renounceTerms = null,
    ) {}

    protected function subjectLine(): string
    {
        return $this->prestationLocation === null
            ? 'Votre candidature a été acceptée : confirmez votre participation'
            : "Votre candidature a été acceptée\u{00A0}: confirmez votre place";
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.candidature-accepted',
            with: [
                'faceName' => $this->faceName,
                'missionTitle' => $this->missionTitle,
                'productName' => $this->productName,
                'reconfirmUrl' => $this->reconfirmUrl,
                'prestation' => $this->prestationLocation !== null,
                'onSite' => $this->prestationLocation === PrestationLocation::OnSite,
                'renounceTerms' => $this->renounceTerms,
                'formattedReconfirmDeadline' => $this->formatReconfirmDeadline(),
            ],
        );
    }

    /** « dimanche 11 octobre 2026 à 14:30 » (fuseau métier) ; null sans échéance. */
    private function formatReconfirmDeadline(): ?string
    {
        if ($this->reconfirmDeadline === null) {
            return null;
        }

        return Carbon::instance($this->reconfirmDeadline)
            ->setTimezone((string) config('app.business_timezone'))
            ->locale('fr')
            ->translatedFormat('l j F Y \à H:i');
    }
}
