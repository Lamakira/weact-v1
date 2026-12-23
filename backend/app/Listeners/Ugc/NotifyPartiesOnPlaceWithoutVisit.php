<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Enums\UgcSuspensionReason;
use App\Enums\WalletCreditMotif;
use App\Events\FaceUgcSuspended;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Mail\UgcVisitMissedMail;
use App\Mail\WalletCreditedMail;
use App\Models\Candidature;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Place d'une mission prestation close parce que la Face n'est pas venue (#338) : avis dans l'app et e-mail aux
 * deux parties. Un booking dans le même cas garde ses messages (NotifyPartiesOnFaceUgcSuspended).
 *
 * - Producteur : message NEUTRE, il n'apprend jamais que la Face est suspendue (décision PO 2026-11-12). Un
 *   montant n'est annoncé que s'il vient d'être crédité.
 * - Face : sa suspension et sa raison ; déjà suspendue ailleurs, seulement la clôture de sa place.
 * - Compte supprimé : rien. Chaque envoi est isolé : un échec n'empêche pas les autres.
 */
#[AsEventListener(event: FaceUgcSuspended::class)]
final class NotifyPartiesOnPlaceWithoutVisit
{
    use ResolvesUgcOwnerRecipients;

    public function handle(FaceUgcSuspended $event): void
    {
        $place = $event->shipment->owner;
        $mission = $place instanceof Candidature ? $place->mission : null;
        if ($event->reason !== UgcSuspensionReason::VisitNotConfirmed || ! $place instanceof Candidature || $mission === null) {
            return;
        }

        $this->tellProducer($event, $place, $mission);
        $this->tellFace($event, $place, $mission);
    }

    private function tellProducer(FaceUgcSuspended $event, Candidature $place, Mission $mission): void
    {
        $user = $this->producerUserFor($place);
        if ($user === null) {
            return;
        }

        $closed = "{$this->faceSubjectFor($place)} n'a pas confirmé de passage avant la fin de la période. Sa place est fermée.";
        $url = "/producer/missions/{$mission->uuid}?tab=candidatures";

        $this->safely($event, fn () => Notification::create([
            'user_id' => $user->id,
            'type' => 'ugc_place_closed_no_visit',
            'data' => [
                'message' => $event->returnedAmount > 0
                    ? $closed.' Les '.Money::format($event->returnedAmount).' payés pour elle sont crédités sur votre portefeuille WeAct.'
                    : $closed,
                'mission_id' => $mission->id,
                'candidature_id' => $place->id,
                'url' => $url,
            ],
        ]));

        $this->safely($event, function () use ($event, $user, $place, $mission, $closed, $url): void {
            $producer = $user->userable;
            $this->mail($user, $event->returnedAmount > 0 && $producer instanceof Producer
                ? new WalletCreditedMail(
                    producer: $producer,
                    amount: $event->returnedAmount,
                    motif: WalletCreditMotif::UgcFaceDidNotCome,
                    newBalance: (int) User::query()->whereKey($user->id)->value('balance'),
                    outcomeNote: $closed,
                )
                : new UgcVisitMissedMail(
                    heading: "Une place est fermée sur « {$mission->titre} »",
                    recipientName: $this->producerNameFor($place),
                    text: $closed,
                    action: 'Voir la mission',
                    url: $url,
                ));
        });
    }

    private function tellFace(FaceUgcSuspended $event, Candidature $place, Mission $mission): void
    {
        $user = $this->faceUserFor($place);
        if ($user === null) {
            return;
        }

        $producer = $this->producerNameFor($place) ?: 'le Producteur';
        $lastDay = $mission->validity_ends_on?->locale('fr')->translatedFormat('j F');
        $closed = "Vous n'avez pas confirmé de passage chez {$producer} avant le {$lastDay}, fin de la période de validité. Votre place est fermée.";

        $keys = ['mission_id' => $mission->id, 'candidature_id' => $place->id];

        if ($event->faceNewlySuspended) {
            $heading = 'Votre accès aux missions UGC est suspendu';
            $text = "{$heading} jusqu'au {$this->suspendedUntil($event)}. {$closed} Vous pouvez faire appel depuis votre page de suspension.";
            $action = 'Voir ma suspension';
            $url = '/face/ugc/suspension';
            $this->safely($event, fn () => Notification::create([
                'user_id' => $user->id,
                'type' => 'ugc_account_suspended',
                'data' => ['message' => $text, 'url' => $url] + $keys,
            ]));
        } else {
            $heading = 'Votre place est fermée';
            $text = $closed;
            $action = 'Voir la mission';
            $url = "/face/missions/{$mission->uuid}";
            $this->safely($event, fn () => Notification::create([
                'user_id' => $user->id,
                'type' => 'mission_candidature_slot_released',
                'data' => ['message' => $text, 'url' => $url] + $keys,
            ]));
        }

        $this->safely($event, fn () => $this->mail($user, new UgcVisitMissedMail(
            heading: $heading,
            recipientName: trim((string) $place->face?->prenom),
            text: $text,
            action: $action,
            url: $url,
        )));
    }

    /** Jour du Bénin où la suspension se lève toute seule : « 15 janvier 2027 ». */
    private function suspendedUntil(FaceUgcSuspended $event): string
    {
        return UgcSuspension::query()->where('shipment_id', $event->shipment->id)->latest('suspended_at')->firstOrFail()
            ->resumeDeadline()
            ->setTimezone((string) config('app.business_timezone'))
            ->locale('fr')
            ->translatedFormat('j F Y');
    }

    private function mail(User $user, UgcVisitMissedMail|WalletCreditedMail $mail): void
    {
        $email = trim((string) $user->email);
        if ($email !== '') {
            Mail::to($email)->queue($mail);
        }
    }

    /** @param  \Closure(): mixed  $send */
    private function safely(FaceUgcSuspended $event, \Closure $send): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            Log::warning('Avis de place sans passage non envoyé', [
                'shipment_id' => $event->shipment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
