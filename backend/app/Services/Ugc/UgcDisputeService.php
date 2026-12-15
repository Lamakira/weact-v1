<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\UgcDisputeReason;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Events\UgcDisputeOpened;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Shipment;
use App\Models\UgcDispute;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Seul endroit qui ouvre ou tranche un litige UGC.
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
