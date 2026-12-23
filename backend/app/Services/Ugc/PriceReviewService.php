<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\BookingStatus;
use App\Enums\CompensationType;
use App\Enums\ErrorCodes;
use App\Enums\MissionStatus;
use App\Enums\PriceReviewExpiryReason;
use App\Enums\PriceReviewStatus;
use App\Events\UgcPriceReviewDecided;
use App\Events\UgcPriceReviewExpired;
use App\Events\UgcPriceReviewReleased;
use App\Events\UgcPriceReviewRequested;
use App\Exceptions\CodedValidationException;
use App\Exceptions\PriceReviewStaleException;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Mission;
use App\Models\PriceProof;
use App\Models\Producer;
use App\Models\User;
use App\Support\PriceProofs;
use Carbon\CarbonInterface;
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

    /** Description que l'admin lit sur la demande. */
    public static function descriptionOf(Booking|Mission $owner): ?string
    {
        return match (true) {
            $owner instanceof Mission => $owner->description,
            $owner->isPrestation() => $owner->prestation_description,
            default => $owner->message,
        };
    }

    /**
     * Version de ce que l'admin lit avant de décider : valeur, description, noms, lieu et période. Elle
     * change avec l'un d'eux et avec rien d'autre. La description d'une prestation n'est ajoutée que pour
     * une mission, qui a aussi celle de l'appel : les demandes déjà affichées gardent leur version.
     */
    public static function versionOf(Booking|Mission $owner): string
    {
        $isBooking = $owner instanceof Booking;

        return hash('sha256', (string) json_encode([
            (int) $owner->valeur_produit,
            (string) self::descriptionOf($owner),
            $isBooking ? null : (string) $owner->titre,
            (string) $owner->nom_produit,
            $owner->prestation_location?->value,
            $owner->prestation_address,
            $owner->validity_starts_on?->toDateString(),
            $owner->validity_ends_on?->toDateString(),
            ...(! $isBooking && $owner->isPrestation() ? [$owner->prestation_description] : []),
        ], JSON_THROW_ON_ERROR));
    }

    /** Jours laissés au Producteur pour renvoyer une demande refusée. Jamais zéro, même sans configuration. */
    public static function correctionDays(): int
    {
        return (int) (config('ugc.price_review_correction_days') ?: 14);
    }

    /**
     * Échéance d'une demande retenue et encore ouverte, avec sa raison : la plus proche entre la fin de la
     * période d'une prestation, la fin du dernier jour de candidature d'une mission (minuit au Bénin) et,
     * après un refus, le délai de correction. Null si rien ne la fait expirer : un booking produit en
     * attente de l'admin. Source unique de la tâche planifiée et de l'API.
     *
     * @return array{at: CarbonInterface, reason: PriceReviewExpiryReason}|null
     */
    public static function expiry(Booking|Mission $owner): ?array
    {
        if (! $owner->isHeldForPriceReview() || ! self::isOpen($owner)) {
            return null;
        }

        $end = $owner instanceof Booking
            ? ($owner->isPrestation() ? $owner->validityEndsAt() : null)
            : $owner->candidatureDeadlineEndsAt();
        $correction = $owner->price_review_status === PriceReviewStatus::Refused
            ? $owner->price_reviewed_at?->copy()->utc()->addDays(self::correctionDays())
            : null;

        if ($end !== null && ($correction === null || $end->lessThanOrEqualTo($correction))) {
            return [
                'at' => $end,
                'reason' => $owner instanceof Booking ? PriceReviewExpiryReason::PeriodOver : PriceReviewExpiryReason::DeadlinePassed,
            ];
        }

        return $correction === null ? null : ['at' => $correction, 'reason' => PriceReviewExpiryReason::NotCorrected];
    }

    /**
     * Expire une demande retenue dont l'échéance est atteinte : booking `expired`, mission `closed`.
     * `price_review_status` garde sa valeur : il cache toujours la demande à la Face et interdit de rouvrir la
     * mission. Relue sous verrou : une validation ou un renvoi arrivé entre-temps gagne. Aucun argent.
     *
     * @return bool true si la demande vient d'expirer
     */
    public function expire(Booking|Mission $owner): bool
    {
        $result = DB::transaction(function () use ($owner): ?array {
            $locked = $owner::query()->lockForUpdate()->find($owner->id);
            $expiry = $locked === null ? null : self::expiry($locked);

            if ($locked === null || $expiry === null || now()->lt($expiry['at'])) {
                return null;
            }

            $locked->update(['status' => $locked instanceof Booking ? BookingStatus::Expired : MissionStatus::Closed]);

            return ['owner' => $locked->fresh() ?? $locked, 'reason' => $expiry['reason']];
        });

        if ($result === null) {
            return false;
        }

        $this->dispatch(new UgcPriceReviewExpired($result['owner'], $result['reason']));

        return true;
    }

    /** Une demande créée sans preuve de prix attend l'admin : il est prévenu. À appeler après le commit. */
    public function announceIfHeld(Booking|Mission $owner): void
    {
        if ($owner->isHeldForPriceReview()) {
            $this->dispatch(new UgcPriceReviewRequested($owner));
        }
    }

    /**
     * L'admin valide : le booking part vers la Face (le Producteur peut payer), la mission hybride est
     * publiée, la mission produit seul attend le paiement de sa commission.
     *
     * @throws CodedValidationException
     * @throws PriceReviewStaleException
     */
    public function approve(Booking|Mission $owner, Admin $admin, string $version): Booking|Mission
    {
        $approved = DB::transaction(function () use ($owner, $admin, $version): Booking|Mission {
            $locked = $this->lockPending($owner, $version);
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
    public function refuse(Booking|Mission $owner, Admin $admin, string $note, string $version): Booking|Mission
    {
        $refused = DB::transaction(function () use ($owner, $admin, $note, $version): Booking|Mission {
            $locked = $this->lockPending($owner, $version);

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
     * @param  array{valeur_produit?: int|null, description?: string|null, prestation_description?: string|null}  $changes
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
            if ($locked instanceof Mission && $locked->prestationDeadlineIsTooLate()) {
                throw ValidationException::withMessages([
                    'status' => [Mission::prestationDeadlineTooLateMessage('cette demande ne peut plus être renvoyée.')],
                ]);
            }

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

        // Toujours sans preuve : la demande revient à l'admin.
        $this->announceIfHeld($resubmitted);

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
     * Relit la demande sous verrou. `$version` est celle que l'admin a lue (versionOf()) : un renvoi sans
     * preuve arrivé entre-temps a pu changer la valeur ou la description en laissant la demande à vérifier.
     *
     * @throws CodedValidationException
     * @throws PriceReviewStaleException
     */
    private function lockPending(Booking|Mission $owner, string $version): Booking|Mission
    {
        /** @var Booking|Mission $locked */
        $locked = $owner::query()->lockForUpdate()->findOrFail($owner->id);

        if ($locked->price_review_status !== PriceReviewStatus::Pending || ! self::isOpen($locked)) {
            throw CodedValidationException::withCode(ErrorCodes::PriceReviewAlreadyDecided, [
                'status' => [self::ALREADY_DECIDED_MESSAGE],
            ]);
        }

        if (! hash_equals(self::versionOf($locked), $version)) {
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
     * @param  array{valeur_produit?: int|null, description?: string|null, prestation_description?: string|null}  $changes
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

        // Mission prestation : la description de la prestation se corrige à part de celle de la mission.
        $prestation = trim((string) ($changes['prestation_description'] ?? ''));

        if ($prestation !== '' && $locked instanceof Mission && $locked->isPrestation()) {
            $attributes['prestation_description'] = $prestation;
        }

        return $attributes;
    }

    private function dispatch(UgcPriceReviewDecided|UgcPriceReviewReleased|UgcPriceReviewRequested|UgcPriceReviewExpired $event): void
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
