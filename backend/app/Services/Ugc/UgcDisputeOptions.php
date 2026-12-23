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
use App\Models\Deliverable;
use App\Models\Face;
use App\Models\Mission;
use App\Models\UgcDispute;
use App\Models\UgcSuspension;
use App\Services\FaceEntitlementService;
use App\Support\FrenchText;
use App\Support\Money;
use App\Support\PrestationRenounceText;
use App\Support\UgcDealFace;
use App\Support\UgcPrestation;
use Carbon\CarbonInterface;

/**
 * Choix offerts à l'admin pour un litige, avec ce que chacun va faire. La page admin affiche
 * ces blocs tels quels, et UgcDisputeService::resolve refuse tout choix absent d'ici : pour
 * ouvrir une décision, ajouter son bloc ici et son effet dans resolve.
 *
 * `blocked_reason` non nul : le choix existe mais le serveur le refusera (argent introuvable, réception que la Face ne pourrait pas suivre) ;
 * la page affiche la raison à la place du bouton.
 *
 * `confirm.warning`, présent seulement quand le choix clôt un deal dont une vidéo est validée : elle
 * sera retirée au Producteur (UgcDisputeSettlement::close), la page l'annonce avant de confirmer.
 *
 * `face_gone`, présent seulement sur un choix qui laisserait le deal continuer alors que la Face d'un
 * booking a supprimé son compte : il clôt le booking et rend `refund_amount` (closureWithoutFace).
 *
 * Icônes connues de la page : check, closed, wallet, fee, person, place, clock, lock. `lead` est un début de
 * phrase en gras (un montant).
 *
 * @phpstan-type Consequence array{icon: string, lead: string|null, text: string}
 * @phpstan-type Option array{
 *     outcome: string,
 *     title: string,
 *     action_label: string,
 *     closes_deal: bool,
 *     face_gone?: true,
 *     refund_amount: int,
 *     blocked_reason: string|null,
 *     summary: list<Consequence>,
 *     confirm: array{title: string, consequences: list<Consequence>, submit_label: string, note_audience?: string, warning?: array{title: string, text: string}}
 * }
 */
class UgcDisputeOptions
{
    private const NBSP = "\u{00A0}";

    public function __construct(
        private readonly UgcDisputeEligibility $eligibility,
        private readonly UgcDisputeSettlement $settlement,
        private readonly UgcDisputeAmounts $amounts,
        private readonly UgcTunnelGuard $tunnel,
        private readonly FaceEntitlementService $entitlements,
        private readonly UgcDeadlineService $deadlines,
        private readonly UgcRefundService $refunds,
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

        $options = match ($dispute->type) {
            UgcDisputeType::ReceptionContested => [
                $this->closure($deal, UgcDisputeType::ReceptionContested),
                $this->receptionConfirmed($deal),
            ],
            UgcDisputeType::ProductNotReceived => $this->notReceived($deal),
            UgcDisputeType::ProductDamaged => [
                $this->closure($deal, UgcDisputeType::ProductDamaged),
                $this->dealResumes($deal),
            ],
            UgcDisputeType::FalseVisitConfirmation => [
                $this->closure($deal, UgcDisputeType::FalseVisitConfirmation),
                $this->receptionConfirmed($deal, visit: true),
            ],
            UgcDisputeType::PrestationNotProvided => [
                $this->closure($deal, UgcDisputeType::PrestationNotProvided),
                $this->visitStillAwaited($deal),
            ],
        };

        $refund = $deal instanceof Booking && $deal->face?->hasAnonymizedEmail() === true
            ? $this->refunds->goneFaceRefundAmount($deal)
            : 0;

        if ($refund !== 0) {
            $options = array_map(
                fn (array $option): array => $option['closes_deal'] ? $option : $this->closureWithoutFace($deal, $option, $refund),
                $options,
            );
        }
        if (! UgcDealFace::isDeleted($deal)) {
            return $options;
        }

        // Le motif ne part plus qu'au Producteur (UgcDisputeNotices::for).
        $audience = "Envoyé {$this->producerWords($deal)['to']}.";

        return array_map(
            fn (array $option): array => [...$option, 'confirm' => [...$option['confirm'], 'note_audience' => $audience]],
            $options,
        );
    }

