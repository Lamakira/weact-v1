<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Enums\EscrowStatus;
use App\Enums\UgcSuspensionReason;
use App\Events\FaceUgcSuspended;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Notification;
use Illuminate\Support\Facades\Log;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Notifie les deux parties à la suspension UGC d'une Face (épic 5, story 5.1).
 * SYNCHRONE (PAS ShouldQueue) : appelé après commit depuis le cron, dans le
 * process. Calque NotifyPartiesOnBookingCompleted : chaque notif est enrobée
 * indépendamment (un échec n'empêche pas l'autre), Log::warning sur échec.
 *
 * - Producteur : TOUJOURS notifié (vidéo non livrée, argent rendu s'il y en avait, remplacement).
 *   Il n'apprend jamais que la Face est suspendue (décision PO 2026-11-12). Deux types d'owner (booking → producer users.id ; candidature →
 *   mission.producer.user.id).
 * - Compte supprimé : rien, d'un côté comme de l'autre.
 * - Face : seulement à la PREMIÈRE suspension ($event->faceNewlySuspended) — un
 *   2ᵉ deal mort d'une Face déjà suspendue ne la re-notifie pas.
 * - Place d'une mission prestation sans passage (#338) : rien ici, voir NotifyPartiesOnPlaceWithoutVisit.
 * - Booking prestation sans passage (#322) : texte propre pour la Face ; rien ici pour le Producteur, prévenu
 *   par le crédit de la clôture. Une Face déjà suspendue ailleurs apprend seulement que le booking est clos.
 */
#[AsEventListener(event: FaceUgcSuspended::class)]
class NotifyPartiesOnFaceUgcSuspended
{
    use ResolvesUgcOwnerRecipients;

    public function handle(FaceUgcSuspended $event): void
    {
        $shipment = $event->shipment;
        $owner = $shipment->owner;

        if ($owner instanceof Candidature && $event->reason === UgcSuspensionReason::VisitNotConfirmed) {
            return;
        }

        if ($owner instanceof Booking) {
            $productName = (string) $owner->nom_produit;
            $producerUrl = "/producer/bookings/{$owner->uuid}";
            $faceUrl = "/face/bookings/{$owner->uuid}";
        } elseif ($owner instanceof Candidature) {
            $owner->loadMissing('mission');
            $mission = $owner->mission;
            $productName = (string) ($mission->nom_produit ?? '');
            $producerUrl = $mission !== null ? "/producer/missions/{$mission->uuid}?tab=candidatures" : '/producer/missions';
            $faceUrl = $mission !== null ? "/face/missions/{$mission->uuid}" : '/face/missions';
        } else {
            return;
        }

        $producerUser = $this->producerUserFor($owner);
        $faceUser = $this->faceUserFor($owner);

        // Prestation sans passage (#322) : le booking est clos, le Producteur est prévenu par son crédit
        // (UgcCommissionRefunded), pas par un avis de vidéo non livrée.
        $visitMissed = $event->reason === UgcSuspensionReason::VisitNotConfirmed;

        // Producteur : toujours notifié (si résolu).
        if ($producerUser !== null && ! $visitMissed) {
            try {
                Notification::create([
                    'user_id' => $producerUser->id,
                    'type' => 'ugc_video_not_delivered',
                    'data' => [
                        'message' => "La vidéo pour « {$productName} » n'a pas été livrée dans les délais."
                            .(($event->moneyReturned ?? $this->moneyWasReturned($owner)) ? " L'argent dû a été rendu sur votre portefeuille." : '')
                            .' Vous pouvez proposer un remplacement.',
                        'shipment_id' => $shipment->uuid,
                        'url' => $producerUrl,
                    ],
                ]);
            } catch (\Throwable $e) {
                Log::warning('FaceUgcSuspended notification for Producer failed', [
                    'shipment_id' => $shipment->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Face : seulement à la première suspension de la Face (garde anti-doublon).
        if ($event->faceNewlySuspended && $faceUser !== null) {
            try {
                Notification::create([
                    'user_id' => $faceUser->id,
                    'type' => 'ugc_account_suspended',
                    'data' => $visitMissed
                        ? [
                            'message' => "Votre compte UGC est suspendu\u{00A0}: aucun passage n'a été confirmé pour « {$productName} » pendant la période de validité, et le booking est clos. Vous pouvez faire appel depuis votre page de suspension.",
                            'shipment_id' => $shipment->uuid,
                            'url' => '/face/ugc/suspension',
                        ]
                        : [
                            'message' => 'Votre compte UGC est suspendu pour livrable manquant. Vous pouvez régulariser depuis votre page de suspension.',
                            'shipment_id' => $shipment->uuid,
                            'url' => $faceUrl,
                        ],
                ]);
            } catch (\Throwable $e) {
                Log::warning('FaceUgcSuspended notification for Face failed', [
                    'shipment_id' => $shipment->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Prestation sans passage d'une Face déjà suspendue ailleurs : pas de nouvel avis de suspension,
        // mais elle apprend que ce booking est clos.
        if (! $event->faceNewlySuspended && $visitMissed && $faceUser !== null) {
            try {
                Notification::create([
                    'user_id' => $faceUser->id,
                    'type' => 'ugc_booking_closed_no_visit',
                    'data' => [
                        'message' => "Votre booking UGC « {$productName} » est clos\u{00A0}: aucun passage n'a été confirmé pendant la période de validité.",
                        'shipment_id' => $shipment->uuid,
                        'url' => $faceUrl,
                    ],
                ]);
            } catch (\Throwable $e) {
                Log::warning('FaceUgcSuspended closure notification for Face failed', [
                    'shipment_id' => $shipment->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /** Séquestre rendu par la suspension ; rien en produit seul. */
    private function moneyWasReturned(Booking|Candidature $owner): bool
    {
        return $owner instanceof Booking
            ? $owner->escrowTransaction()->where('status', EscrowStatus::Refunded->value)->exists()
            : $owner->paymentEntry()->where('escrow_status', EscrowStatus::Refunded->value)->exists();
    }
}
