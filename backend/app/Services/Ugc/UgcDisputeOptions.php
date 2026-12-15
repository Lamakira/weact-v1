<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\DisputeResolutionOutcome;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\UgcDispute;

/**
 * Choix offerts à l'admin pour un litige, avec ce que chacun va faire. La page admin affiche
 * ces blocs tels quels, et UgcDisputeService::resolve refuse tout choix absent d'ici : pour
 * ouvrir une décision, ajouter son bloc ici et son effet dans resolve.
 *
 * Icônes connues de la page : check, closed, wallet, fee, person. `lead` est un début de
 * phrase en gras (un montant).
 *
 * @phpstan-type Consequence array{icon: string, lead: string|null, text: string}
 * @phpstan-type Option array{
 *     outcome: string,
 *     title: string,
 *     action_label: string,
 *     closes_deal: bool,
 *     refund_amount: int,
 *     summary: list<Consequence>,
 *     confirm: array{title: string, consequences: list<Consequence>, submit_label: string}
 * }
 */
class UgcDisputeOptions
{
    private const NBSP = "\u{00A0}";

    public function __construct(
        private readonly UgcDisputeEligibility $eligibility,
    ) {}

    /**
     * @return list<Option>
     */
    public function for(UgcDispute $dispute): array
    {
        $deal = $dispute->owner;
        if ($dispute->status !== UgcDisputeStatus::Open || $deal === null) {
            return [];
        }

        return match ($dispute->type) {
            UgcDisputeType::ReceptionContested => [$this->receptionConfirmed($deal)],
            UgcDisputeType::ProductNotReceived => [],
        };
    }

    public function allows(UgcDispute $dispute, DisputeResolutionOutcome $outcome): bool
    {
        return in_array($outcome->value, array_column($this->for($dispute), 'outcome'), true);
    }

    /**
     * Réception contestée, la Face a raison : rien ne change pour le deal.
     *
     * @return Option
     */
    private function receptionConfirmed(Booking|Candidature $deal): array
    {
        $ended = $this->eligibility->dealEnded($deal);
        $suspended = $deal->shipment?->tunnel_status === UgcTunnelStatus::Suspended;

        [$summary, $detail] = match (true) {
            $ended => ['Le deal est déjà terminé', 'Le deal est déjà terminé'.self::NBSP.': il ne change pas.'],
            $suspended => ['Le deal reste suspendu', 'Le deal reste suspendu'.self::NBSP.': la suspension en cours n\'est pas levée.'],
            default => ['Le deal continue', 'Le deal continue. Les délais de la Face ne changent pas.'],
        };

        $consequences = [
            $this->line('check', $detail),
            $this->line('wallet', 'Aucun mouvement d\'argent.'),
        ];
        if (! $ended && ! $suspended) {
            $consequences[] = $this->line('check', $this->producerName($deal).' peut de nouveau valider la vidéo Avis.');
        }

        return [
            'outcome' => DisputeResolutionOutcome::FavorFace->value,
            'title' => 'La Face a raison',
            'action_label' => 'Donner raison à la Face',
            'closes_deal' => false,
            'refund_amount' => 0,
            'summary' => [
                $this->line('check', $summary),
                $this->line('wallet', 'Aucun mouvement d\'argent'),
            ],
            'confirm' => [
                'title' => 'Donner raison à '.$this->faceName($deal).self::NBSP.'?',
                'consequences' => $consequences,
                'submit_label' => 'Confirmer la réception',
            ],
        ];
    }

    /**
     * @return Consequence
     */
    private function line(string $icon, string $text, ?string $lead = null): array
    {
        return ['icon' => $icon, 'lead' => $lead, 'text' => $text];
    }

    private function faceName(Booking|Candidature $deal): string
    {
        return (string) data_get($deal, $deal instanceof Booking ? 'face.userable.display_name' : 'face.display_name', 'la Face');
    }

    private function producerName(Booking|Candidature $deal): string
    {
        return (string) data_get($deal, $deal instanceof Booking ? 'producer.userable.display_name' : 'mission.producer.display_name', 'Le Producteur');
    }
}
