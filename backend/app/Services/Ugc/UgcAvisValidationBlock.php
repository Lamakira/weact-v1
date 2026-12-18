<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\DeliverableKind;
use App\Enums\EscrowStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\UgcDispute;
use App\Support\Money;

/**
 * Valider l'avis verse le séquestre à la Face et termine le deal : impossible tant que le
 * Producteur conteste la réception ou le passage (fausse confirmation, #321), l'admin ne pourrait
 * plus rendre cet argent.
 *
 * Source unique de la règle et de son explication : UgcDeliverableService::validate refuse
 * avec elle (relations lues sous le verrou de l'envoi), l'inbox de validation l'affiche.
 * Un « produit non reçu » ouvert ne coexiste jamais avec un avis : l'envoi n'est pas reçu.
 *
 * Lit `owner.ugcDisputes`, et pour l'explication le séquestre et la Face du deal.
 */
class UgcAvisValidationBlock
{
    public function __construct(
        private readonly UgcDisputeAmounts $amounts,
    ) {}

    /**
     * @return array{reason: string, title: string, message: string}|null
     */
    public function for(Deliverable $deliverable): ?array
    {
        $deal = $deliverable->owner;

        if ($deliverable->kind !== DeliverableKind::Avis
            || (! $deal instanceof Booking && ! $deal instanceof Candidature)) {
            return null;
        }
        $contest = $this->openContest($deal);
        if ($contest === null) {
            return null;
        }

        return [
            'reason' => $contest->type->value,
            'title' => 'Validation en attente du litige',
            'message' => $this->consequence($deal)
                .' Attendez la décision de l\'administrateur, ou retirez votre '
                .($contest->type === UgcDisputeType::ReceptionContested ? 'contestation.' : 'signalement.'),
        ];
    }

    /** Contestation ouverte par le Producteur : de la réception, ou du passage d'une prestation. */
    private function openContest(Booking|Candidature $deal): ?UgcDispute
    {
        return $deal->ugcDisputes->first(
            fn (UgcDispute $dispute): bool => in_array($dispute->type, [UgcDisputeType::ReceptionContested, UgcDisputeType::FalseVisitConfirmation], true)
                && $dispute->status === UgcDisputeStatus::Open,
        );
    }

    /** Séquestre absent (produit seul) ou déjà rendu (suspension) : valider ne verse rien. */
    private function consequence(Booking|Candidature $deal): string
    {
        $escrow = $this->amounts->escrow($deal);

        if ($escrow === null || $escrow['status'] !== EscrowStatus::Locked) {
            return 'Valider cette vidéo terminerait le deal.';
        }

        $firstName = data_get($deal, $deal instanceof Booking ? 'face.userable.prenom' : 'face.prenom') ?: 'la Face';

        return sprintf('Valider cette vidéo verserait %s à %s.', Money::format($escrow['amount']), $firstName);
    }
}
