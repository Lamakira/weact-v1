<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\DisputeResolutionOutcome;
use App\Enums\UgcDisputeReason;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcRefundReason;
use App\Events\UgcDisputeOpened;
use App\Events\UgcDisputeResolved;
use App\Events\UgcDisputeWithdrawn;
use App\Exceptions\UgcDisputeSettlementRefused;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\ImageContract;
use App\Models\ProductPhoto;
use App\Models\Shipment;
use App\Models\UgcDispute;
use App\Models\User;
use App\Services\ProductPhotoService;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Seul endroit qui ouvre, retire ou tranche un litige UGC.
 *
 * Verrous : Shipment, puis UgcDispute, puis le deal, puis sa mission, puis son séquestre. Le
 * verrou du Shipment est le point de sérialisation du deal (validation de l'avis, réception,
 * suspension, litige) et toujours la première requête de la transaction : les lectures suivantes sont fraîches.
 * Événements dispatchés après le commit : un listener en échec est journalisé, il n'annule rien.
 */
class UgcDisputeService
{
    public function __construct(
        private readonly UgcDisputeEligibility $eligibility,
        private readonly UgcDisputeOptions $options,
        private readonly UgcDisputeSettlement $settlement,
        private readonly ProductPhotoService $photos,
        private readonly UgcRefundService $refunds,
    ) {}

    /**
     * Ouvre un litige. L'issue vaut `opened`, ou le motif de blocage d'UgcDisputeEligibility.
     * L'appelant a déjà vérifié que l'auteur est la bonne partie du deal (policy).
     *
     * Produit abîmé (#314) : les photos sont jointes au litige et les délais de la Face s'arrêtent,
     * dans la même transaction.
     *
     * @param  list<UploadedFile>  $photos  Photos jointes au litige (produit abîmé seulement)
     * @return array{outcome: string, dispute: UgcDispute|null}
     */
    public function open(
        Booking|Candidature $owner,
        UgcDisputeType $type,
        User $author,
        ?UgcDisputeReason $reason,
        string $message,
        array $photos = [],
    ): array {
        try {
            $result = DB::transaction(function () use ($owner, $type, $author, $reason, $message, $photos): array {
                $shipment = $this->lockShipment($owner::class, (int) $owner->id);
                /** @var Booking|Candidature $deal */
                $deal = $owner->newQuery()->lockForUpdate()->findOrFail($owner->id);
                $deal->setRelation('shipment', $shipment);

                $check = match ($type) {
                    UgcDisputeType::ReceptionContested => $this->eligibility->contest($deal),
                    UgcDisputeType::ProductNotReceived => $this->eligibility->report($deal),
                    UgcDisputeType::ProductDamaged => $this->eligibility->damage($deal),
                    UgcDisputeType::FalseVisitConfirmation => $this->eligibility->falseVisit($deal),
                    UgcDisputeType::PrestationNotProvided => $this->eligibility->notProvided($deal),
                };
                if ($check['blocked_reason'] !== null) {
                    return ['outcome' => $check['blocked_reason'], 'dispute' => null];
                }

                $dispute = $deal->ugcDisputes()->create([
                    'type' => $type,
                    'opened_by_user_id' => $author->id,
                    'reason' => $reason,
                    'message' => $message,
                    'status' => UgcDisputeStatus::Open,
                    'opened_at' => now(),
                ]);

                if ($type === UgcDisputeType::ProductDamaged) {
                    $this->photos->attach($dispute, $photos, (string) config('ugc.storage_disk', 'local'), ProductPhoto::KIND_DAMAGE);
                }
                if ($type->pausesDeadlines()) {
                    $shipment?->pauseDeadlines();
                }

                return ['outcome' => 'opened', 'dispute' => $dispute];
            });
        } catch (UniqueConstraintViolationException) {
            // Filet de ugc_disputes_owner_type_unique : même réponse que le contrôle sous verrou.
            return ['outcome' => UgcDisputeEligibility::ALREADY_USED, 'dispute' => null];
        }

        if ($result['dispute'] !== null) {
            $this->announce(new UgcDisputeOpened($result['dispute']));
        }

        return $result;
    }

