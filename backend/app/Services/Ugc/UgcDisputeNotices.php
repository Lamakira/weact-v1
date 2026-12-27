<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\DisputeResolutionOutcome;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Events\UgcDisputeOpened;
use App\Events\UgcDisputeResolved;
use App\Events\UgcDisputeWithdrawn;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\Mission;
use App\Models\UgcDispute;
use App\Support\FrenchText;
use App\Support\Money;
use App\Support\PrestationRenounceText;
use App\Support\UgcDealFace;
use App\Support\UgcPrestation;
use App\ValueObjects\UgcDisputeNotice;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Qui prévenir d'un litige UGC, et avec quels mots. Source unique de la notification dans
 * l'app, du push et de l'e-mail, pour un booking comme pour une candidature.
 *
 * Deux règles de confidentialité : le message de l'auteur n'est jamais repris, et l'argent
 * n'est dit qu'au Producteur.
 */
class UgcDisputeNotices
{
    use ResolvesUgcOwnerRecipients;

    public const PRODUCER = 'producer';

    public const FACE = 'face';

    private const DISPUTE_ANCHOR = '#litige-ugc';

    public function __construct(
        private readonly UgcDisputeAmounts $amounts,
        private readonly UgcDisputeEligibility $eligibility,
        private readonly UgcDeadlineService $deadlines,
    ) {}

    /**
     * Ouverture et retrait : l'autre partie. Décision : les deux. Retrait qui a clos le booking d'une Face
     * au compte supprimé : le Producteur, à qui cet avis est le seul à dire le montant rendu.
     *
     * @return list<string>
     */
    public function recipients(UgcDisputeOpened|UgcDisputeWithdrawn|UgcDisputeResolved $event): array
    {
        if ($event instanceof UgcDisputeResolved) {
            return [self::PRODUCER, self::FACE];
        }
        // Un retrait ne rend d'argent que dans ce cas (UgcDisputeService::withdraw).
        if ($event instanceof UgcDisputeWithdrawn && (int) $event->dispute->refunded_amount > 0) {
            return [self::PRODUCER];
        }

        return [$event->dispute->type->openedBy() === self::PRODUCER ? self::FACE : self::PRODUCER];
    }

    /** Null si le deal ou sa mission a disparu entre-temps, ou si le destinataire a supprimé son compte. */
    public function for(UgcDisputeOpened|UgcDisputeWithdrawn|UgcDisputeResolved $event, string $recipient): ?UgcDisputeNotice
    {
        $dispute = $event->dispute;
        // Relu : le deal porté par l'événement date d'avant la décision.
        $deal = $dispute->owner()->first();
        if (! $deal instanceof Booking && ! $deal instanceof Candidature) {
            return null;
        }
        if ($deal instanceof Candidature && $deal->mission === null) {
            return null;
        }

        $toFace = $recipient === self::FACE;
        $user = $toFace ? $this->faceUserFor($deal) : $this->producerUserFor($deal);
        if ($user === null) {
            return null;
        }

        [$subject, $text] = match (true) {
            $event instanceof UgcDisputeOpened => $this->opened($dispute, $deal),
            $event instanceof UgcDisputeWithdrawn => $this->withdrawn($dispute, $deal),
            $event instanceof UgcDisputeResolved => $this->resolved($dispute, $deal, $recipient),
        };
        [$reasonTitle, $reason] = match (true) {
            $event instanceof UgcDisputeResolved => ['Motif de l\'administrateur', (string) $dispute->admin_note],
            // Un produit non reçu n'a pas de motif : la première phrase le dit déjà. Celui d'un produit
            // abîmé est montré au Producteur, jamais le message (#314).
            $event instanceof UgcDisputeOpened && $dispute->reason !== null => ['Motif', $dispute->reasonLabel()],
            default => ['', ''],
        };

        return new UgcDisputeNotice(
            userId: $user->id,
            email: trim((string) $user->email),
            recipientName: $toFace ? $this->faceNameFor($deal) : $this->producerNameFor($deal),
            subject: $subject,
            text: $text,
            reasonTitle: $reasonTitle,
            reason: $reason,
            url: $this->pathFor($deal, $toFace),
        );
    }

