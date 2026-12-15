<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\DisputeResolutionOutcome;
use App\Enums\EscrowStatus;
use App\Enums\FaceGender;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Mission;
use App\Models\UgcDispute;
use App\Services\FaceEntitlementService;
use App\Support\Money;
use Carbon\CarbonInterface;

/**
 * Choix offerts à l'admin pour un litige, avec ce que chacun va faire. La page admin affiche
 * ces blocs tels quels, et UgcDisputeService::resolve refuse tout choix absent d'ici : pour
 * ouvrir une décision, ajouter son bloc ici et son effet dans resolve.
 *
 * `blocked_reason` non nul : le choix existe mais le serveur le refusera (argent introuvable) ;
 * la page affiche la raison à la place du bouton.
 *
 * Icônes connues de la page : check, closed, wallet, fee, person, place. `lead` est un début de
 * phrase en gras (un montant).
 *
 * @phpstan-type Consequence array{icon: string, lead: string|null, text: string}
 * @phpstan-type Option array{
 *     outcome: string,
 *     title: string,
 *     action_label: string,
 *     closes_deal: bool,
 *     refund_amount: int,
 *     blocked_reason: string|null,
 *     summary: list<Consequence>,
 *     confirm: array{title: string, consequences: list<Consequence>, submit_label: string}
 * }
 */
class UgcDisputeOptions
{
    private const NBSP = "\u{00A0}";

