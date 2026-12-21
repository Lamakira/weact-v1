<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Enums\MissionType;
use App\Models\Mission;
use App\Services\FreedPlaceService;
use App\Services\MissionSummaryService;
use App\Support\DateChangePayload;

trait LoadsProducerMissionDetail
{
    /**
     * Attributs de détail Producteur partagés par show, addPlaces et le renvoi d'une demande à vérifier (places libérées,
     * résumé du cycle de vie, can_complete, has_paid_payment, can_add_places).
     */
    private function loadDetailAttributes(Mission $mission, FreedPlaceService $freedPlaces, MissionSummaryService $summaries): void
    {
        // Lot B4 : places libérées (détail seulement : pas de requête par ligne sur les listes).
        $freedCount = FreedPlaceService::pendingFreedEntries($mission)->count();
        $mission->setAttribute('freed_places_count', $freedCount);
        $mission->setAttribute('can_replace_freed_place', $freedPlaces->canReplaceNow($mission, $freedCount));

        // Lot C1 : résumé du cycle de vie (barre d'étapes), détail Producer uniquement.
        $mission->loadProducerFacts()->load(['producer', 'productPhotos']);
        // Preuve de prix (#315) : UGC seulement, aucune requête de plus pour une mission standard.
        if ($mission->type_mission === MissionType::Ugc) {
            $mission->load('priceProofs');
        }
        if (config('image_contracts.enabled')) {
            $mission->load('imageTerms');
        }
        $summary = $summaries->summarize($mission, $freedCount);
        $mission->setAttribute('summary', $summary);
        // Valeurs déjà connues du résumé : évitent de refaire completionBlocker() et l'existence du paiement.
        $mission->setAttribute('can_complete', $mission->hasCompletableStatus() && $summary['completion_blocker'] === null);
        $mission->setAttribute('has_paid_payment', $summary['payment']['status'] === 'paid');
        $mission->setAttribute('can_add_places', $mission->canAddPlaces());
        // Changement de date (détail seulement : pas de requête par ligne sur les listes).
        $mission->setAttribute('date_change', DateChangePayload::forProducer($mission));
    }
}
