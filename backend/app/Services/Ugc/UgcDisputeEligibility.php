<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\DisputeResolutionOutcome;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\UgcDispute;
use App\Support\UgcPrestation;
use Carbon\CarbonInterface;

/**
 * Peut-on ouvrir un litige UGC sur ce deal, jusqu'à ou à partir de quand, et sinon pourquoi.
 * Source unique de la règle : UgcDisputeService::open et les ressources la lisent ici.
 *
 * Lit seulement les relations `shipment` et `ugcDisputes` du deal : à l'appelant de les
 * charger (fraîches, sous verrou, pour une écriture ; préchargées pour une liste).
 *
 * Les gardes d'UgcShipmentService et d'UgcDeliverableService ne conviennent pas ici : elles
 * exigent un séquestre bloqué, faux dès que la Face est suspendue, alors que la réception
 * reste contestable.
 */
class UgcDisputeEligibility
{
    public const WINDOW_EXPIRED = 'window_expired';

    public const RECORDED_BY_ADMIN = 'recorded_by_admin';

    public const ALREADY_USED = 'already_used';

    public const DEAL_ENDED = 'deal_ended';

    public const NOT_RECEIVED_YET = 'not_received_yet';

    public const TOO_EARLY = 'too_early';

    public const ALREADY_RECEIVED = 'already_received';

    /** Booking prestation (#319, #320) : aucun produit, donc rien à signaler abîmé ni de réception à contester. */
    public const NO_PRODUCT = 'no_product';

    /** Litige d'une prestation (#321) demandé sur un produit, ou sur une place de mission. */
    public const NOT_A_PRESTATION = 'not_a_prestation';

    /** Fausse confirmation (#321) : la Face n'a pas encore confirmé son passage. */
    public const NOT_VISITED_YET = 'not_visited_yet';

    /** Prestation non assurée (#321) : la Face a déjà confirmé son passage. */
    public const VISIT_CONFIRMED = 'visit_confirmed';

    /** Un autre litige du deal est ouvert : un seul à la fois, quel que soit le type. */
    public const OTHER_DISPUTE_OPEN = 'ugc_dispute_already_open';

    public const OTHER_DISPUTE_OPEN_MESSAGE = 'Un litige est déjà ouvert sur ce deal. Vous pourrez en ouvrir un autre une fois qu\'il sera tranché ou retiré.';

    /**
     * Contestation de la réception par le Producteur.
     *
     * @return array{allowed: bool, deadline_at: CarbonInterface|null, blocked_reason: string|null}
     */
    public function contest(Booking|Candidature $deal): array
    {
        $deadline = $this->windowAfterReception($deal, (int) config('ugc.reception_contest_hours', 72), UgcDisputeType::ReceptionContested);

        $blocked = match (true) {
            UgcPrestation::is($deal) => self::NO_PRODUCT,
            $this->disputeOfType($deal, UgcDisputeType::ReceptionContested) !== null => self::ALREADY_USED,
            $this->receptionRecordedByAdmin($deal) => self::RECORDED_BY_ADMIN,
            $this->dealEnded($deal) => self::DEAL_ENDED,
            $deadline === null => self::NOT_RECEIVED_YET,
            now()->greaterThan($deadline) => self::WINDOW_EXPIRED,
            $this->hasOpenDispute($deal) => self::OTHER_DISPUTE_OPEN,
            default => null,
        };

        return ['allowed' => $blocked === null, 'deadline_at' => $deadline, 'blocked_reason' => $blocked];
    }