    /**
     * Retire définitivement une contestation de la réception, un signalement de produit abîmé ou un
     * litige de prestation (#321) ; les délais arrêtés par un produit abîmé repartent du temps qui restait. Issues : `withdrawn` ;
     * `already_closed` (tranchée ou retirée entre-temps : le litige renvoyé porte son état) ;
     * `unavailable` (pas l'auteur, ou type sans retrait manuel).
     *
     * Booking d'une Face au compte supprimé : le retrait le clôt, comme une décision qui laisse continuer.
     *
     * @return array{outcome: string, dispute: UgcDispute}
     */
    public function withdraw(UgcDispute $dispute, User $author): array
    {
        $result = DB::transaction(function () use ($dispute, $author): array {
            $shipment = $this->lockShipment($dispute->owner_type, $dispute->owner_id);
            $locked = UgcDispute::query()->lockForUpdate()->findOrFail($dispute->id);

            if (! $locked->canBeWithdrawnBy($author)) {
                return ['outcome' => 'unavailable', 'dispute' => $locked];
            }
            if ($locked->status !== UgcDisputeStatus::Open) {
                return ['outcome' => 'already_closed', 'dispute' => $locked];
            }

            // Une place de mission continue sans Face : seul un booking est lu et verrouillé ici.
            $deal = $locked->owner_type === Booking::class ? $this->lockDeal($locked, $shipment) : null;

            $this->markWithdrawn($locked);
            if ($locked->type->pausesDeadlines()) {
                $shipment?->resumeDeadlines();
            }
            $credited = $this->closeBookingWithoutFace($deal);
            if ($credited > 0) {
                $locked->update(['refunded_amount' => $credited]);
            }

            return ['outcome' => 'withdrawn', 'dispute' => $locked];
        }, 3);

        if ($result['outcome'] === 'withdrawn') {
            $this->announce(new UgcDisputeWithdrawn($result['dispute']));
        }

        return $result;
    }

    /**
     * La Face confirme la réception d'un produit qu'elle avait signalé non reçu : son signalement
     * se ferme en « retiré ». À appeler dans la transaction de la réception, qui tient le verrou de
     * l'envoi : un échec ensuite laisse le signalement ouvert. Sans signalement ouvert, rien.
     *
     * @return bool Un signalement était ouvert et vient d'être fermé.
     */
    public function withdrawReportOnReceipt(Shipment $locked): bool
    {
        $dispute = UgcDispute::query()
            ->where('owner_type', $locked->owner_type)
            ->where('owner_id', $locked->owner_id)
            ->where('type', UgcDisputeType::ProductNotReceived)
            ->open()
            ->lockForUpdate()
            ->first();
        if ($dispute === null) {
            return false;
        }

        $this->markWithdrawn($dispute);
        DB::afterCommit(fn () => $this->announce(new UgcDisputeWithdrawn($dispute)));

        return true;
    }

    /**
     * Tranche un litige ouvert : décision, argent et état du deal dans une seule transaction.
     * Issues : `resolved` ; `already_closed` (tranché ou retiré entre-temps : le litige renvoyé
     * porte la décision existante) ; `unavailable` (choix absent d'UgcDisputeOptions) ;
     * `blocked` (choix offert mais deal à vérifier, argent introuvable ou clôture refusée en cours de
     * route par exemple : `reason` dit pourquoi) ;
     * `amount_changed` (le montant à rendre n'est plus `$expectedRefund`, celui qu'a lu
     * l'admin). Hors `resolved`, rien n'est enregistré.
     *
     * @param  int  $expectedRefund  Montant annoncé à l'admin ; 0 = aucun argent annoncé.
     * @return array{outcome: string, dispute: UgcDispute, reason?: string}
     */
    public function resolve(
        UgcDispute $dispute,
        DisputeResolutionOutcome $outcome,
        Admin $admin,
        string $note,
        int $expectedRefund = 0,
    ): array {
        $decide = fn (): array => DB::transaction(function () use ($dispute, $outcome, $admin, $note, $expectedRefund): array {
            $shipment = $this->lockShipment($dispute->owner_type, $dispute->owner_id);
            $locked = UgcDispute::query()->lockForUpdate()->findOrFail($dispute->id);

            if ($locked->status !== UgcDisputeStatus::Open) {
                return ['outcome' => 'already_closed', 'dispute' => $locked];
            }

            $deal = $this->lockDeal($locked, $shipment);
            $option = $this->options->find($locked, $outcome);
            if ($option === null || $deal === null) {
                return ['outcome' => 'unavailable', 'dispute' => $locked];
            }
            if ($option['blocked_reason'] !== null) {
                return ['outcome' => 'blocked', 'dispute' => $locked, 'reason' => $option['blocked_reason']];
            }
            if ($option['refund_amount'] !== $expectedRefund) {
                return ['outcome' => 'amount_changed', 'dispute' => $locked];
            }

            $decidedAt = now();
            // Face au compte supprimé : le choix clôt le booking à sa place, pas par le litige.
            $faceGone = $option['face_gone'] ?? false;
            $closesByDispute = $option['closes_deal'] && ! $faceGone;
            $effects = $closesByDispute ? $this->settlement->close($deal, $locked) : ['refunded_amount' => 0];
            if ($locked->type === UgcDisputeType::ProductNotReceived
                && $outcome === DisputeResolutionOutcome::FavorProducer
                && ! $this->eligibility->dealEnded($deal)) {
                $this->recordReception($deal, $decidedAt);
            }
            // Produit abîmé : un deal qui continue repart du temps restant ; un deal clos n'a plus de
            // délai, la pause est quand même levée (C8).
            if ($locked->type->pausesDeadlines()) {
                $closesByDispute ? $shipment?->update(['deadlines_paused_at' => null]) : $shipment?->resumeDeadlines();
            }

            if ($faceGone) {
                $effects['refunded_amount'] = $this->closeBookingWithoutFace($deal);
            }

            $locked->update([
                'status' => UgcDisputeStatus::Resolved,
                'outcome' => $outcome,
                'admin_note' => $note,
                'resolved_by_admin_id' => $admin->id,
                'resolved_at' => $decidedAt,
                ...$effects,
            ]);

            return ['outcome' => 'resolved', 'dispute' => $locked];
        }, 3); // Rejoue un interblocage avec un chemin qui verrouille la mission avant ses candidatures.

        $error = null;
        try {
            $result = $decide();
        } catch (UgcDisputeSettlementRefused $e) {
            // Transaction annulée en entier : le litige est relu, toujours ouvert.
            $error = $e->getMessage();
            $result = ['outcome' => 'blocked', 'dispute' => $dispute->refresh(), 'reason' => UgcDisputeSettlementRefused::MESSAGE];
        }

        if ($result['outcome'] === 'resolved') {
            Log::info('admin.ugc_dispute.resolved', [
                'admin_id' => $admin->id,
                'ugc_dispute_id' => $result['dispute']->id,
                'type' => $result['dispute']->type->value,
                'outcome' => $outcome->value,
                'refunded_amount' => $result['dispute']->refunded_amount,
            ]);
            $this->announce(new UgcDisputeResolved($result['dispute']));
        }

        if ($result['outcome'] === 'blocked') {
            Log::critical('Litige UGC : décision refusée, vérification du deal requise', [
                'admin_id' => $admin->id,
                'ugc_dispute_id' => $result['dispute']->id,
                'owner_type' => $result['dispute']->owner_type,
                'owner_id' => $result['dispute']->owner_id,
                'outcome' => $outcome->value,
                'reason' => $result['reason'],
                ...($error === null ? [] : ['error' => $error]),
            ]);
        }

        return $result;
    }

