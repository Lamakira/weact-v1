<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\CandidatureStatus;
use App\Enums\MissionType;
use App\Models\Candidature;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Reprise de `candidatures.confirmed_at` pour les confirmations d'avant la colonne. Une candidature de
 * mission UGC a été confirmée si son statut le dit, si un produit lui a été envoyé, ou si la Face a signé
 * son autorisation d'image (signature faite à la confirmation). Rejouable : ne touche que les dates vides.
 */
final class CandidatureConfirmationBackfill
{
    /** @return int nombre de candidatures datées */
    public static function run(int $chunk = 500): int
    {
        $dated = 0;

        DB::table('candidatures as c')
            ->join('missions as m', 'm.id', '=', 'c.mission_id')
            ->leftJoin('image_contracts as i', 'i.candidature_id', '=', 'c.id')
            ->leftJoin('shipments as s', fn ($join) => $join
                ->on('s.owner_id', '=', 'c.id')
                ->where('s.owner_type', (new Candidature)->getMorphClass()))
            ->where('m.type_mission', MissionType::Ugc->value)
            ->whereNull('c.confirmed_at')
            ->where(fn (Builder $proof) => $proof
                ->whereIn('c.status', [
                    CandidatureStatus::Confirmed->value,
                    CandidatureStatus::InProgress->value,
                    CandidatureStatus::Completed->value,
                ])
                ->orWhereNotNull('s.id')
                ->orWhereNotNull('i.face_signed_at'))
            ->select(['c.id', 'c.updated_at', 'c.created_at', 'i.face_signed_at', 's.shipped_at'])
            ->chunkById($chunk, function ($rows) use (&$dated): void {
                foreach ($rows as $row) {
                    $dated += DB::table('candidatures')
                        ->where('id', $row->id)
                        ->whereNull('confirmed_at')
                        ->update(['confirmed_at' => $row->face_signed_at ?? $row->shipped_at ?? $row->updated_at ?? $row->created_at ?? now()]);
                }
            }, 'c.id', 'id');

        return $dated;
    }
}