    /**
     * Signalement d'un produit non reçu par la Face.
     *
     * @return array{allowed: bool, available_at: CarbonInterface|null, blocked_reason: string|null}
     */
    public function report(Booking|Candidature $deal): array
    {
        $shipment = $deal->shipment;
        // Rien d'expédié (booking prestation, #319) : rien à signaler comme non reçu.
        $availableAt = $shipment?->shipped_at?->copy()->addDays((int) config('ugc.not_received_report_days', 7));

        $blocked = match (true) {
            $this->disputeOfType($deal, UgcDisputeType::ProductNotReceived) !== null => self::ALREADY_USED,
            $this->dealEnded($deal) || $shipment === null || $availableAt === null => self::DEAL_ENDED,
            $shipment->tunnel_status !== UgcTunnelStatus::Shipped => self::ALREADY_RECEIVED,
            now()->lessThan($availableAt) => self::TOO_EARLY,
            $this->hasOpenDispute($deal) => self::OTHER_DISPUTE_OPEN,
            default => null,
        };

        return ['allowed' => $blocked === null, 'available_at' => $availableAt, 'blocked_reason' => $blocked];
    }

    /**
     * Signalement d'un produit abîmé ou différent par la Face (#314), sous 72 h après la réception.
     * Jamais sur une prestation (#319) : il n'y a pas de produit.
     *
     * @return array{allowed: bool, deadline_at: CarbonInterface|null, blocked_reason: string|null}
     */
    public function damage(Booking|Candidature $deal): array
    {
        $deadline = $this->windowAfterReception($deal, (int) config('ugc.damage_report_hours', 72), UgcDisputeType::ProductDamaged);

        $blocked = match (true) {
            UgcPrestation::is($deal) => self::NO_PRODUCT,
            $this->disputeOfType($deal, UgcDisputeType::ProductDamaged) !== null => self::ALREADY_USED,
            $this->dealEnded($deal) => self::DEAL_ENDED,
            $deadline === null => self::NOT_RECEIVED_YET,
            now()->greaterThan($deadline) => self::WINDOW_EXPIRED,
            $this->hasOpenDispute($deal) => self::OTHER_DISPUTE_OPEN,
            default => null,
        };

        return ['allowed' => $blocked === null, 'deadline_at' => $deadline, 'blocked_reason' => $blocked];
    }

    /**
     * Fausse confirmation de passage, signalée par le Producteur d'un booking prestation (#321), sous
     * 72 h après la confirmation de passage.
     *
     * @return array{allowed: bool, deadline_at: CarbonInterface|null, blocked_reason: string|null}
     */
    public function falseVisit(Booking|Candidature $deal): array
    {
        $deadline = $this->windowAfterReception($deal, (int) config('ugc.false_visit_report_hours', 72), UgcDisputeType::FalseVisitConfirmation);

        $blocked = match (true) {
            ! $this->isPrestation($deal) => self::NOT_A_PRESTATION,
            $this->disputeOfType($deal, UgcDisputeType::FalseVisitConfirmation) !== null => self::ALREADY_USED,
            $this->dealEnded($deal) => self::DEAL_ENDED,
            $deadline === null => self::NOT_VISITED_YET,
            now()->greaterThan($deadline) => self::WINDOW_EXPIRED,
            $this->hasOpenDispute($deal) => self::OTHER_DISPUTE_OPEN,
            default => null,
        };

        return ['allowed' => $blocked === null, 'deadline_at' => $deadline, 'blocked_reason' => $blocked];
    }

    /**
     * Prestation non assurée, signalée par la Face d'un booking prestation (#321) : à tout moment, tant
     * qu'elle n'a pas confirmé son passage, jusqu'à 48 h après la fin de la période de validité (décision
     * du PO du 2026-12-19). `deadline_at` : cet instant, exclu, le même que la clôture automatique
     * (UgcSuspensionService::closeNoShowPrestation). La confirmation de passage, elle, s'arrête avec la période.
     *
     * @return array{allowed: bool, deadline_at: CarbonInterface|null, blocked_reason: string|null}
     */
    public function notProvided(Booking|Candidature $deal): array
    {
        $deadline = $deal instanceof Booking ? $deal->noShowClosesAt() : null;

        $blocked = match (true) {
            ! $this->isPrestation($deal) => self::NOT_A_PRESTATION,
            $this->disputeOfType($deal, UgcDisputeType::PrestationNotProvided) !== null => self::ALREADY_USED,
            $this->dealEnded($deal) || $deal->shipment === null => self::DEAL_ENDED,
            $deal->shipment->recu_le !== null => self::VISIT_CONFIRMED,
            $deadline !== null && now()->greaterThanOrEqualTo($deadline) => self::WINDOW_EXPIRED,
            $this->hasOpenDispute($deal) => self::OTHER_DISPUTE_OPEN,
            default => null,
        };

        return ['allowed' => $blocked === null, 'deadline_at' => $deadline, 'blocked_reason' => $blocked];
    }

