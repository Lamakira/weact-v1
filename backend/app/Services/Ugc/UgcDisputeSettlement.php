<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\BookingStatus;
use App\Enums\DeliverableValidationStatus;
use App\Enums\EscrowStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Exceptions\UgcDisputeSettlementRefused;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\ImageContract;
use App\Models\UgcDispute;
use App\Services\EscrowService;
use App\Services\MissionPaymentService;
use App\Services\WalletService;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Clôture d'un deal par un litige : ce qui revient au Producteur (`plan`), la place de mission qui
 * se rouvre (`placeOpenUntil`), puis les effets eux-mêmes (`close`). L'écran de l'admin et la
 * décision lisent les mêmes fonctions : ce qui est annoncé et ce qui est fait ont une seule source.
 *
 * Cinq litiges closent un deal : la réception contestée et la fausse confirmation de passage (#321)
 * quand le Producteur a raison, le produit non reçu ou abîmé (#314) et la prestation non assurée
 * (#321) quand la Face a raison. Même règlement, sauf la commission d'un booking, dans les deux
 * formules : rendue dans le premier cas (décision du PO du 2026-12-19 pour un booking payant), gardée
 * dans le second (faute du Producteur). Voir UgcDisputeType::closesInFavorOfFace. Une mission garde la
 * sienne dans tous les cas.
 *
 * @phpstan-type Plan array{case: self::*, refund: int}
 */
class UgcDisputeSettlement
{
    /** Le deal est déjà terminé : la décision s'enregistre, rien d'autre ne change. */
    public const DEAL_ENDED = 'deal_ended';

    /** L'argent dû est là : il est rendu par la décision. */
    public const DUE = 'due';

    /**
     * Produit seul, rien à rendre : la commission d'une mission couvre toutes les places, celle
     * d'un booking n'est pas rendue pour un produit non reçu.
     */
    public const NOTHING_DUE = 'nothing_due';

    /** L'argent dû a déjà été rendu (Face suspendue entre-temps) : 0 F, le deal est clos. */
    public const ALREADY_RETURNED = 'already_returned';

    /** Ni bloqué, ni déjà rendu : anomalie, la décision est refusée plutôt que close à 0 F. */
    public const MONEY_MISSING = 'money_missing';

    public function __construct(
        private readonly UgcDisputeAmounts $amounts,
        private readonly UgcDisputeEligibility $eligibility,
        private readonly EscrowService $escrow,
        private readonly UgcRefundService $refunds,
        private readonly MissionPaymentService $missions,
        private readonly WalletService $wallet,
    ) {}

    /**
     * Lit `shipment` et `escrowTransaction` d'un booking, `shipment`, `mission` et `paymentEntry`
     * d'une candidature (fraîches et sous verrou pour décider).
     *
     * @return Plan
     */
    public function plan(Booking|Candidature $deal, UgcDisputeType $type): array
    {
        if ($this->eligibility->dealEnded($deal)) {
            return ['case' => self::DEAL_ENDED, 'refund' => 0];
        }
        if ($this->amounts->returned($deal) > 0 && ! $this->commissionStillDue($deal, $type)) {
            return ['case' => self::ALREADY_RETURNED, 'refund' => 0];
        }

        $refund = $deal instanceof Booking ? $this->bookingRefund($deal, $type) : $this->placeRefund($deal);

        return [
            'case' => match ($refund) {
                null => self::MONEY_MISSING,
                0 => self::NOTHING_DUE,
                default => self::DUE,
            },
            'refund' => (int) $refund,
        ];
    }

    /**
     * Jusqu'à quand les Faces pourront postuler à la place que la clôture va libérer, ou null si
     * elle ne se rouvre pas.
     */
    public function placeOpenUntil(Candidature $deal): ?CarbonInterface
    {
        return $deal->mission?->freePlaceOpenUntil(leaving: 1);
    }

    /**
     * Rend l'argent dû et clôt le deal. Sous les verrous Shipment, UgcDispute, deal, mission et
     * séquestre de l'appelant, dans sa transaction : toute exception annule l'ensemble.
     *
     * Renvoie ce que la décision a réellement fait, à enregistrer sur le litige.
     *
     * @return array{refunded_amount: int, place_reopened_until: CarbonInterface|null}
     *
     * @throws UgcDisputeSettlementRefused si la clôture ne peut pas faire ce qui est annoncé
     */
    public function close(Booking|Candidature $deal, UgcDispute $dispute): array
    {
        $plan = $this->plan($deal, $dispute->type);
        if (in_array($plan['case'], [self::DEAL_ENDED, self::MONEY_MISSING], true)) {
            throw new UgcDisputeSettlementRefused("Clôture par litige impossible ({$dispute->owner_type} {$deal->id}, {$plan['case']}).");
        }

        $due = $plan['case'] === self::DUE;
        $credited = $deal instanceof Booking
            ? $this->closeBooking($deal, $dispute, $due)
            : $this->closePlace($deal, $dispute, $due);
        if ($credited !== $plan['refund']) {
            throw new UgcDisputeSettlementRefused("Litige UGC {$dispute->id} : {$plan['refund']} F annoncés, {$credited} F crédités.");
        }

        $deal->shipment?->update(['tunnel_status' => UgcTunnelStatus::ClosedByDispute]);
        $this->withdrawValidatedVideos($deal);

        return [
            'refunded_amount' => $credited,
            // Relue une fois la Face partie : la place telle qu'elle est, pas telle qu'annoncée.
            'place_reopened_until' => $deal instanceof Candidature ? $deal->mission?->freePlaceOpenUntil() : null,
        ];
    }

    /**
     * Vidéos validées du deal qui seront retirées au Producteur si la décision le clôt, dans
     * l'ordre du tunnel. Lit la relation `deliverables` du deal.
     *
     * @return Collection<int, Deliverable>
     */
    public function videosToWithdraw(Booking|Candidature $deal): Collection
    {
        return $deal->deliverables
            ->filter(fn (Deliverable $video): bool => $video->validation_status === DeliverableValidationStatus::Validated
                && $video->withdrawn_at === null)
            ->values();
    }

    /**
     * Décision 3 du 2026-12-17 : un litige qui clôt le deal retire au Producteur toute vidéo déjà
     * validée. Une marque seulement : le fichier reste, l'admin le garde.
     */
    private function withdrawValidatedVideos(Booking|Candidature $deal): void
    {
        $deal->deliverables()
            ->where('validation_status', DeliverableValidationStatus::Validated)
            ->whereNull('withdrawn_at')
            ->update(['withdrawn_at' => now()]);
        $deal->unsetRelation('deliverables');
    }

    /**
     * Statut posé directement, sans l'annulation (90 %, malus) ni ses événements : annulé par la
     * Face quand sa réception est refusée, par le Producteur quand son produit n'est pas arrivé.
     * `cancellation_reason` et `settlement_due_at` restent null : personne n'a annulé.
     *
     * @return int Montant réellement crédité.
     */
    private function closeBooking(Booking $deal, UgcDispute $dispute, bool $due): int
    {
        $credited = match (true) {
            ! $due => 0,
            ! $this->amounts->isPaidFormula($deal) => $this->refunds->settleDisputeOnProductOnlyBooking($deal, $dispute->id),
            ! $dispute->type->closesInFavorOfFace() => $this->refunds->settleDisputeOnPaidBooking($deal, $dispute->id),
            $this->escrow->refundUgcDisputeToProducer($deal, $this->wallet, $dispute->id) => (int) $deal->montant_face_recoit,
            default => 0,
        };

        $deal->update(['status' => $dispute->type->closesInFavorOfFace()
            ? BookingStatus::CancelledByProducer
            : BookingStatus::CancelledByFace]);
        // Le service d'argent écrit sur sa propre instance : ne pas laisser l'ancienne aux listeners.
        $deal->unsetRelation('escrowTransaction');
        ImageContract::voidForBooking($deal->id);

        return $credited;
    }

    /**
     * Même dénouement qu'une place libérée (séquestre rendu, candidature annulée, autorisation
     * d'image, mission rouverte), sans ses notifications. Il sort en silence quand il ne peut pas
     * créditer (Producteur introuvable) : le séquestre est relu, il dit seul si l'argent est rendu.
     *
     * @return int Montant réellement crédité.
     */
    private function closePlace(Candidature $deal, UgcDispute $dispute, bool $due): int
    {
        if (! $this->missions->unwindUgcCandidatureSlot($deal, 'ugc_dispute', $dispute->id)) {
            throw new UgcDisputeSettlementRefused("Litige UGC {$dispute->id} : la place (candidature {$deal->id}) n'a pas été libérée.");
        }

        // Le dénouement écrit sur ses propres instances : candidature, mission et séquestre sont relus.
        $deal->refresh();

        return $due ? $this->amounts->returned($deal) : 0;
    }

    /** La commission d'un booking a-t-elle été payée ? Sans elle, il n'y a rien à rendre. */
    public function commissionCollected(Booking $deal): bool
    {
        return $deal->commission_paid_at !== null && (int) $deal->commission_ugc > 0;
    }

    /**
     * Booking payant gagné par le Producteur : la commission lui revient, même si la suspension de la
     * Face a déjà rendu le séquestre. Faux une fois la commission rendue.
     */
    private function commissionStillDue(Booking|Candidature $deal, UgcDisputeType $type): bool
    {
        return $deal instanceof Booking
            && ! $type->closesInFavorOfFace()
            && $this->amounts->isPaidFormula($deal)
            && $deal->commission_refunded_at === null;
    }

    /**
     * Payant : part de la Face bloquée, au montant du booking, plus la commission quand le Producteur a
     * raison (elle seule si la part de la Face est déjà rendue). Produit seul : commission encaissée, ou
     * 0 quand la Face a raison (produit non reçu ou abîmé : WeAct la garde). Null : introuvable.
     */
    private function bookingRefund(Booking $deal, UgcDisputeType $type): ?int
    {
        if (! $this->amounts->isPaidFormula($deal)) {
            if ($type->closesInFavorOfFace()) {
                return 0;
            }

            $collected = $this->commissionCollected($deal) && (int) $deal->montant_face_recoit === 0;

            return $collected ? $this->positive((int) $deal->montant_total_producteur) : null;
        }

        $escrow = $this->amounts->escrow($deal);
        if ($escrow === null || $escrow['amount'] !== (int) $deal->montant_face_recoit) {
            return null;
        }
        $commissionDue = $this->commissionStillDue($deal, $type);
        if ($commissionDue && ! $this->commissionCollected($deal)) {
            return null;
        }

        return match (true) {
            $escrow['status'] === EscrowStatus::Locked => $this->positive($escrow['amount'] + ($commissionDue ? (int) $deal->commission_ugc : 0)),
            $escrow['status'] === EscrowStatus::Refunded && $commissionDue => (int) $deal->commission_ugc,
            default => null,
        };
    }

    /**
     * Payant : séquestre bloqué de cette place, propre à elle (pas le paiement d'une mission cash)
     * et au plus égal à la rémunération. Produit seul : 0, sans aucun séquestre. Null : introuvable.
     */
    private function placeRefund(Candidature $deal): ?int
    {
        $escrow = $this->amounts->escrow($deal);
        if (! $this->amounts->isPaidFormula($deal)) {
            return $escrow === null ? 0 : null;
        }

        return $escrow !== null
            && $escrow['status'] === EscrowStatus::Locked
            && $deal->paymentEntry?->mission_payment_id === null
            && $escrow['amount'] <= (int) $deal->mission?->montant_remuneration
                ? $this->positive($escrow['amount'])
                : null;
    }

    private function positive(int $amount): ?int
    {
        return $amount > 0 ? $amount : null;
    }
}