    /**
     * Le choix laisserait le deal continuer, mais la Face a supprimé son compte : le booking est clos et
     * l'argent rendu dans la même transaction (UgcDisputeService::closeBookingWithoutFace).
     *
     * @param  Option  $option
     * @return Option
     */
    private function closureWithoutFace(Booking $deal, array $option, int $refund): array
    {
        $producer = $this->producerWords($deal);
        $amount = Money::format($refund);
        // Séquestre déjà rendu, ou aucun : il ne reste que la commission.
        $commission = $refund === (int) $deal->commission_ugc ? 'de commission ' : '';

        return [
            ...$option,
            'closes_deal' => true,
            'face_gone' => true,
            'refund_amount' => $refund,
            'summary' => [
                $this->line('closed', 'Booking clos'.self::NBSP.': la Face a supprimé son compte'),
                $this->line('wallet', "{$commission}rendus {$producer['to']}", $amount),
            ],
            'confirm' => [
                'title' => $option['confirm']['title'],
                'consequences' => [
                    $this->line('closed', 'Le booking est clos'.self::NBSP.': la Face a supprimé son compte et ne livrera pas ses vidéos.'),
                    $this->line('wallet', "{$commission}sont crédités sur le portefeuille {$producer['of']}.", $amount),
                    ...$this->paidSupplementLine($deal),
                ],
                'submit_label' => "Clore et rendre {$amount}",
            ],
        ];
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
     * Produit non reçu. Un envoi déjà reçu avec ce litige ouvert est une anomalie (la réception
     * ferme le signalement) : aucun choix, la page le dit et le serveur refuse.
     *
     * @return list<Option>
     */
    private function notReceived(Booking|Candidature $deal): array
    {
        $undecidable = ! $this->eligibility->dealEnded($deal)
            && $deal->shipment?->tunnel_status !== UgcTunnelStatus::Shipped;

        return $undecidable ? [] : [
            $this->receptionRecorded($deal),
            $this->closure($deal, UgcDisputeType::ProductNotReceived),
        ];
    }

    /**
     * Produit non reçu, le Producteur a raison : la réception est enregistrée et le deal continue.
     *
     * @return Option
     */
    private function receptionRecorded(Booking|Candidature $deal): array
    {
        $producer = $this->producerWords($deal);
        $face = $this->faceWords($deal);
        $days = (int) config('ugc.deliverable_days.unboxing', 7);
        $ended = $this->eligibility->dealEnded($deal);

        return [
            ...$this->side(DisputeResolutionOutcome::FavorProducer),
            'closes_deal' => false,
            'refund_amount' => 0,
            'blocked_reason' => ! $ended && $this->tunnel->blocker($deal) !== null
                ? 'La réception ne peut pas être enregistrée'.self::NBSP.": dans l'état actuel du deal, {$face['inline']} ne pourrait pas envoyer sa vidéo. Faites vérifier "
                    .($deal instanceof Booking ? 'le booking' : 'la mission')." par l'équipe technique avant de donner raison au Producteur."
                : null,
            'summary' => $ended
                ? [
                    $this->line('check', 'Le deal est déjà terminé'),
                    $this->line('wallet', 'Aucun mouvement d\'argent'),
                ]
                : [
                    $this->line('check', 'Réception enregistrée, sans photo'),
                    $this->line('clock', "{$days} jours pour envoyer la vidéo Unboxing"),
                    $this->line('wallet', 'Aucun mouvement d\'argent'),
                ],
            'confirm' => [
                'title' => "Donner raison {$producer['to']}".self::NBSP.'?',
                'consequences' => $ended
                    ? [
                        $this->line('check', 'Le deal est déjà terminé'.self::NBSP.': il ne change pas.'),
                        $this->line('wallet', 'Aucun mouvement d\'argent.'),
                    ]
                    : [
                        $this->line('check', 'La réception est enregistrée à la date de votre décision, sans photo.'),
                        $this->line('clock', "{$face['subject']} a {$days} jours pour envoyer sa vidéo Unboxing."),
                        $this->line('wallet', 'Aucun mouvement d\'argent.'),
                        $this->line('lock', "{$producer['subject']} ne pourra pas contester cette réception."),
                    ],
                'submit_label' => $ended ? 'Enregistrer la décision' : 'Enregistrer la réception',
            ],
        ];
    }

    /**
     * Produit abîmé ou différent, le Producteur a raison (#314) : le deal reprend et la Face repart du
     * temps qui lui restait au signalement. Aucun argent ne bouge. Deal déjà suspendu au signalement (le
     * délai de 72 h repoussé par un autre litige le permet) : il le reste.
     *
     * @return Option
     */
    private function dealResumes(Booking|Candidature $deal): array
    {
        $producer = $this->producerWords($deal);
        $face = $this->faceWords($deal);
        $ended = $this->eligibility->dealEnded($deal);
        $shipment = $deal->shipment;
        $suspended = ! $ended && $shipment?->tunnel_status === UgcTunnelStatus::Suspended;
        $left = $shipment === null ? null : $this->deadlines->pausedRemainingSecondsFor($shipment);
        $kind = $shipment === null ? null : $this->deadlines->chronoWindowFor($shipment)['kind'] ?? null;
        $video = $kind === null ? 'sa vidéo' : "sa vidéo {$kind->label()}";

        return [
            ...$this->side(DisputeResolutionOutcome::FavorProducer),
            'closes_deal' => false,
            'refund_amount' => 0,
            'blocked_reason' => null,
            'summary' => match (true) {
                $ended => [
                    $this->line('check', 'Le deal est déjà terminé'),
                    $this->line('wallet', 'Aucun mouvement d\'argent'),
                ],
                $suspended => [
                    $this->line('check', 'Le deal reste suspendu'),
                    $this->line('wallet', 'Aucun mouvement d\'argent avec cette décision'),
                ],
                default => [
                    $this->line('check', 'Le deal reprend'),
                    ...($left === null ? [] : [$this->line('clock', $this->duration($left).' pour '.$video)]),
                    $this->line('wallet', 'Aucun mouvement d\'argent'),
                ],
            },
            'confirm' => [
                'title' => "Donner raison {$producer['to']}".self::NBSP.'?',
                'consequences' => match (true) {
                    $ended => [
                        $this->line('check', 'Le deal est déjà terminé'.self::NBSP.': il ne change pas.'),
                        $this->line('wallet', 'Aucun mouvement d\'argent.'),
                    ],
                    $suspended => [
                        $this->line('check', 'Le deal reste suspendu'.self::NBSP.': la suspension en cours n\'est pas levée.'),
                        $this->line('wallet', 'Aucun mouvement d\'argent avec cette décision.'),
                        ...$this->withoutResume($deal),
                    ],
                    default => [
                        $this->line('check', 'Le deal reprend.'),
                        $this->line('clock', $left === null
                            ? "{$face['subject']} repart du temps qui lui restait au signalement."
                            : "{$face['subject']} repart du temps qui lui restait au signalement".self::NBSP.': '.$this->duration($left)." pour {$video}."),
                        $this->line('wallet', 'Aucun mouvement d\'argent.'),
                    ],
                },
                'submit_label' => $ended || $suspended ? 'Enregistrer la décision' : 'Reprendre le deal',
            ],
        ];
    }

    /**
     * Prestation non assurée, le Producteur a raison (#321) : le deal continue tel quel. Aucun passage
     * n'est enregistré ; la Face peut encore confirmer le sien tant que la période de validité court.
     *
     * @return Option
     */
    private function visitStillAwaited(Booking|Candidature $deal): array
    {
        $producer = $this->producerWords($deal);
        $face = $this->faceWords($deal);
        $ended = $this->eligibility->dealEnded($deal);
        $lastDay = UgcPrestation::terms($deal)?->validity_ends_on;
        $over = $lastDay !== null && Mission::businessToday() > $lastDay->toDateString();
        $until = $lastDay === null ? null : $this->day($lastDay);

        // Un booking est alors clos par la décision (closureWithoutFace) ; une place, par la règle d'absence.
        if (! $ended && $deal instanceof Candidature && UgcDealFace::isDeleted($deal)) {
            return $this->placeFreedWithoutFace($producer);
        }

        [$summary, $detail] = match (true) {
            $ended => [null, null],
            $until === null => [null, null],
            $over => [
                "Période de validité finie le {$until}",
                "La période de validité s'est terminée le {$until}".self::NBSP.": {$face['inline']} ne peut plus confirmer son passage.",
            ],
            default => [
                "Passage possible jusqu'au {$until}",
                "{$face['subject']} peut confirmer son passage jusqu'au {$until}.",
            ],
        };

        return [
            ...$this->side(DisputeResolutionOutcome::FavorProducer),
            'closes_deal' => false,
            'refund_amount' => 0,
            'blocked_reason' => null,
            'summary' => $ended
                ? [
                    $this->line('check', 'Le deal est déjà terminé'),
                    $this->line('wallet', 'Aucun mouvement d\'argent'),
                ]
                : [
                    $over ? $this->line('closed', $deal instanceof Booking ? 'Le booking sera clos automatiquement' : 'La place sera close automatiquement') : $this->line('check', 'Le deal continue'),
                    ...($summary === null ? [] : [$this->line('clock', $summary)]),
                    $this->line('wallet', 'Aucun mouvement d\'argent'),
                ],
            'confirm' => [
                'title' => "Donner raison {$producer['to']}".self::NBSP.'?',
                'consequences' => $ended
                    ? [
                        $this->line('check', 'Le deal est déjà terminé'.self::NBSP.': il ne change pas.'),
                        $this->line('wallet', 'Aucun mouvement d\'argent.'),
                    ]
                    : [
                        $this->line('check', ($over ? '' : 'Le deal continue. ').'Aucun passage n\'est enregistré.'),
                        ...($detail === null ? [] : [$this->line('clock', $detail)]),
                        $this->line('wallet', 'Aucun mouvement d\'argent avec cette décision.'),
                        $this->line('closed', $this->withoutVisit($deal)),
                    ],
                'submit_label' => 'Enregistrer la décision',
            ],
        ];
    }

    /**
     * Même choix quand la Face d'une place a supprimé son compte : elle ne viendra plus, la règle d'absence
     * libère la place sans sanction (DeletedAccountCleanup::freeWaitingPlace).
     *
     * @param  array{to: string}  $producer
     * @return Option
     */
    private function placeFreedWithoutFace(array $producer): array
    {
        return [
            ...$this->side(DisputeResolutionOutcome::FavorProducer),
            'closes_deal' => false,
            'refund_amount' => 0,
            'blocked_reason' => null,
            'summary' => [
                $this->line('closed', 'La place sera libérée'.self::NBSP.': la Face a supprimé son compte'),
                $this->line('wallet', 'Aucun mouvement d\'argent'),
            ],
            'confirm' => [
                'title' => "Donner raison {$producer['to']}".self::NBSP.'?',
                'consequences' => [
                    $this->line('check', 'Aucun passage n\'est enregistré.'),
                    $this->line('closed', 'La Face a supprimé son compte'.self::NBSP.': la place sera libérée '
                        .Booking::PRESTATION_NO_SHOW_GRACE_HOURS.self::NBSP.'h après la fin de la période.'),
                    $this->line('wallet', 'Aucun mouvement d\'argent avec cette décision.'),
                ],
                'submit_label' => 'Enregistrer la décision',
            ],
        ];
    }

    /**
     * Absence de la Face, règle de #322 (booking) et #338 (place), qui ne s'arrête que pendant le litige : la
     * décision la laisse reprendre. Mission prestation seule : rien n'est payé par place, la commission de
     * publication suit la règle « aucune Face venue » (#339).
     */
    private function withoutVisit(Booking|Candidature $deal): string
    {
        $producer = $this->producerWords($deal);
        $face = $this->faceWords($deal)['inline'];
        $kept = $deal instanceof Candidature ? $deal->mission?->keptCommissionReason() : null;
        $start = 'Sans passage confirmé '.Booking::PRESTATION_NO_SHOW_GRACE_HOURS.self::NBSP.'h après la fin de la période, ';
        $suspended = "{$face} est suspendue ".PrestationRenounceText::suspensionDays();

        return $start.match (true) {
            $deal instanceof Booking => "le booking est clos, {$suspended} et {$producer['inline']} est remboursé de tout ce qu'il a payé.",
            $this->amounts->isPaidFormula($deal) => "la place est close, {$suspended} et {$producer['inline']} est remboursé de tout ce qu'il a payé pour cette place.",
            $kept !== null => "la place est close et {$suspended}. WeAct garde la commission de publication".self::NBSP.": {$kept}.",
            default => "la place est close et {$suspended}. La commission de publication n'est rendue {$producer['to']} que si aucune Face n'est venue.",
        };
    }

    /** « 5 jours et 6 heures », « 1 jour », « 3 heures », « 40 minutes ». */
    private function duration(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $plural = fn (int $count, string $unit): string => $count.self::NBSP.$unit.($count > 1 ? 's' : '');

        return match (true) {
            $days > 0 && $hours > 0 => $plural($days, 'jour').' et '.$plural($hours, 'heure'),
            $days > 0 => $plural($days, 'jour'),
            $hours > 0 => $plural($hours, 'heure'),
            default => $plural(max(1, intdiv($seconds, 60)), 'minute'),
        };
    }

    /**
     * Le choix qui clôt le deal : réception contestée ou fausse confirmation de passage et raison au
     * Producteur, ou produit non reçu ou abîmé ou prestation non assurée et raison à la Face. L'argent
     * dû revient au Producteur et la place de mission se rouvre si elle le peut.
     *
     * @return Option
     */
    private function closure(Booking|Candidature $deal, UgcDisputeType $type): array
    {
        $forFace = $type->closesInFavorOfFace();
        // Maquettes A5 et A6 : la Face qui signale un produit abîmé ou une prestation non assurée
        // n'est pas sanctionnée.
        $notSanctioned = in_array($type, [UgcDisputeType::ProductDamaged, UgcDisputeType::PrestationNotProvided], true);
        $plan = $this->settlement->plan($deal, $type);
        $refund = Money::format($plan['refund']);
        $producer = $this->producerWords($deal);
        $face = $this->faceWords($deal);
        $paid = $this->amounts->isPaidFormula($deal);
        // Booking payant gagné par le Producteur : la commission est rendue aussi, WeAct ne garde rien.
        $keeps = $paid && (int) $this->amounts->kept($deal, $plan['refund']) > 0;
        $paidBackInFull = $paid && ! $keeps;
        // Ce que la suspension de la Face avait déjà rendu : la décision ne rend plus que la commission.
        $earlier = $this->amounts->returned($deal);
        // La commission du booking revient au Producteur (UgcDisputeSettlement::closeBooking), son complément payé aussi.
        $commissionBack = $deal instanceof Booking && (! $paid || ! $forFace);

        // Place de mission prestation (#340) : maquettes A3 et A4.
        $isPlace = $deal instanceof Candidature && UgcPrestation::is($deal);
        $closedTitle = $isPlace ? 'Place close par litige' : 'Deal clos par litige';
        // Sur une place, WeAct n'a pas de « commission » du deal : c'est sa part de ce qui a été payé.
        $commissionOnly = $isPlace ? 'de part de WeAct ' : 'de commission ';

        $closed = $this->line('closed', ($isPlace ? 'La place est close. ' : 'Le deal est clos. ').$face['subject'].match (true) {
            $isPlace && ! $forFace => ' ne compte pas comme une Face venue.',
            ! $forFace => ' ne livre plus de vidéo.',
            $notSanctioned => ' n\'est pas '.($this->face($deal)?->sexe === FaceGender::HOMME ? 'sanctionné.' : 'sanctionnée.'),
            $this->isSuspended($deal) => ' n\'a pas de vidéo à livrer.',
            default => ' n\'a pas de vidéo à livrer et garde son accès à l\'UGC.',
        });

        [$summary, $consequences] = match ($plan['case']) {
            UgcDisputeSettlement::DUE => [
                [
                    $this->line('closed', $closedTitle),
                    $this->line('wallet', ($paid && $earlier === 0 ? '' : $commissionOnly)."rendus {$producer['to']}"
                        .($earlier > 0 ? ', en plus des '.Money::format($earlier).' déjà rendus' : ''), $refund),
                    ...($keeps ? [$this->line('fee', 'WeAct garde '.Money::format($this->amounts->kept($deal, $plan['refund'])))] : []),
                ],
                [
                    $closed,
                    $this->line('wallet', ($paid && $earlier === 0 ? '' : $commissionOnly).'sont crédités sur le portefeuille '.$producer['of']
                        .($paidBackInFull && $earlier === 0 ? self::NBSP.($isPlace
                            ? ': tout ce qu\'il a payé pour cette place, part de WeAct comprise.'
                            : ': tout ce qu\'il a payé, commission comprise.') : '.'), $refund),
                    ...($commissionBack ? $this->paidSupplementLine($deal) : []),
                    ...($earlier > 0 ? [$this->line('wallet', ucfirst($this->alreadyReturned($deal)))] : []),
                    ...($keeps ? [$this->line('fee', $this->keptDetail($deal, $plan['refund']))] : []),
                ],
            ],
            UgcDisputeSettlement::NOTHING_DUE => $isPlace ? $this->publicationCommission($deal, $forFace, $closedTitle, $closed) : [
                [
                    $this->line('closed', 'Deal clos par litige'),
                    $this->line('wallet', 'à rendre'.self::NBSP.': '.($deal instanceof Booking ? 'commission non rendue' : 'la commission couvre toutes les places'), $refund),
                ],
                [
                    $closed,
                    $this->line('wallet', 'à rendre'.self::NBSP.': '.($deal instanceof Booking
                        ? 'WeAct garde la commission de '.Money::format($this->amounts->kept($deal)).'.'
                        : 'la commission couvre toutes les places de la mission.'), $refund),
                ],
            ],
            UgcDisputeSettlement::ALREADY_RETURNED => [
                [
                    $this->line('closed', $closedTitle),
                    $this->line('wallet', 'à rendre'.self::NBSP.': '.Money::format($this->amounts->returned($deal)).' déjà rendus', $refund),
                ],
                [
                    $this->line('closed', $isPlace ? 'La place est close par litige.' : 'Le deal est clos par litige.'),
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
            default => [[$this->line('closed', $closedTitle)], []],
        };

        $closes = $plan['case'] !== UgcDisputeSettlement::DEAL_ENDED;
        if ($closes && $deal instanceof Candidature) {
            [$short, $long] = $this->place($deal);
            $summary[] = $this->line('place', $short);
            $consequences[] = $this->line('place', $long);
            $others = $isPlace ? $this->otherPlaces($deal) : 0;
            if ($others > 0) {
                $consequences[] = $this->line('person', $others === 1
                    ? 'L\'autre place prise de la mission ne change pas.'
                    : "Les {$others} autres places prises de la mission ne changent pas.");
            }
        }

        // « garde son accès à l'UGC » le dit déjà.
        $accessStated = $forFace && in_array($closed, $consequences, true) && ! $this->isSuspended($deal);

        return [
            ...$this->side($forFace ? DisputeResolutionOutcome::FavorFace : DisputeResolutionOutcome::FavorProducer),
            'closes_deal' => $closes,
            'refund_amount' => $plan['refund'],
            'blocked_reason' => $plan['case'] === UgcDisputeSettlement::MONEY_MISSING ? $this->moneyMissing($deal, $forFace) : null,
            'summary' => $summary,
            'confirm' => [
                'title' => 'Donner raison '.($forFace ? $face['to'] : $producer['to']).self::NBSP.'?',
                'consequences' => $accessStated ? $consequences : [...$consequences, $this->suspensionLine($deal)],
                'submit_label' => match (true) {
                    ! $closes => 'Enregistrer la décision',
                    $plan['refund'] > 0 => "Clore et rendre {$refund}",
                    $isPlace => 'Clore la place',
                    default => 'Clore sans remboursement',
                },
                ...($closes ? $this->videoWarning($deal) : []),
            ],
        ];
    }

    /**
     * Mission prestation seule : la place ne porte aucun argent, il reste à dire ce que devient la commission de
     * publication. Gardée quand la prestation n'a pas été assurée ou qu'une autre Face est venue ; sinon rendue par le contrôle horaire de #339,
     * une seule fois et seulement si aucune Face n'est venue : rien n'est rendu par la décision.
     *
     * @param  Consequence  $closed
     * @return array{0: list<Consequence>, 1: list<Consequence>}
     */
    private function publicationCommission(Candidature $deal, bool $forFace, string $closedTitle, array $closed): array
    {
        $commission = Money::format($deal->mission?->commission_ugc);
        $producer = $this->producerWords($deal);

        $kept = $forFace
            ? "la prestation n'a pas été assurée par {$producer['inline']}"
            : $deal->mission?->keptCommissionReason();

        [$short, $long] = $kept !== null
            ? [
                "WeAct garde {$commission} de commission de publication",
                "WeAct garde les {$commission} de commission de publication".self::NBSP.": {$kept}.",
            ]
            : [
                'Commission de publication rendue plus tard, si aucune Face n\'est venue',
                "Aucun argent n'est rendu par cette décision. Les {$commission} de commission de publication seront rendus {$producer['to']} automatiquement, une fois toutes les places closes, si aucune Face n'est venue.",
            ];

        return [
            [$this->line('closed', $closedTitle), $this->line('fee', $short)],
            [$closed, $this->line('fee', $long)],
        ];
    }

    /** Places prises par d'autres Faces. Compte déjà chargé par la liste de l'admin (Mission::withFreePlaceFacts). */
    private function otherPlaces(Candidature $deal): int
    {
        $mission = $deal->mission;

        return $mission === null
            ? 0
            : (int) ($mission->getAttributes()['engaged_candidatures_count'] ?? $mission->engagedCandidaturesCount()) - 1;
    }

    /**
     * « La vidéo Unboxing d'Aïcha Dossou, validée le 8 décembre, sera retirée à Nala Cosmétiques. »
     * Vide sans vidéo validée.
     *
     * @return array{warning?: array{title: string, text: string}}
     */
    private function videoWarning(Booking|Candidature $deal): array
    {
        $videos = $this->settlement->videosToWithdraw($deal);
        if ($videos->isEmpty()) {
            return [];
        }

        $face = $this->faceWords($deal)['of'];
        $producer = $this->producerWords($deal);
        $one = $videos->count() === 1;
        $names = $videos->map(fn (Deliverable $video): string => $video->kind->afterVideo(UgcPrestation::is($deal)))->join(', ', ' et ');
        $dates = $videos->map(fn (Deliverable $video): string => 'le '.$this->shortDay($video->validated_at))->join(', ', ' et ');

        return ['warning' => [
            'title' => $one ? 'Cette décision retire une vidéo' : 'Cette décision retire des vidéos',
            'text' => ($one
                ? "La vidéo {$names} {$face}, validée {$dates}, sera retirée {$producer['to']}. Il ne pourra plus la voir ni la télécharger. Vous la verrez toujours."
                : "Les vidéos {$names} {$face}, validées {$dates}, seront retirées {$producer['to']}. Il ne pourra plus les voir ni les télécharger. Vous les verrez toujours."),
        ]];
    }

    /** « 8 décembre », dans le fuseau métier. */
    private function shortDay(?CarbonInterface $date): string
    {
        return $date === null ? '' : $date->copy()->setTimezone((string) config('app.business_timezone'))->locale('fr')->translatedFormat('j F');
    }

    /**
     * @return array{outcome: string, title: string, action_label: string}
     */
    private function side(DisputeResolutionOutcome $outcome): array
    {
        return [
            'outcome' => $outcome->value,
            'title' => $outcome->label(),
            'action_label' => $outcome->actionLabel(),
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
            // Un envoi jamais reçu ne suspend pas la Face.
            $settlement === null && $deal->shipment?->recu_le !== null ? ', à la suspension '.$this->faceWords($deal)['of'] : '',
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
                'les %s ont déjà été versés %s%s.',
                Money::format($escrow['amount']),
                $this->faceWords($deal)['to'],
                $this->onDay($escrow['settled_at']),
            );
        }

        return 'une décision sur un deal terminé ne rend pas d\'argent.';
    }

    private function moneyMissing(Booking|Candidature $deal, bool $forFace): string
    {
        [$problem, $toCheck] = match (true) {
            $deal instanceof Booking && ! $forFace && ! $this->settlement->commissionCollected($deal) => ['La commission de ce booking n\'est pas enregistrée comme payée.', 'le booking'],
            $deal instanceof Candidature => ['Le séquestre de cette place est introuvable ou ne correspond pas à la mission.', 'la mission'],
            $this->amounts->isPaidFormula($deal) => ['Le séquestre de ce booking n\'est ni bloqué ni déjà rendu.', 'le booking'],
            default => ['La commission de ce booking n\'est pas enregistrée comme payée.', 'le booking'],
        };

        return "{$problem} Faites vérifier {$toCheck} par l'équipe technique avant de donner raison ".($forFace ? 'à la Face.' : 'au Producteur.');
    }

    /**
     * La décision ne suspend personne, et ne lève pas une suspension déjà posée.
     *
     * @return Consequence
     */
    private function suspensionLine(Booking|Candidature $deal): array
    {
        if ($this->isSuspended($deal)) {
            return $this->line('person', 'La suspension en cours n\'est pas levée.');
        }

        $suspended = $this->face($deal)?->sexe === FaceGender::HOMME ? 'suspendu' : 'suspendue';

        return $this->line('person', "{$this->faceWords($deal)['subject']} n'est pas {$suspended}.");
    }

    private function isSuspended(Booking|Candidature $deal): bool
    {
        $face = $this->face($deal);

        return $face !== null && $this->entitlements->isUgcSuspended($face);
    }

    private function face(Booking|Candidature $deal): ?Face
    {
        $face = $deal instanceof Booking ? $deal->face?->userable : $deal->face;

        return $face instanceof Face ? $face : null;
    }

    /**
     * Réception contestée, ou fausse confirmation de passage (#321), la Face a raison : rien ne change
     * pour le deal. Dans les deux cas, la vidéo Avis redevient validable.
     *
     * @return Option
     */
    private function receptionConfirmed(Booking|Candidature $deal, bool $visit = false): array
    {
        $ended = $this->eligibility->dealEnded($deal);
        $suspended = $deal->shipment?->tunnel_status === UgcTunnelStatus::Suspended;

        [$summary, $detail] = match (true) {
            $ended => ['Le deal est déjà terminé', 'Le deal est déjà terminé'.self::NBSP.': il ne change pas.'],
            $suspended => ['Le deal reste suspendu', 'Le deal reste suspendu'.self::NBSP.': la suspension en cours n\'est pas levée.'],
            default => ['Le deal continue', 'Le deal continue. Les délais de la Face ne changent pas.'],
        };

        // Deal suspendu : la décision ne rend rien, mais la fin de la fenêtre de reprise le fera.
        $noMoney = 'Aucun mouvement d\'argent'.(! $ended && $suspended ? ' avec cette décision' : '');
        $consequences = [
            $this->line('check', $detail),
            $this->line('wallet', $noMoney.'.'),
            ...(! $ended && $suspended ? $this->withoutResume($deal) : []),
        ];
        if (! $ended && ! $suspended) {
            $consequences[] = $this->line('check', $this->producerWords($deal)['subject'].' peut de nouveau valider la vidéo Avis.');
        }

        return [
            ...$this->side(DisputeResolutionOutcome::FavorFace),
            'closes_deal' => false,
            'refund_amount' => 0,
            'blocked_reason' => null,
            'summary' => [
                $this->line('check', $summary),
                $this->line('wallet', $noMoney),
            ],
            'confirm' => [
                'title' => 'Donner raison '.$this->faceWords($deal)['to'].self::NBSP.'?',
                'consequences' => $consequences,
                'submit_label' => $visit ? 'Confirmer le passage' : 'Confirmer la réception',
            ],
        ];
    }

    /**
     * Ce qui suivra un deal laissé suspendu si la Face ne le reprend pas (UgcSuspensionService::
     * closeAbandonedBooking et releaseAbandonedPlace), ou si sa fenêtre est déjà finie : un litige ouvert
     * retient la clôture, pas la fenêtre. Vide quand un booking n'a plus rien à rendre.
     *
     * @return list<Consequence>
     */
    private function withoutResume(Booking|Candidature $deal): array
    {
        $faceId = (int) ($deal instanceof Candidature ? $deal->face_id : $deal->face?->userable_id);
        $over = $deal->shipment !== null && UgcSuspension::resumeWindowPassed($deal->shipment, $faceId);
        $unless = $over
            ? 'La fenêtre de reprise est finie'.self::NBSP.': '
            : "Si {$this->faceWords($deal)['inline']} ne reprend pas le deal avant la fin de sa fenêtre de reprise, ";
        if ($deal instanceof Candidature) {
            return [$this->line('clock', $unless.($over ? 'la' : 'sa').' place sera libérée, sans mouvement d\'argent.')];
        }

        $refund = $this->refunds->goneFaceRefundAmount($deal);

        return $refund === 0 ? [] : [
            $this->line('clock', $unless.'le booking sera clos et la commission de '
                .Money::format($refund)." sera rendue {$this->producerWords($deal)['to']}."),
            ...$this->paidSupplementLine($deal, later: true),
        ];
    }

    /**
     * Complément de commission payé, rendu avec la commission du booking (UgcRefundService::settleSupplements).
     * Vide sans complément payé. `$later` : la commission ne sera rendue qu'à la fin de la fenêtre de reprise.
     *
     * @return list<Consequence>
     */
    private function paidSupplementLine(Booking|Candidature $deal, bool $later = false): array
    {
        $amount = $deal instanceof Booking ? $this->refunds->paidSupplementsAmount($deal) : 0;

        return $amount === 0 ? [] : [$this->line('wallet', 'Le complément de commission payé ('.Money::format($amount).') lui '
            .($later ? 'sera' : 'est').' aussi rendu.')];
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
        return FrenchText::of($name);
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

    /**
     * La Face selon sa place dans la phrase ; sans nom connu, son rôle avec l'article qui convient.
     *
     * @return array{subject: string, inline: string, to: string, of: string}
     */
    private function faceWords(Booking|Candidature $deal): array
    {
        $name = UgcDealFace::name($deal);

        return $name !== ''
            ? $this->named($name)
            : ['subject' => 'La Face', 'inline' => 'la Face', 'to' => 'à la Face', 'of' => 'de la Face'];
    }

    /**
     * Le Producteur, comme `faceWords()`.
     *
     * @return array{subject: string, inline: string, to: string, of: string}
     */
    private function producerWords(Booking|Candidature $deal): array
    {
        $name = trim((string) data_get($deal, $deal instanceof Booking ? 'producer.userable.display_name' : 'mission.producer.display_name'));

        return $name !== ''
            ? $this->named($name)
            : ['subject' => 'Le Producteur', 'inline' => 'le Producteur', 'to' => 'au Producteur', 'of' => 'du Producteur'];
    }

    /**
     * @return array{subject: string, inline: string, to: string, of: string}
     */
    private function named(string $name): array
    {
        return ['subject' => $name, 'inline' => $name, 'to' => "à {$name}", 'of' => $this->of($name)];
    }
}