    /**
     * Vidéo validée retirée au Producteur par la décision qui a clos le deal (#313) : un avis à part
     * de la décision, aux deux parties. Null sans vidéo retirée, ou dans les cas de `for()`.
     */
    public function videoWithdrawn(UgcDisputeResolved $event, string $recipient): ?UgcDisputeNotice
    {
        $deal = $event->dispute->owner()->first();
        if (! $deal instanceof Booking && ! $deal instanceof Candidature) {
            return null;
        }
        if (($deal instanceof Candidature && $deal->mission === null) || ! $deal->shipment?->isClosedByDispute()) {
            return null;
        }
        // Un deal n'est clos qu'une fois par litige : ses vidéos retirées le sont par cette décision.
        $videos = $deal->deliverables()->whereNotNull('withdrawn_at')->get();
        if ($videos->isEmpty()) {
            return null;
        }

        $toFace = $recipient === self::FACE;
        $user = $toFace ? $this->faceUserFor($deal) : $this->producerUserFor($deal);
        if ($user === null) {
            return null;
        }

        [$subject, $text] = $this->withdrawal($deal, $videos, $toFace);

        return new UgcDisputeNotice(
            userId: $user->id,
            email: trim((string) $user->email),
            recipientName: $toFace ? $this->faceNameFor($deal) : $this->producerNameFor($deal),
            subject: $subject,
            text: $text,
            reasonTitle: '',
            reason: '',
            url: $this->pathFor($deal, $toFace),
        );
    }

    /**
     * Titre et texte de l'avis de vidéo retirée, repris tels quels par la bibliothèque du Producteur.
     *
     * @param  Collection<int, Deliverable>  $videos  Les vidéos retirées du deal
     * @return array{0: string, 1: string}
     */
    public function withdrawal(Booking|Candidature $deal, Collection $videos, bool $toFace): array
    {
        $one = $videos->count() === 1;
        $kinds = $videos->map(fn (Deliverable $video): string => $video->kind->afterVideo(UgcPrestation::is($deal)))->join(', ', ' et ');
        // Repris par DeletedNameInNotifications, qui y cherche le nom : même phrase pour un booking et une place.
        $closed = "Le litige sur {$this->product($deal)} a clos le deal.";

        return $toFace
            ? [
                $one ? 'Votre vidéo a été retirée au Producteur' : 'Vos vidéos ont été retirées au Producteur',
                $one
                    ? "{$closed} Votre vidéo {$kinds} a été retirée {$this->toOther($deal, true)}\u{00A0}: il ne peut plus la voir ni la télécharger."
                    : "{$closed} Vos vidéos {$kinds} ont été retirées {$this->toOther($deal, true)}\u{00A0}: il ne peut plus les voir ni les télécharger.",
            ]
            : [
                $one ? 'Vidéo retirée' : 'Vidéos retirées',
                $one
                    ? "{$closed} La vidéo {$kinds} {$this->faceOf($deal)} vous est retirée\u{00A0}: ne l'utilisez plus et supprimez toute copie que vous avez téléchargée."
                    : "{$closed} Les vidéos {$kinds} {$this->faceOf($deal)} vous sont retirées\u{00A0}: ne les utilisez plus et supprimez toute copie que vous avez téléchargée.",
            ];

    }