    public function __construct(
        private readonly UgcDisputeEligibility $eligibility,
        private readonly UgcDisputeSettlement $settlement,
        private readonly UgcDisputeAmounts $amounts,
        private readonly FaceEntitlementService $entitlements,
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
            UgcDisputeType::ReceptionContested => [
                $this->receptionRejected($deal),
                $this->receptionConfirmed($deal),
            ],
            UgcDisputeType::ProductNotReceived => [],
        };
    }

    /**
     * Le choix tel que l'admin le lit, ou null s'il n'est pas offert pour ce litige.
     *
     * @return Option|null
     */
    public function find(UgcDispute $dispute, DisputeResolutionOutcome $outcome): ?array
    {
        foreach ($this->for($dispute) as $option) {
            if ($option['outcome'] === $outcome->value) {
                return $option;
            }
        }

        return null;
    }

    /**
     * Réception contestée, le Producteur a raison : le deal est clos, l'argent dû lui revient et
     * la place de mission se rouvre si elle le peut.
     *
     * @return Option
     */
    private function receptionRejected(Booking|Candidature $deal): array
    {
        $plan = $this->settlement->plan($deal);
        $refund = Money::format($plan['refund']);
        $producer = $this->producerName($deal);
        $paid = $this->amounts->isPaidFormula($deal);

        [$summary, $consequences] = match ($plan['case']) {
            UgcDisputeSettlement::DUE => [
                [
                    $this->line('closed', 'Deal clos par litige'),
                    $this->line('wallet', $paid ? "rendus à {$producer}" : "de commission rendus à {$producer}", $refund),
                    ...($paid ? [$this->line('fee', 'WeAct garde '.Money::format($this->amounts->kept($deal, $plan['refund'])))] : []),
                ],
                [
                    $this->line('closed', "Le deal est clos. {$this->faceName($deal)} ne livre plus de vidéo."),
                    $this->line('wallet', ($paid ? '' : 'de commission ').'sont crédités sur le portefeuille '.$this->of($producer).'.', $refund),
                    ...($paid ? [$this->line('fee', $this->keptDetail($deal, $plan['refund']))] : []),
                ],
            ],
            UgcDisputeSettlement::NOTHING_DUE => [
                [
                    $this->line('closed', 'Deal clos par litige'),
                    $this->line('wallet', 'à rendre'.self::NBSP.': la commission couvre toutes les places', $refund),
                ],
                [
                    $this->line('closed', "Le deal est clos. {$this->faceName($deal)} ne livre plus de vidéo."),
                    $this->line('wallet', 'à rendre'.self::NBSP.': la commission couvre toutes les places de la mission.', $refund),
                ],
            ],
            UgcDisputeSettlement::ALREADY_RETURNED => [
                [
                    $this->line('closed', 'Deal clos par litige'),
                    $this->line('wallet', 'à rendre'.self::NBSP.': '.Money::format($this->amounts->returned($deal)).' déjà rendus', $refund),
                ],
                [
                    $this->line('closed', 'Le deal est clos par litige.'),
                    $this->line('wallet', 'à rendre'.self::NBSP.': '.$this->alreadyReturned($deal), $refund),
                ],
            ],
            UgcDisputeSettlement::DEAL_ENDED => [
                [
                    $this->line('check', 'Le deal est déjà terminé'),
                    $this->line('wallet', 'à rendre', $refund),
                ],
                [
                    $this->line('check', 'Le deal est déjà terminé'.self::NBSP.': il ne change pas.'),
                    $this->line('wallet', 'à rendre'.self::NBSP.': '.$this->whyNothingIsDue($deal), $refund),
                ],
            ],
            default => [[$this->line('closed', 'Deal clos par litige')], []],
        };

        $closes = $plan['case'] !== UgcDisputeSettlement::DEAL_ENDED;
        if ($closes && $deal instanceof Candidature) {
            [$short, $long] = $this->place($deal);
            $summary[] = $this->line('place', $short);
            $consequences[] = $this->line('place', $long);
        }

        return [
            'outcome' => DisputeResolutionOutcome::FavorProducer->value,
            'title' => 'Le Producteur a raison',
            'action_label' => 'Donner raison au Producteur',
            'closes_deal' => $closes,
            'refund_amount' => $plan['refund'],
            'blocked_reason' => $plan['case'] === UgcDisputeSettlement::MONEY_MISSING ? $this->moneyMissing($deal) : null,
            'summary' => $summary,
            'confirm' => [
                'title' => "Donner raison à {$producer}".self::NBSP.'?',
                'consequences' => [...$consequences, $this->suspensionLine($deal)],
                'submit_label' => match (true) {
                    ! $closes => 'Enregistrer la décision',
                    $plan['refund'] > 0 => "Clore et rendre {$refund}",
                    default => 'Clore sans remboursement',
                },
            ],
        ];
    }

    /** « WeAct garde 8 000 F CFA : 4 000 F CFA de frais et 4 000 F CFA de part de palier. » */
    private function keptDetail(Booking|Candidature $deal, int $refund): string
    {
        $parts = $this->amounts->keptParts($deal);

        return 'WeAct garde '.Money::format($this->amounts->kept($deal, $refund)).self::NBSP.': '
            .Money::format($parts['fees']).' de frais et '.Money::format($parts['tier']).' de part de palier.';
    }

    /**
     * Ce que devient la place de mission libérée, en bref puis en détail.
     *
     * @return array{0: string, 1: string}
     */
    private function place(Candidature $deal): array
    {
        $openUntil = $this->settlement->placeOpenUntil($deal);
        if ($openUntil !== null) {
            return [
                'Place rouverte jusqu\'au '.$this->day($openUntil),
                'La place est rouverte aux candidatures jusqu\'au '.$this->day($openUntil).'.',
            ];
        }

        $deadline = $deal->mission?->date_limite_candidature;
        $passed = $deadline !== null && $deadline->toDateString() < Mission::businessToday();

        return [
            'Place non rouverte',
            'La place n\'est pas rouverte'.($passed
                ? self::NBSP.': les candidatures sont closes depuis le '.$this->day($deadline).'.'
                : ' aux candidatures.'),
        ];
    }

    /** Séquestre rendu sans remboursement de la commission : seule la suspension de la Face le fait. */
    private function alreadyReturned(Booking|Candidature $deal): string
    {
        $settlement = $deal instanceof Booking ? $deal->commission_refunded_at : null;

        return sprintf(
            'les %s ont déjà été rendus%s%s.',
            Money::format($this->amounts->returned($deal)),
            $this->onDay($settlement ?? ($this->amounts->escrow($deal)['settled_at'] ?? null)),
            $settlement === null ? ', à la suspension '.$this->of($this->faceName($deal)) : '',
        );
    }

    private function whyNothingIsDue(Booking|Candidature $deal): string
    {
        if ($this->amounts->returned($deal) > 0) {
            return $this->alreadyReturned($deal);
        }

        $escrow = $this->amounts->escrow($deal);
        if ($escrow !== null && $escrow['status'] === EscrowStatus::Released) {
            return sprintf(
                'les %s ont déjà été versés à %s%s.',
                Money::format($escrow['amount']),
                $this->faceName($deal),
                $this->onDay($escrow['settled_at']),
            );
        }

        return 'une décision sur un deal terminé ne rend pas d\'argent.';
    }

    private function moneyMissing(Booking|Candidature $deal): string
    {
        [$problem, $toCheck] = match (true) {
            $deal instanceof Candidature => ['Le séquestre de cette place est introuvable ou ne correspond pas à la mission.', 'la mission'],
            $this->amounts->isPaidFormula($deal) => ['Le séquestre de ce booking n\'est ni bloqué ni déjà rendu.', 'le booking'],
            default => ['La commission de ce booking n\'est pas enregistrée comme payée.', 'le booking'],
        };

        return "{$problem} Faites vérifier {$toCheck} par l'équipe technique avant de donner raison au Producteur.";
    }

    /**
     * La décision ne suspend personne, et ne lève pas une suspension déjà posée.
     *
     * @return Consequence
     */
    private function suspensionLine(Booking|Candidature $deal): array
    {
        $face = $deal instanceof Booking ? $deal->face?->userable : $deal->face;
        if ($face instanceof Face && $this->entitlements->isUgcSuspended($face)) {
            return $this->line('person', 'La suspension en cours n\'est pas levée.');
        }

        $suspended = $face instanceof Face && $face->sexe === FaceGender::HOMME ? 'suspendu' : 'suspendue';

        return $this->line('person', "{$this->faceName($deal)} n'est pas {$suspended}.");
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
            'blocked_reason' => null,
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

    /** « de Nala », « d'Aïcha » : élision devant une voyelle (ni h ni y, trop souvent prononcés). */
    private function of(string $name): string
    {
        return (preg_match('/^[aàâäeéèêëiîïoôöuùûüœæ]/iu', $name) === 1 ? "d'" : 'de ').$name;
    }

    /** « le 22 décembre 2026 » (fuseau métier), précédé d'une espace ; vide sans date. */
    private function onDay(?CarbonInterface $date): string
    {
        return $date === null ? '' : ' le '.$this->day($date->copy()->setTimezone((string) config('app.business_timezone')));
    }

    /** « 22 décembre 2026 ». Une date limite est déjà un jour du fuseau métier : aucune conversion. */
    private function day(CarbonInterface $date): string
    {
        return $date->copy()->locale('fr')->translatedFormat('j F Y');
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
