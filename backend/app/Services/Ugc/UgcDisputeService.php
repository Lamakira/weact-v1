<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\DisputeResolutionOutcome;
use App\Enums\UgcDisputeReason;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Events\UgcDisputeOpened;
use App\Events\UgcDisputeResolved;
use App\Events\UgcDisputeWithdrawn;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Shipment;
use App\Models\UgcDispute;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Seul endroit qui ouvre, retire ou tranche un litige UGC.
 *
 * Verrous : Shipment, puis UgcDispute, puis le deal. Le verrou du Shipment est le point de
 * sérialisation du deal (validation de l'avis, réception, suspension, litige) et toujours la
 * première requête de la transaction : les lectures suivantes sont donc fraîches.
 * Événements dispatchés après le commit.
 */
class UgcDisputeService
{
    public function __construct(
        private readonly UgcDisputeEligibility $eligibility,
        private readonly UgcDisputeOptions $options,
    ) {}

    /**
     * Ouvre un litige. L'issue vaut `opened`, ou le motif de blocage d'UgcDisputeEligibility.
     * L'appelant a déjà vérifié que l'auteur est la bonne partie du deal (policy).
     *
     * @return array{outcome: string, dispute: UgcDispute|null}
     */
    public function open(
        Booking|Candidature $owner,
        UgcDisputeType $type,
        User $author,
        ?UgcDisputeReason $reason,
        string $message,
    ): array {
        try {
            $result = DB::transaction(function () use ($owner, $type, $author, $reason, $message): array {
                $shipment = $this->lockShipment($owner::class, (int) $owner->id);
                /** @var Booking|Candidature $deal */
                $deal = $owner->newQuery()->lockForUpdate()->findOrFail($owner->id);
                $deal->setRelation('shipment', $shipment);

                $check = match ($type) {
                    UgcDisputeType::ReceptionContested => $this->eligibility->contest($deal),
                    UgcDisputeType::ProductNotReceived => $this->eligibility->report($deal),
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

                return ['outcome' => 'opened', 'dispute' => $dispute];
            });
        } catch (UniqueConstraintViolationException) {
            // Filet de ugc_disputes_owner_type_unique : même réponse que le contrôle sous verrou.
            return ['outcome' => UgcDisputeEligibility::ALREADY_USED, 'dispute' => null];
        }

        if ($result['dispute'] !== null) {
            UgcDisputeOpened::dispatch($result['dispute']);
        }

        return $result;
    }

    /**
     * Retire définitivement une contestation de la réception. Issues : `withdrawn` ;
     * `already_closed` (tranchée ou retirée entre-temps : le litige renvoyé porte son état) ;
     * `unavailable` (pas l'auteur, ou type sans retrait manuel).
     *
     * @return array{outcome: string, dispute: UgcDispute}
     */
    public function withdraw(UgcDispute $dispute, User $author): array
    {
        $result = DB::transaction(function () use ($dispute, $author): array {
            $this->lockShipment($dispute->owner_type, $dispute->owner_id);
            $locked = UgcDispute::query()->lockForUpdate()->findOrFail($dispute->id);

            if (! $locked->canBeWithdrawnBy($author)) {
                return ['outcome' => 'unavailable', 'dispute' => $locked];
            }
            if ($locked->status !== UgcDisputeStatus::Open) {
                return ['outcome' => 'already_closed', 'dispute' => $locked];
            }

            $this->markWithdrawn($locked);

            return ['outcome' => 'withdrawn', 'dispute' => $locked];
        });

        if ($result['outcome'] === 'withdrawn') {
            UgcDisputeWithdrawn::dispatch($result['dispute']);
        }

        return $result;
    }

    /**
     * Tranche un litige ouvert. Issues : `resolved` ; `already_closed` (tranché ou retiré
     * entre-temps : le litige renvoyé porte la décision existante) ; `unavailable` (choix
     * absent d'UgcDisputeOptions).
     *
     * @return array{outcome: string, dispute: UgcDispute}
     */
    public function resolve(
        UgcDispute $dispute,
        DisputeResolutionOutcome $outcome,
        Admin $admin,
        string $note,
    ): array {
        $result = DB::transaction(function () use ($dispute, $outcome, $admin, $note): array {
            $shipment = $this->lockShipment($dispute->owner_type, $dispute->owner_id);
            $locked = UgcDispute::query()->lockForUpdate()->findOrFail($dispute->id);
            $locked->owner?->setRelation('shipment', $shipment);

            if ($locked->status !== UgcDisputeStatus::Open) {
                return ['outcome' => 'already_closed', 'dispute' => $locked];
            }
            if (! $this->options->allows($locked, $outcome)) {
                return ['outcome' => 'unavailable', 'dispute' => $locked];
            }

            // Seul choix offert à ce jour : réception confirmée, ni argent ni changement du deal.
            $locked->update([
                'status' => UgcDisputeStatus::Resolved,
                'outcome' => $outcome,
                'admin_note' => $note,
                'resolved_by_admin_id' => $admin->id,
                'resolved_at' => now(),
                'refunded_amount' => 0,
            ]);

            return ['outcome' => 'resolved', 'dispute' => $locked];
        });

        if ($result['outcome'] === 'resolved') {
            Log::info('admin.ugc_dispute.resolved', [
                'admin_id' => $admin->id,
                'ugc_dispute_id' => $result['dispute']->id,
                'type' => $result['dispute']->type->value,
                'outcome' => $outcome->value,
                'refunded_amount' => $result['dispute']->refunded_amount,
            ]);
            UgcDisputeResolved::dispatch($result['dispute']);
        }

        return $result;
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