    /**
     * @return array{0: string, 1: string}
     */
    private function opened(UgcDispute $dispute, Booking|Candidature $deal): array
    {
        $product = $this->product($deal);
        if ($dispute->type === UgcDisputeType::FalseVisitConfirmation) {
            $producer = $this->producerSubjectFor($deal);

            return [
                "{$producer} signale une fausse confirmation de passage",
                "{$producer} conteste votre passage pour {$product}. Un administrateur compare vos photos et va trancher."
                    .$this->whileDeadlineRuns($deal, " Vos délais continuent\u{00A0}: envoyez votre vidéo à temps."),
            ];
        }
        if ($dispute->type === UgcDisputeType::ReceptionContested) {
            $producer = $this->producerSubjectFor($deal);

            return [
                "{$producer} conteste votre réception",
                "{$producer} conteste la réception de {$product}. Un administrateur compare les photos et va trancher."
                    .$this->whileDeadlineRuns($deal, " Vos délais continuent\u{00A0}: envoyez votre vidéo à temps."),
            ];
        }

        $face = $this->faceSubjectFor($deal);
        if ($dispute->type === UgcDisputeType::PrestationNotProvided) {
            return [
                "{$face} signale une prestation non assurée",
                "{$face} signale une prestation non assurée pour {$product}. Un administrateur vérifie avec vous deux, puis tranche.",
            ];
        }
        if ($dispute->type === UgcDisputeType::ProductDamaged) {
            return [
                "{$face} signale un produit abîmé ou différent",
                "{$face} signale un problème sur {$product}. Un administrateur compare ses photos et les vôtres, puis tranche."
                    .($deal->shipment?->tunnel_status === UgcTunnelStatus::Suspended ? '' : ' Ses délais sont arrêtés pendant ce temps.'),
            ];
        }

        return [
            "{$face} signale ne pas avoir reçu le produit",
            "{$face} signale ne pas avoir reçu {$product}. Un administrateur va trancher. "
                ."Gardez votre preuve d'envoi\u{00A0}: il peut vous la demander.",
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function withdrawn(UgcDispute $dispute, Booking|Candidature $deal): array
    {
        $product = $this->product($deal);
        $goneFaceRefund = $dispute->goneFaceRefund($deal);
        if ($goneFaceRefund !== null) {
            $subject = $dispute->type === UgcDisputeType::ReceptionContested
                ? 'Vous avez retiré votre contestation'
                : 'Vous avez retiré votre signalement';

            return [$subject, "{$subject} sur {$product}. ".self::closedWithoutFace($goneFaceRefund)];
        }
        if ($dispute->type === UgcDisputeType::FalseVisitConfirmation) {
            $producer = $this->producerSubjectFor($deal);

            return [
                "{$producer} a retiré son signalement",
                "{$producer} a retiré son signalement sur {$product}. Le litige est fermé et votre passage reste confirmé."
                    .$this->whileDeadlineRuns($deal, ' Vos délais restent les mêmes.'),
            ];
        }
        if ($dispute->type === UgcDisputeType::ReceptionContested) {
            $producer = $this->producerSubjectFor($deal);

            return [
                "{$producer} a retiré sa contestation",
                "{$producer} a retiré sa contestation sur {$product}. Le litige est fermé et la réception reste confirmée."
                    .$this->whileDeadlineRuns($deal, ' Vos délais restent les mêmes.'),
            ];
        }

        $face = $this->faceSubjectFor($deal);
        if (in_array($dispute->type, [UgcDisputeType::ProductDamaged, UgcDisputeType::PrestationNotProvided], true)) {
            $periodOver = $dispute->type === UgcDisputeType::PrestationNotProvided
                && UgcPrestation::terms($deal)?->prestationPeriodIsOver() === true;
            $next = match (true) {
                // Plus de passage possible : le deal est clos 48 h après la période (UgcSuspensionService).
                $periodOver => "Le litige est fermé. La période de validité est terminée sans passage confirmé\u{00A0}: "
                    .$this->willCloseWithoutVisit($deal),
                // Jamais dit au Producteur que la Face est suspendue.
                $deal->shipment?->tunnel_status === UgcTunnelStatus::Suspended => 'Le litige est fermé.',
                default => 'Le litige est fermé et le deal continue.',
            };

            return [
                "{$face} a retiré son signalement",
                "{$face} a retiré son signalement sur {$product}. {$next}",
            ];
        }
        $contest = $this->eligibility->contest($deal);
        $until = $contest['allowed'] ? $this->dateTime($contest['deadline_at']) : null;

        // Seul message de cette réception. La date limite vient avant le produit : un push est coupé.
        return [
            "{$face} a confirmé la réception du produit",
            $until === null
                ? "{$face} a confirmé la réception de {$product}\u{00A0}: le litige est fermé."
                : "{$face} a confirmé la réception. Vérifiez les photos\u{00A0}: vous pouvez contester jusqu'au {$until}. "
                    ."Le litige sur {$product} est fermé.",
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolved(UgcDispute $dispute, Booking|Candidature $deal, string $recipient): array
    {
        $toFace = $recipient === self::FACE;
        $won = ($dispute->outcome === DisputeResolutionOutcome::FavorFace) === $toFace;
        $product = $this->product($deal);
        $subject = $won
            ? 'Un administrateur vous a donné raison'
            : 'Un administrateur a donné raison '.$this->toOther($deal, $toFace);
        $verdict = "{$subject} sur {$product}.";

        if ($deal->shipment?->isClosedByDispute()) {
            $closed = match (true) {
                $deal instanceof Booking => 'Le booking est clos.',
                UgcPrestation::is($deal) => 'La place est close.',
                default => 'Le deal est clos.',
            };

            return [$subject, implode(' ', array_filter([
                $verdict,
                $closed,
                $toFace ? 'Vous n\'avez pas de vidéo à envoyer.' : $this->money($dispute, $deal),
                $toFace ? null : $this->reopenedPlace($dispute),
            ]))];
        }

        // Face au compte supprimé : elle ne reçoit rien (for()), seul le Producteur lit ces mots.
        $goneFaceRefund = $dispute->goneFaceRefund($deal);
        if (! $toFace && $goneFaceRefund !== null) {
            return [$subject, "{$verdict} ".self::closedWithoutFace($goneFaceRefund)];
        }

        if ($this->eligibility->dealEnded($deal)) {
            return [$subject, "{$verdict} Le deal était déjà terminé\u{00A0}: rien ne change."];
        }

        if ($deal->shipment?->tunnel_status === UgcTunnelStatus::Suspended) {
            // Place prestation : le Producteur lit « Délai dépassé » (ProducerCandidatureResource), jamais une suspension.
            if (! $toFace && $deal instanceof Candidature && UgcPrestation::is($deal)) {
                return [$subject, "{$verdict} Le passage reste confirmé. Le délai pour envoyer la vidéo est dépassé."];
            }

            return [$subject, match ($dispute->type) {
                UgcDisputeType::FalseVisitConfirmation => "{$verdict} Le passage reste confirmé. Le deal reste suspendu.",
                UgcDisputeType::ProductDamaged => "{$verdict} Le deal reste suspendu.",
                default => "{$verdict} La réception est confirmée. Le deal reste suspendu.",
            }];
        }

        if ($dispute->type === UgcDisputeType::FalseVisitConfirmation) {
            return [$subject, "{$verdict} Le passage reste confirmé et le deal continue.".($toFace
                ? $this->whileDeadlineRuns($deal, ' Vos délais restent les mêmes.')
                : ' Vous pouvez de nouveau valider la vidéo Avis.')];
        }

        if ($dispute->type === UgcDisputeType::PrestationNotProvided) {
            return [$subject, "{$verdict} ".$this->visitStillPossible($deal, $toFace)];
        }

        if ($dispute->type === UgcDisputeType::ReceptionContested) {
            return [$subject, "{$verdict} La réception est confirmée et le deal continue.".($toFace
                ? $this->whileDeadlineRuns($deal, ' Vos délais restent les mêmes.')
                : ' Vous pouvez de nouveau valider la vidéo Avis.')];
        }

        if ($dispute->type === UgcDisputeType::ProductDamaged) {
            return [$subject, "{$verdict} ".$this->dealResumed($deal, $toFace)];
        }

        return $this->receptionRecorded($subject, $deal, $toFace);
    }

    /** Booking clos par la décision ou le retrait parce que la Face a supprimé son compte, lu par le Producteur. */
    public static function closedWithoutFace(int $credited): string
    {
        return "Le booking est clos\u{00A0}: la Face a supprimé son compte. ".Money::format($credited).' ont été crédités sur votre portefeuille.';
    }

    /**
     * Produit abîmé, raison au Producteur : le deal reprend avec le temps qui restait à la Face (#314).
     */
    private function dealResumed(Booking|Candidature $deal, bool $toFace): string
    {
        $window = $deal->shipment === null ? null : $this->deadlines->chronoWindowFor($deal->shipment);
        if ($window === null) {
            return 'Le deal reprend.';
        }
        $deadline = $this->dateTime($window['deadline']);
        $kind = $window['kind']->label();

        return $toFace
            ? "Le deal reprend avec le temps qui vous restait\u{00A0}: envoyez votre vidéo {$kind} avant le {$deadline}."
            : "Le deal reprend\u{00A0}: {$this->faceSubjectFor($deal)} a jusqu'au {$deadline} pour envoyer sa vidéo {$kind}.";
    }

    /**
     * Prestation non assurée, raison au Producteur (#321) : le deal continue, et la Face peut encore
     * confirmer son passage si la période de validité court toujours. Période finie : la clôture à venir
     * (UgcSuspensionService::closeNoShowPrestation), sans jamais dire au Producteur que la Face est suspendue.
     */
    private function visitStillPossible(Booking|Candidature $deal, bool $toFace): string
    {
        $lastDay = UgcPrestation::terms($deal)?->validity_ends_on;
        if ($lastDay === null) {
            return 'Le deal continue.';
        }
        // Un booking est alors clos par la décision (closedWithoutFace) ; une place, par la règle d'absence.
        if ($deal instanceof Candidature && UgcDealFace::isDeleted($deal)) {
            return "La Face a supprimé son compte\u{00A0}: la place sera libérée "
                .Booking::PRESTATION_NO_SHOW_GRACE_HOURS."\u{00A0}h après la fin de la période de validité.";
        }
        // Même règle que la confirmation de passage : jusqu'au dernier jour, heure du Bénin.
        if (Mission::businessToday() > $lastDay->toDateString()) {
            return "La période de validité est terminée sans passage confirmé\u{00A0}: ".match (true) {
                ! $toFace => $this->willCloseWithoutVisit($deal),
                $deal instanceof Booking => "le booking sera clos et votre accès à l'UGC suspendu ".PrestationRenounceText::suspensionDays().'.',
                default => "la place sera close et votre accès à l'UGC suspendu ".PrestationRenounceText::suspensionDays().'.',
            };
        }
        $until = FrenchText::dayWithYear($lastDay);

        return $toFace
            ? "Le deal continue\u{00A0}: confirmez votre passage au plus tard le {$until}, dernier jour de la période de validité."
            : "Le deal continue\u{00A0}: {$this->faceSubjectFor($deal)} peut confirmer son passage jusqu'au {$until}.";
    }

    /**
     * Période finie sans passage, dit au Producteur : la clôture à venir et ce qu'elle lui rend, sans jamais dire
     * que la Face est suspendue. Mission prestation seule : il n'a rien payé pour cette place.
     */
    private function willCloseWithoutVisit(Booking|Candidature $deal): string
    {
        return match (true) {
            $deal instanceof Booking => 'le booking sera clos et vous serez remboursé de tout ce que vous avez payé.',
            $this->amounts->isPaidFormula($deal) => 'la place sera close et vous serez remboursé de tout ce que vous avez payé pour elle.',
            default => 'la place sera close.',
        };
    }

    /** La phrase sur les délais de la Face, seulement tant qu'elle a une vidéo à envoyer à temps. */
    private function whileDeadlineRuns(Booking|Candidature $deal, string $sentence): string
    {
        $window = $deal->shipment === null ? null : $this->deadlines->chronoWindowFor($deal->shipment);

        return $window !== null && $window['deadline']->isFuture() ? $sentence : '';
    }

    /**
     * Produit déclaré non reçu, raison au Producteur : la réception est enregistrée et le délai
     * de l'Unboxing part de là.
     *
     * @return array{0: string, 1: string}
     */
    private function receptionRecorded(string $subject, Booking|Candidature $deal, bool $toFace): array
    {
        $shipment = $deal->shipment;
        $deadline = $shipment === null ? null : $this->dateTime($this->deadlines->unboxingDeadlineFor($shipment));
        $recorded = "enregistré la réception de {$this->product($deal)}.";

        if ($toFace) {
            return [
                'Un administrateur a enregistré la réception du produit',
                "Un administrateur a {$recorded}".($deadline === null ? '' : " Envoyez votre vidéo Unboxing avant le {$deadline}."),
            ];
        }

        return [
            $subject,
            "{$subject} et a {$recorded}".($deadline === null ? '' : " {$this->faceSubjectFor($deal)} a jusqu'au {$deadline} pour envoyer sa vidéo Unboxing."),
        ];
    }

    /** Ce que la clôture a rendu au Producteur, aux montants de son écran. */
    private function money(UgcDispute $dispute, Booking|Candidature $deal): string
    {
        $balance = $this->amounts->closingBalance($deal, $dispute);
        if ($balance === null) {
            return '';
        }
        if ($balance['paid'] === null) {
            $kept = $deal instanceof Candidature ? $deal->mission?->keptCommissionReason() : null;

            return match (true) {
                ! UgcPrestation::is($deal) => 'La commission de la mission couvre toutes les places, elle n\'est donc pas rendue.',
                $dispute->type->closesInFavorOfFace() => "WeAct garde la commission de publication\u{00A0}: la prestation n'a pas été assurée.",
                $kept !== null => "WeAct garde la commission de publication\u{00A0}: {$kept}.",
                // Rendue par le contrôle horaire de #339, une fois toutes les places closes.
                default => 'La commission de publication vous sera rendue si aucune Face n\'est venue sur cette mission.',
            };
        }

        $isPaid = $this->amounts->isPaidFormula($deal);
        $now = match (true) {
            $balance['refunded'] <= 0 => '',
            $isPaid => Money::format($balance['refunded']).' ont été crédités sur votre portefeuille.',
            default => 'Votre commission de '.Money::format($balance['refunded']).' a été créditée sur votre portefeuille.',
        };
        // Les deux à la fois : séquestre rendu par la suspension de la Face, commission par la décision.
        $before = match (true) {
            $balance['already_refunded'] <= 0 => '',
            $isPaid => 'Les '.Money::format($balance['already_refunded']).' vous avaient déjà été rendus.',
            default => 'Votre commission de '.Money::format($balance['already_refunded']).' vous avait déjà été rendue.',
        };
        $kept = match (true) {
            (int) $balance['kept'] === 0 => '',
            $isPaid => 'WeAct garde '.Money::format($balance['kept']).' sur les '.Money::format($balance['paid']).' payés.',
            // Produit seul : le Producteur n'a payé que la commission.
            default => 'La commission de '.Money::format($balance['kept']).' n\'est pas rendue.',
        };

        return implode(' ', array_filter([$now, $before, $kept]));
    }

    /** Place de mission rouverte par la décision : l'ancienne notification de place libérée n'est plus envoyée. */
    private function reopenedPlace(UgcDispute $dispute): ?string
    {
        $reopenedUntil = $dispute->place_reopened_until;

        return $reopenedUntil === null ? null : "La place est rouverte aux candidatures jusqu'au ".FrenchText::dayWithYear($reopenedUntil).'.';
    }

    private function dateTime(?CarbonInterface $date): ?string
    {
        if ($date === null) {
            return null;
        }
        $local = $date->copy()->setTimezone((string) config('app.business_timezone'));

        return FrenchText::dayWithYear($local).' à '.$local->format('H:i');
    }

    private function product(Booking|Candidature $deal): string
    {
        $name = $this->productNameFor($deal);

        return match (true) {
            $name !== '' => "« {$name} »",
            UgcPrestation::is($deal) => 'votre prestation',
            default => 'votre produit',
        };
    }

    /** « à Aïcha Dossou » ; sans nom connu, « au Producteur » ou « à la Face ». */
    private function toOther(Booking|Candidature $deal, bool $toFace): string
    {
        $name = $toFace ? $this->producerNameFor($deal) : $this->faceNameFor($deal);

        return match (true) {
            $name !== '' => "à {$name}",
            $toFace => 'au Producteur',
            default => 'à la Face',
        };
    }

    /** « d'Aïcha Dossou », « de Kofi » ; sans nom connu, « de la Face ». */
    private function faceOf(Booking|Candidature $deal): string
    {
        $name = $this->faceNameFor($deal);
        if ($name === '') {
            return 'de la Face';
        }

        return FrenchText::of($name);
    }

    private function pathFor(Booking|Candidature $deal, bool $toFace): string
    {
        $base = rtrim((string) config('app.frontend_url'), '/');
        $url = $toFace ? $this->faceDealUrlFor($deal) : $this->producerDealUrlFor($deal);

        // Une mission porte plusieurs candidatures : l'ancre désigne celle du litige.
        $anchor = $deal instanceof Candidature ? self::DISPUTE_ANCHOR.'-'.$deal->uuid : self::DISPUTE_ANCHOR;

        return substr($url, strlen($base)).$anchor;
    }
}
