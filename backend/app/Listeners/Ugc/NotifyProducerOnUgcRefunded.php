<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Enums\UgcRefundReason;
use App\Events\UgcCommissionRefunded;
use App\Models\Mission;
use App\Models\Notification;
use App\Support\UgcPrestation;
use Illuminate\Support\Facades\Log;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: UgcCommissionRefunded::class)]
class NotifyProducerOnUgcRefunded
{
    /** Première phrase de la notification et de l'e-mail quand une mission prestation finit sans passage. */
    public static function nobodyCame(Mission $mission): string
    {
        return (UgcPrestation::isAtFaceHome($mission) ? "Aucun passage n'a été confirmé" : "Aucune Face n'est venue")." pour « {$mission->titre} ».";
    }

    /**
     * Notifie le Producteur que son remboursement a été crédité sur son
     * portefeuille WeAct (settlement wallet synchrone — story 2.6). Le montant
     * reflète ce qui est réellement crédité : le règlement complet
     * (montant_total_producteur) pour un booking, commission_ugc pour une mission
     * (RH.2 — le booking hybride encaisse cash + frais service). Non-fatal :
     * commission_refunded_at + le crédit wallet sont déjà persistés.
     */
    public function handle(UgcCommissionRefunded $event): void
    {
        // Litige : son avis explique la décision et dit déjà ce montant.
        if ($event->announcedByDispute) {
            return;
        }

        try {
            $owner = $event->owner;

            // bookings.producer_id EST un users.id ; missions.producer_id est un
            // producers.id → User via la relation Producer::user() (morphOne userable).
            $producerUserId = $owner instanceof Mission
                ? $owner->producer?->user?->getKey()
                : $owner->producer_id;

            if ($producerUserId === null) {
                return;
            }

            // RH.2 : un booking rembourse le RÈGLEMENT COMPLET (montant_total_producteur =
            // cash + frais service en hybride ; = commission en produit-seul) — le crédit wallet
            // (UgcRefundService::settleLockedBooking) porte ce total, pas commission_ugc. La mission
            // reste sur commission_ugc (cash non encaissé — AC8 ugc-rh-2 / ugc-epic-rh-mission).
            // Booking clos parce que la Face est partie : seul le montant crédité par ce règlement (le
            // séquestre a pu être rendu avant, à la suspension).
            $isMission = $owner instanceof Mission;
            $amountInt = $isMission ? (int) $owner->commission_ugc : ($event->credited ?? (int) $owner->montant_total_producteur);
            $amount = \App\Support\Money::format($amountInt);
            $message = match (true) {
                $isMission && $owner->commission_refund_reason === UgcRefundReason::NoFaceCame => self::nobodyCame($owner)." Les {$amount} de commission sont crédités sur votre portefeuille WeAct. La mission est clôturée.",
                $isMission => "Votre commission UGC de {$amount} a été créditée sur votre portefeuille WeAct.",
                $owner->commission_refund_reason === UgcRefundReason::CommissionPaidAfterExpiry => "Paiement reçu après l'expiration de votre demande : le montant de {$amount} a été crédité sur votre portefeuille WeAct.",
                // Neutre : le Producteur n'apprend jamais que la Face est suspendue (décision PO 2026-11-12).
                $owner->commission_refund_reason === UgcRefundReason::FaceSuspendedWithoutResume => "Votre booking UGC « {$owner->nom_produit} » est clos\u{00A0}: la Face n'a pas livré ses vidéos. {$amount} ont été crédités sur votre portefeuille WeAct.",
                $owner->commission_refund_reason === UgcRefundReason::FaceDidNotShowUp => "Votre booking UGC « {$owner->nom_produit} » est clos\u{00A0}: la Face n'a pas confirmé son passage pendant la période de validité. {$amount} ont été crédités sur votre portefeuille WeAct.",
                $owner->commission_refund_reason === UgcRefundReason::FaceAccountDeletedDuringDeal => "Votre booking UGC « {$owner->nom_produit} » est clos\u{00A0}: la Face a quitté WeAct. {$amount} ont été crédités sur votre portefeuille WeAct.",
                default => "Votre règlement UGC de {$amount} a été remboursé sur votre portefeuille WeAct.",
            };

            Notification::create([
                'user_id' => $producerUserId,
                'type' => 'ugc_commission_refunded',
                'data' => [
                    'message' => $message,
                    'url' => '/producer/wallet',
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('UgcCommissionRefunded notification failed', [
                'owner_id' => $event->owner->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