    /**
     * Compte de la Face supprimé pendant le litige (#312) : la suppression a laissé le booking au litige.
     * Un deal que la décision ou le retrait laisse continuer est clos maintenant, sous les mêmes verrous,
     * comme à la suppression. Sans effet sur une place de mission ou une Face toujours là.
     *
     * @return int Montant crédité au Producteur ; 0 si rien n'est clos
     */
    private function closeBookingWithoutFace(Booking|Candidature|null $deal): int
    {
        return $deal instanceof Booking && User::isDeletedAccount((int) $deal->face_id)
            ? $this->refunds->closeBookingOfGoneFace($deal, UgcRefundReason::FaceAccountDeletedDuringDeal, announcedByDispute: true)
            : 0;
    }

    /**
     * Réception enregistrée sans la Face ni photo : le délai de l'Unboxing part de la décision.
     * N'émet pas ProductReceived, dont les messages disent que la Face a confirmé.
     */
    private function recordReception(Booking|Candidature $deal, CarbonInterface $at): void
    {
        $deal->shipment?->markReceivedAt($at);
        ImageContract::markEffectiveOnReception($deal);
    }

    /** Après le commit : l'ouverture, le retrait ou la décision est acquis, quoi que fasse un listener. */
    private function announce(UgcDisputeOpened|UgcDisputeWithdrawn|UgcDisputeResolved $event): void
    {
        try {
            event($event);
        } catch (\Throwable $e) {
            Log::error('Litige UGC : un listener a échoué après l\'enregistrement', [
                'event' => $event::class,
                'ugc_dispute_id' => $event->dispute->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Verrouille et relit le deal, puis sa mission, puis son séquestre : les conséquences et la
     * décision se calculent sur ces lectures. Null si le deal a été supprimé.
     */
    private function lockDeal(UgcDispute $dispute, ?Shipment $shipment): Booking|Candidature|null
    {
        /** @var Booking|Candidature|null $deal */
        $deal = $dispute->owner_type::query()->lockForUpdate()->find($dispute->owner_id);
        $deal?->setRelation('shipment', $shipment);
        if ($deal instanceof Booking) {
            $deal->setRelation('escrowTransaction', $deal->escrowTransaction()->lockForUpdate()->first());
        }
        if ($deal instanceof Candidature) {
            $deal->setRelation('mission', $deal->mission()->lockForUpdate()->first());
            $deal->setRelation('paymentEntry', $deal->paymentEntry()->lockForUpdate()->first());
        }
        $dispute->setRelation('owner', $deal);

        return $deal;
    }

    /**
     * Ferme un litige ouvert en « retiré ». L'appelant tient les verrous du Shipment et du
     * litige, et dispatche UgcDisputeWithdrawn après son commit.
     */
    private function markWithdrawn(UgcDispute $locked): void
    {
        $locked->update([
            'status' => UgcDisputeStatus::Withdrawn,
            'withdrawn_at' => now(),
        ]);
    }

    /**
     * @param  class-string<Booking|Candidature>  $ownerType
     */
    private function lockShipment(string $ownerType, int $ownerId): ?Shipment
    {
        return Shipment::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->lockForUpdate()
            ->first();
    }
}
