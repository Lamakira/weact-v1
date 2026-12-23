<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\CandidatureStatus;
use App\Enums\UgcSuspensionReason;
use App\Models\Candidature;
use App\Models\Mission;
use App\Services\MissionPaymentService;

/**
 * Ce que le Producteur lit d'une place prestation close (#341), d'après la raison enregistrée à sa clôture
 * (`candidatures.place_closed_reason`). Sa propre phrase par raison, jamais la raison brute : il n'apprend ni
 * qu'une Face est suspendue, ni qu'elle a supprimé son compte.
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
        if ($candidature->status !== CandidatureStatus::Cancelled
            || ($candidature->accepted_at === null && $candidature->place_closed_reason === null)) {
            return null;
        }

        $on = $candidature->place_closed_at === null ? '' : ' le '.FrenchText::businessDay($candidature->place_closed_at);
        [$kind, $text] = match ($candidature->place_closed_reason) {
            'ugc_face_renounced' => ['renounced', "A renoncé{$on}"],
            UgcSuspensionReason::VisitNotConfirmed->value => ['no_visit', "N'a pas confirmé de passage avant la fin de la période"],
            'producer_released' => ['released', "Vous avez libéré cette place{$on}"],
            'reconfirm_window_expired' => ['not_confirmed', "N'a pas confirmé sa place à temps"],
            'ugc_face_declined' => ['declined', "A refusé la place{$on}"],
            'late_completion_window_passed' => ['videos_missing', "N'a pas terminé ses vidéos"],
            MissionPaymentService::FACE_ACCOUNT_DELETED => ['unavailable', "N'est plus disponible"],
            'ugc_dispute' => ['dispute', "Fermée après un litige{$on}"],
            default => ['other', null],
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