    /** Réception enregistrée par décision de l'admin : un fait dérivé, aucune colonne ne le marque. */
    public function receptionRecordedByAdmin(Booking|Candidature $deal): bool
    {
        return $this->disputeOfType($deal, UgcDisputeType::ProductNotReceived)?->outcome
            === DisputeResolutionOutcome::FavorProducer;
    }

    /** Deal terminé, annulé, ou tunnel achevé ou clos par litige : plus rien à contester ni à clore. */
    public function dealEnded(Booking|Candidature $deal): bool
    {
        $active = $deal instanceof Booking
            ? $deal->status === BookingStatus::Accepted
            : in_array($deal->status, [CandidatureStatus::Confirmed, CandidatureStatus::InProgress], true);

        return ! $active || in_array(
            $deal->shipment?->tunnel_status,
            [UgcTunnelStatus::Completed, UgcTunnelStatus::ClosedByDispute],
            true,
        );
    }

    /**
     * Un litige ouvert sur le deal. Appelé après le contrôle « déjà utilisé » du même type : il ne
     * désigne donc qu'un autre type. Placé en dernier, pour qu'un délai passé ou un deal terminé
     * ne soit jamais mis sur le compte du litige ouvert.
     */
    private function hasOpenDispute(Booking|Candidature $deal): bool
    {
        return $deal->ugcDisputes->contains(fn (UgcDispute $dispute): bool => $dispute->status === UgcDisputeStatus::Open);
    }

    /**
     * Échéance d'un délai compté depuis la réception (ou le passage), repoussée du temps pendant lequel un
     * AUTRE litige du deal était ouvert : on n'en ouvre qu'un à la fois, ce temps-là ne doit pas être perdu.
     * Un litige encore ouvert compte jusqu'à maintenant ; ouvert après l'échéance, déjà repoussée par les
     * précédents, il ne rouvre rien.
     */
    private function windowAfterReception(Booking|Candidature $deal, int $hours, UgcDisputeType $type): ?CarbonInterface
    {
        $start = $deal->shipment?->recu_le;
        if ($start === null) {
            return null;
        }

        $deadline = $start->copy()->addHours($hours);
        $countedUntil = $start;
        $others = $deal->ugcDisputes
            ->filter(fn (UgcDispute $dispute): bool => $dispute->type !== $type)
            ->sortBy(fn (UgcDispute $dispute): int => $dispute->opened_at->getTimestamp());

        foreach ($others as $other) {
            $from = $other->opened_at->greaterThan($countedUntil) ? $other->opened_at : $countedUntil;
            $until = $other->withdrawn_at ?? $other->resolved_at ?? now();
            if ($from->greaterThan($deadline) || $until->lessThanOrEqualTo($from)) {
                continue;
            }
            $deadline = $deadline->addSeconds($until->getTimestamp() - $from->getTimestamp());
            $countedUntil = $until;
        }

        return $deadline;
    }

    /** Litiges propres à une prestation : ouverts au booking seulement, #340 les ouvre aux places de mission. */
    private function isPrestation(Booking|Candidature $deal): bool
    {
        return $deal instanceof Booking && $deal->isPrestation();
    }

    private function disputeOfType(Booking|Candidature $deal, UgcDisputeType $type): ?UgcDispute
    {
        return $deal->ugcDisputes->first(fn (UgcDispute $dispute): bool => $dispute->type === $type);
    }
}
