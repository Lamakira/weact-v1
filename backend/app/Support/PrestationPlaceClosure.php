<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\CandidatureStatus;
use App\Enums\PlaceClosedReason;
use App\Models\Candidature;
use App\Models\Mission;
use App\Models\Producer;

/**
 * Ce que le Producteur et la Face lisent d'une place prestation close (#341), d'après la raison enregistrée à sa
 * clôture (PlaceClosedReason). Chacun sa phrase par raison, jamais la raison brute : le Producteur n'apprend ni
 * qu'une Face est suspendue, ni qu'elle a supprimé son compte. Une raison sans phrase fait échouer
 * PrestationPlaceClosureTest.
 */
final class PrestationPlaceClosure
{
    /**
     * Null si la candidature n'est pas une place close (jamais retenue, ou toujours vivante).
     *
     * `is_open` : la place est de nouveau proposée aux candidatures.
     *
     * @return array{kind: string, text: string|null, reopening: string|null, is_open: bool}|null
     */
    public static function for(Candidature $candidature): ?array
    {
        $reason = self::reason($candidature);
        if ($candidature->status !== CandidatureStatus::Cancelled || ($candidature->accepted_at === null && $reason === null)) {
            return null;
        }

        $on = $candidature->place_closed_at === null ? '' : ' le '.FrenchText::businessDay($candidature->place_closed_at);
        [$kind, $text] = match ($reason) {
            PlaceClosedReason::FaceRenounced => ['renounced', "A renoncé{$on}"],
            PlaceClosedReason::VisitNotConfirmed => ['no_visit', "N'a pas confirmé de passage avant la fin de la période"],
            PlaceClosedReason::ProducerReleased => ['released', "Vous avez libéré cette place{$on}"],
            PlaceClosedReason::ReconfirmExpired => ['not_confirmed', "N'a pas confirmé sa place à temps"],
            PlaceClosedReason::FaceDeclined => ['declined', "A refusé la place{$on}"],
            PlaceClosedReason::VideosNeverFinished => ['videos_missing', "N'a pas terminé ses vidéos"],
            PlaceClosedReason::FaceAccountDeleted => ['unavailable', "N'est plus disponible"],
            PlaceClosedReason::UgcDispute => ['dispute', "Fermée après un litige{$on}"],
            // Personne ne la lit : ce compte n'existe plus.
            PlaceClosedReason::ProducerAccountDeleted => ['other', 'Fermée avec votre compte'],
            // Place close avant l'enregistrement des raisons.
            null => ['other', null],
        };

        /** @var array{text: string, is_open: bool}|null $reopening */
        // Sans passage, la période est finie : la place ne se rouvre jamais.
        $reopening = $kind === 'no_visit' ? null : $candidature->getAttribute('place_reopening');

        return [
            'kind' => $kind,
            'text' => $text,
            // Après un litige, la carte du litige dit déjà si la place est rouverte (UgcDisputeContextResource).
            'reopening' => $kind === 'dispute' ? null : $reopening['text'] ?? null,
            'is_open' => $reopening['is_open'] ?? false,
        ];
    }

    /**
     * Pourquoi la Face n'a plus sa place, avec ses propres mots. Null hors place prestation close, ou sans raison
     * enregistrée. Demande la relation `mission` ; `mission.producer` pour nommer le Producteur.
     *
     * @return array{title: string, text: string}|null
     */
    public static function forFace(Candidature $candidature): ?array
    {
        $reason = self::reason($candidature);
        $mission = $candidature->mission;
        if ($reason === null || $candidature->status !== CandidatureStatus::Cancelled || $mission?->isPrestation() !== true) {
            return null;
        }

        $closed = 'Votre place est fermée';
        $since = $candidature->place_closed_at === null ? '' : ' depuis le '.FrenchText::businessDay($candidature->place_closed_at);
        $noPenalty = "Aucune sanction ne s'applique à votre compte.";
        [$title, $text] = match ($reason) {
            PlaceClosedReason::FaceRenounced => ['Vous avez renoncé à votre place', "{$closed}{$since}. {$noPenalty}"],
            PlaceClosedReason::VisitNotConfirmed => [$closed, self::missedVisit($mission, self::producerName($mission->producer))],
            PlaceClosedReason::ProducerReleased => ['Le Producteur a libéré votre place', "{$closed}{$since}. {$noPenalty}"],
            PlaceClosedReason::ReconfirmExpired => ["Vous n'avez pas confirmé à temps", "{$closed}{$since}. {$noPenalty}"],
            PlaceClosedReason::FaceDeclined => ['Vous avez refusé cette place', "{$closed}{$since}. {$noPenalty}"],
            PlaceClosedReason::VideosNeverFinished => [$closed, 'Le délai pour envoyer vos vidéos est passé.'],
            // Personne ne la lit : ce compte n'existe plus.
            PlaceClosedReason::FaceAccountDeleted => [$closed, 'Votre compte est supprimé.'],
            PlaceClosedReason::ProducerAccountDeleted => [$closed, "Le Producteur a supprimé son compte. {$noPenalty}"],
            PlaceClosedReason::UgcDispute => [$closed, 'Un administrateur a tranché le litige.'],
        };

        return ['title' => $title, 'text' => $text];
    }

    /** « Vous n'avez pas confirmé de passage chez Nala avant le 5 janvier, fin de la période de validité. » */
    public static function missedVisit(Mission $mission, string $producer): string
    {
        // À domicile, c'est le Producteur qui passe.
        $visit = UgcPrestation::isAtFaceHome($mission)
            ? 'le passage '.($producer !== '' ? FrenchText::of($producer) : 'du Producteur')
            : 'de passage chez '.($producer ?: 'le Producteur');
        $lastDay = $mission->validity_ends_on === null ? '' : FrenchText::day($mission->validity_ends_on);

        return "Vous n'avez pas confirmé {$visit} avant le {$lastDay}, fin de la période de validité.";
    }

    /** Vide pour un compte supprimé : la phrase nomme alors le rôle. */
    private static function producerName(?Producer $producer): string
    {
        return $producer === null || $producer->anonymized_at !== null ? '' : trim((string) $producer->display_name);
    }

    private static function reason(Candidature $candidature): ?PlaceClosedReason
    {
        return PlaceClosedReason::tryFrom((string) $candidature->place_closed_reason);
    }

    /**
     * Ce que devient une place libérée de cette mission, la même phrase pour toutes : rouverte jusqu'à la date
     * limite, ou fermée parce que cette date est passée. Null si toutes les places sont reprises, ou si le
     * Producteur a clôturé la mission lui-même. À poser une fois par liste (attribut `place_reopening`).
     *
     * @return array{text: string, is_open: bool}|null
     */
    public static function reopening(Mission $mission): ?array
    {
        $openUntil = $mission->freePlaceOpenUntil();
        if ($openUntil !== null) {
            return ['text' => "Place rouverte aux candidatures jusqu'au ".FrenchText::day($openUntil), 'is_open' => true];
        }

        $deadlinePassed = $mission->date_limite_candidature !== null
            && $mission->date_limite_candidature->toDateString() < Mission::businessToday();

        return $deadlinePassed && $mission->engagedCandidaturesCount() < $mission->nombre_faces_voulu
            ? ['text' => "Clôture des candidatures passée\u{00A0}: la place reste fermée", 'is_open' => false]
            : null;
    }
}
