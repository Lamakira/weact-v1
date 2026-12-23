<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\ErrorCodes;
use App\Enums\WalletCreditMotif;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Mail\UgcPlaceRenouncedMail;
use App\Models\Candidature;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\Shipment;
use App\Services\MissionPaymentService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * La Face renonce à sa place confirmée dans une mission prestation (#337) : sans sanction jusqu'à
 * Mission::lastRenounceDay, inclus. La place est close, tout ce que le Producteur a payé pour elle lui
 * revient (part de WeAct comprise), et elle se rouvre selon la règle de toute mission (freePlaceOpenUntil).
 *
 * Autre chemin que la libération par le Producteur, qui ne lui rend que le séquestre.
 */
class UgcPlaceRenouncement
{
    use ResolvesUgcOwnerRecipients;

    public function __construct(
        private readonly MissionPaymentService $payments,
    ) {}

    /**
     * Verrous dans l'ordre des litiges et du passage : envoi, litige, place, mission, puis l'argent. Toutes les
     * conditions sont relues sous ces verrous ; un refus ne change rien.
     *
     * @return array{code: ErrorCodes, message: string}|null le refus ; null si la Face vient de renoncer
     */
    public function renounce(Candidature $candidature): ?array
    {
        $refunded = 0;
        $refusal = DB::transaction(function () use ($candidature, &$refunded): ?array {
            $shipment = Shipment::query()
                ->where('owner_type', Candidature::class)
                ->where('owner_id', $candidature->id)
                ->lockForUpdate()
                ->first();
            $hasOpenDispute = $candidature->ugcDisputes()->open()->lockForUpdate()->exists();
            $place = Candidature::query()->lockForUpdate()->findOrFail($candidature->id);
            $place->setRelation('shipment', $shipment);
            $place->setRelation('mission', Mission::query()->lockForUpdate()->findOrFail($place->mission_id));

            $refusal = $this->refusal($place, $hasOpenDispute);
            if ($refusal !== null) {
                return $refusal;
            }

            $credited = $this->payments->closeUgcCandidatureSlot(
                $place,
                'ugc_face_renounced',
                onlyIfNotStarted: true,
                fullRefundMotif: WalletCreditMotif::UgcFaceRenounced,
                notify: false,
            );
            if ($credited === null) {
                return $this->invalid('Votre place ne peut plus être fermée.');
            }
            $refunded = $credited;

            return null;
        }, 3);

        if ($refusal === null) {
            $this->tellProducer($candidature, $refunded);
            $this->tellFace($candidature);
        }

        return $refusal;
    }

    /** @return array{code: ErrorCodes, message: string}|null */
    private function refusal(Candidature $place, bool $hasOpenDispute): ?array
    {
        $mission = $place->mission;
        if ($mission === null || ! $mission->isPrestation()) {
            return $this->invalid('Vous pouvez renoncer seulement à une place dans une mission prestation.');
        }
        if ($place->status !== CandidatureStatus::Confirmed) {
            return $this->invalid(in_array($place->status, [CandidatureStatus::Cancelled, CandidatureStatus::Rejected, CandidatureStatus::Completed], true)
                ? 'Votre place dans cette mission est déjà fermée.'
                : "Vous n'avez pas confirmé de place dans cette mission.");
        }
        if (! $place->dealHasNotStarted()) {
            return $this->invalid("Vous avez déjà confirmé votre passage\u{00A0}: vous ne pouvez plus renoncer à cette place.");
        }
        if ($hasOpenDispute) {
            return $this->invalid("Un litige est ouvert sur cette place\u{00A0}: vous ne pouvez pas y renoncer avant sa fin.");
        }

        return $mission->canStillBeRenounced()
            ? null
            : ['code' => ErrorCodes::RenounceTooLate, 'message' => $this->tooLate($mission)];
    }

    /** @return array{code: ErrorCodes, message: string} */
    private function invalid(string $message): array
    {
        return ['code' => ErrorCodes::InvalidStatus, 'message' => $message];
    }

    /** Mêmes mots que la carte d'attente (lateRenounceText) : la date passée, puis ce que coûte une absence. */
    private function tooLate(Mission $mission): string
    {
        $day = fn (?\Carbon\CarbonInterface $date): string => (string) $date?->locale('fr')->translatedFormat('j F');
        $sanction = 'votre accès aux missions UGC est suspendu '.(int) config('ugc.suspension_days')."\u{00A0}jours.";

        return $mission->prestationPeriodIsOver()
            ? "La période de validité est terminée. Sans passage confirmé, {$sanction}"
            : "La date pour renoncer sans sanction était le {$day($mission->lastRenounceDay())}. "
                ."Si vous ne venez pas avant le {$day($mission->validity_ends_on)}, {$sanction}";
    }

    /** Dans l'app et par e-mail : qui renonce, ce qui est rendu, et si la place se rouvre. */
    private function tellProducer(Candidature $candidature, int $refunded): void
    {
        try {
            $place = Candidature::query()->findOrFail($candidature->id);
            $mission = Mission::query()->findOrFail($place->mission_id); // relue : le renoncement a pu la rouvrir
            $producerUser = $this->producerUserFor($place);
            if ($producerUser === null) {
                return;
            }

            $until = $mission->freePlaceOpenUntil()?->locale('fr')->translatedFormat('j F Y');
            $opening = $until === null
                ? "Les candidatures sont closes\u{00A0}: la place reste fermée."
                : "La place est rouverte aux candidatures jusqu'au {$until}.";
            $money = $refunded > 0
                ? 'Les '.Money::format($refunded).' payés pour elle sont crédités sur votre portefeuille WeAct.'
                : null;
            // Une place rouverte appelle une nouvelle Face ; sinon, il ne reste que l'argent rendu à lire.
            $toWallet = $until === null && $money !== null;
            $url = $toWallet ? '/producer/wallet' : "/producer/missions/{$mission->uuid}?tab=candidatures";

            Notification::create([
                'user_id' => $producerUser->id,
                'type' => 'ugc_place_renounced',
                'data' => [
                    'message' => implode(' ', array_filter([
                        "{$this->faceSubjectFor($place)} a renoncé à sa place pour « {$mission->titre} ».",
                        $money,
                        $opening,
                    ])),
                    'mission_id' => $mission->id,
                    'candidature_id' => $place->id,
                    'url' => $url,
                    ...($refunded > 0 ? ['montant' => $refunded] : []),
                ],
            ]);

            $email = $this->producerEmailFor($place);
            if ($email !== '') {
                Mail::to($email)->queue(new UgcPlaceRenouncedMail(
                    producerName: $this->producerNameFor($place),
                    faceName: $this->faceNameFor($place),
                    missionTitle: $mission->titre,
                    money: $money,
                    opening: $opening,
                    actionUrl: rtrim((string) config('app.frontend_url'), '/').$url,
                    actionLabel: $toWallet ? 'Voir mon portefeuille' : 'Voir les candidatures',
                ));
            }
        } catch (\Throwable $e) {
            Log::warning('UGC renouncement: Producteur non prévenu', [
                'candidature_id' => $candidature->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function tellFace(Candidature $candidature): void
    {
        try {
            $candidature->loadMissing('mission');
            $faceUser = $this->faceUserFor($candidature);
            if ($faceUser === null || $candidature->mission === null) {
                return;
            }

            Notification::create([
                'user_id' => $faceUser->id,
                'type' => 'ugc_place_renouncement_recorded',
                'data' => [
                    'message' => "Vous avez renoncé à votre place pour « {$candidature->mission->titre} ». Aucune sanction ne s'applique à votre compte.",
                    'mission_id' => $candidature->mission->id,
                    'candidature_id' => $candidature->id,
                    'url' => "/face/missions/{$candidature->mission->uuid}",
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('UGC renouncement: Face non prévenue', [
                'candidature_id' => $candidature->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
