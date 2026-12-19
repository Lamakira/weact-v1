<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\BookingStatus;
use App\Enums\CompensationType;
use App\Enums\ErrorCodes;
use App\Enums\MissionStatus;
use App\Enums\PriceReviewStatus;
use App\Events\UgcPriceReviewDecided;
use App\Events\UgcPriceReviewReleased;
use App\Exceptions\CodedValidationException;
use App\Exceptions\PriceReviewStaleException;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Mission;
use App\Models\PriceProof;
use App\Models\Producer;
use App\Models\User;
use App\Support\PriceProofs;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Vérification par l'admin d'une demande UGC envoyée sans preuve de prix (#316, contrat C9).
 *
 * La vérification se place avant le paiement de la commission : un refus ne déplace aucun argent, et
 * la fenêtre d'acceptation de la Face (comptée du paiement) court après la validation. Chaque
 * décision relit la demande sous verrou : une décision ou un renvoi arrivé entre-temps gagne.
 */
final class PriceReviewService
{
    public const ALREADY_DECIDED_MESSAGE = 'Cette demande a déjà été traitée. Rechargez la liste.';

    public const NOT_CORRECTABLE_MESSAGE = "Cette demande n'attend plus de correction.";

    public function __construct(
        private readonly UgcCommissionService $commissions,
        private readonly PriceProofService $priceProofs,
        private readonly UgcCreationGate $creationGate,
    ) {}

    /**
     * Demande encore ouverte du côté du Producteur : booking en attente de paiement, mission ni payée ni
     * publiée. Une demande annulée ou supprimée sort de la vérification.
     */
    public static function isOpen(Booking|Mission $owner): bool
    {
        return $owner instanceof Booking
            ? $owner->status === BookingStatus::Pending && $owner->commission_paid_at === null
            : in_array($owner->status, [MissionStatus::Draft, MissionStatus::PendingPayment], true) && $owner->commission_paid_at === null;
    }

    /**
     * L'admin valide : le booking part vers la Face (le Producteur peut payer), la mission hybride est
     * publiée, la mission produit seul attend le paiement de sa commission.
     *
     * @throws CodedValidationException
     * @throws PriceReviewStaleException
     */
    public function approve(Booking|Mission $owner, Admin $admin, int $declaredValue): Booking|Mission
    {
        $approved = DB::transaction(function () use ($owner, $admin, $declaredValue): Booking|Mission {
            $locked = $this->lockPending($owner, $declaredValue);
            // Prestation dont la période est finie : la Face ne pourrait plus passer, l'admin la refuse.
            // Mission dont la date limite est passée : plus aucune Face ne pourrait candidater.
            $locked instanceof Booking
                ? $locked->assertPrestationPeriodNotOver('refusez cette demande.')
                : $locked->assertCandidatureDeadlineNotPassed('refusez cette demande.');

            $locked->update([
                'price_review_status' => PriceReviewStatus::Approved,
                'price_reviewed_at' => now(),
                'price_reviewed_by' => $admin->id,
                'price_review_note' => null,
                ...$this->publication($locked),
            ]);

            return $locked->fresh() ?? $locked;
        });

        $this->dispatch(new UgcPriceReviewDecided($approved));
        $this->dispatch(new UgcPriceReviewReleased($approved));

        return $approved;
    }

    /**
     * L'admin refuse avec un motif envoyé au Producteur, qui peut corriger et renvoyer. Rien n'est payé.
     *
     * @throws CodedValidationException
     * @throws PriceReviewStaleException
     */
    public function refuse(Booking|Mission $owner, Admin $admin, string $note, int $declaredValue): Booking|Mission
    {
        $refused = DB::transaction(function () use ($owner, $admin, $note, $declaredValue): Booking|Mission {
            $locked = $this->lockPending($owner, $declaredValue);

            $locked->update([
                'price_review_status' => PriceReviewStatus::Refused,
                'price_reviewed_at' => now(),
                'price_reviewed_by' => $admin->id,
                'price_review_note' => trim($note),
            ]);

            return $locked->fresh() ?? $locked;
        });

        $this->dispatch(new UgcPriceReviewDecided($refused));

        return $refused;
    }

    /**
     * Le Producteur corrige une demande en attente ou refusée : nouvelle valeur déclarée (la commission
     * se recalcule, rien n'a été payé), nouvelle description, preuves ajoutées. Avec au moins une
     * preuve, la demande part sans l'admin ; sinon elle attend de nouveau sa vérification.
     *
     * `price_reviewed_at` marque alors la fin de la vérification : le délai de paiement de 48 h en part.
     *
     * Un renvoi relance un nouvel UGC : il passe par la même garde que la création (#318), un
     * Producteur bloqué reçoit le même refus.
     *
     * @param  array{valeur_produit?: int|null, description?: string|null}  $changes
     *
     * @throws CodedValidationException
     * @throws ValidationException
     */
    public function resubmit(Booking|Mission $owner, array $changes, PriceProofs $proofs): Booking|Mission
    {
        $released = false;

        $resubmitted = DB::transaction(function () use ($owner, $changes, $proofs, &$released): Booking|Mission {
            $locked = $owner::query()->lockForUpdate()->findOrFail($owner->id);

            if (! $locked->isHeldForPriceReview() || ! self::isOpen($locked)) {
                throw CodedValidationException::withCode(ErrorCodes::PriceReviewNotCorrectable, [
                    'status' => [self::NOT_CORRECTABLE_MESSAGE],
                ]);
            }

            // Ces dates ne se corrigent pas ici : une période de prestation finie, ou la date limite d'une
            // mission passée, ne repart pas.
            $locked instanceof Booking
                ? $locked->assertPrestationPeriodNotOver('cette demande ne peut plus être renvoyée.')
                : $locked->assertCandidatureDeadlineNotPassed('cette demande ne peut plus être renvoyée.');

            $this->creationGate->assertCanCreate($this->producerOf($locked));

            if ($locked->priceProofs()->count() + $proofs->count() > PriceProof::MAX_PER_OWNER) {
                throw ValidationException::withMessages([
                    'price_proofs' => ['Vous pouvez joindre au plus '.PriceProof::MAX_PER_OWNER.' preuves de prix, fichiers et liens réunis.'],
                ]);
            }

            $this->priceProofs->attach($locked, $proofs);
            $released = $locked->priceProofs()->exists();

            $attributes = [
                ...$this->corrections($locked, $changes),
                'price_review_status' => $released ? null : PriceReviewStatus::Pending,
                'price_reviewed_at' => $released ? now() : null,
                'price_reviewed_by' => null,
                'price_review_note' => null,
                ...($released ? $this->publication($locked) : []),
            ];
            // Booking : seul le renvoi lève la garde d'immuabilité, et sur la valeur et la commission seulement.
            $locked instanceof Booking
                ? $locked->correctDeclaredValueBeforeReview($attributes)
                : $locked->update($attributes);

            return $locked->fresh() ?? $locked;
        });

        if ($released) {
            $this->dispatch(new UgcPriceReviewReleased($resubmitted));
        }

        return $resubmitted;
    }

    /**
     * Rappel FK : bookings.producer_id = users.id ; missions.producer_id = producers.id.
     */
    private function producerOf(Booking|Mission $owner): User|Producer
    {
        return $owner instanceof Booking
            ? User::query()->findOrFail($owner->producer_id)
            : Producer::query()->findOrFail($owner->producer_id);
    }

    /**
     * Relit la demande sous verrou. `$declaredValue` est la valeur que l'admin a lue : un renvoi sans
     * preuve arrivé entre-temps a pu la changer en laissant la demande à vérifier.
     *
     * @throws CodedValidationException
     * @throws PriceReviewStaleException
     */
    private function lockPending(Booking|Mission $owner, int $declaredValue): Booking|Mission
    {
        /** @var Booking|Mission $locked */
        $locked = $owner::query()->lockForUpdate()->findOrFail($owner->id);

        if ($locked->price_review_status !== PriceReviewStatus::Pending || ! self::isOpen($locked)) {
            throw CodedValidationException::withCode(ErrorCodes::PriceReviewAlreadyDecided, [
                'status' => [self::ALREADY_DECIDED_MESSAGE],
            ]);
        }

        if ((int) $locked->valeur_produit !== $declaredValue) {
            throw new PriceReviewStaleException;
        }

        return $locked;
    }

    /**
     * Mission hybride retenue en brouillon : la fin de la vérification la publie, comme à sa création.
     *
     * @return array<string, mixed>
     */
    private function publication(Booking|Mission $locked): array
    {
        return $locked instanceof Mission && $locked->status === MissionStatus::Draft
            ? ['status' => MissionStatus::Published]
            : [];
    }

    /**
     * Valeur déclarée et description corrigées. La commission d'un UGC produit seul suit la valeur ;
     * celle d'un hybride se calcule sur le cash et ne bouge pas.
     *
     * @param  array{valeur_produit?: int|null, description?: string|null}  $changes
     * @return array<string, mixed>
     */
    private function corrections(Booking|Mission $locked, array $changes): array
    {
        $attributes = [];

        if (isset($changes['valeur_produit'])) {
            $value = (int) $changes['valeur_produit'];
            $attributes['valeur_produit'] = $value;

            if ($locked->type_compensation === CompensationType::Product) {
                $amounts = $this->commissions->productOnlyAmounts($value);
                $attributes['commission_ugc'] = $amounts['commission_ugc'];

                if ($locked instanceof Booking) {
                    $attributes['montant_total_producteur'] = $amounts['montant_total_producteur'];
                }
            }
        }

        $description = trim((string) ($changes['description'] ?? ''));

        if ($description !== '') {
            if ($locked instanceof Mission) {
                $attributes['description'] = $description;
            } elseif ($locked->isPrestation()) {
                $attributes['prestation_description'] = $description;
            }
        }

        return $attributes;
    }

    private function dispatch(UgcPriceReviewDecided|UgcPriceReviewReleased $event): void
    {
        try {
            event($event);
        } catch (\Throwable $e) {
            Log::warning('UGC price review: event dispatch failed', [
                'event' => $event::class,
                'owner' => $event->owner::class,
                'owner_id' => $event->owner->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
