<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\MissionStatus;
use App\Enums\MissionType;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Referme les missions UGC publiées dont la commission est rendue, ou en cours de remboursement :
 * elles avaient pu être rouvertes gratuitement (Mission::commissionGivenBack l'interdit désormais).
 * Aucun argent ne bouge. Rejouable : ne touche que les missions encore publiées.
 */
final class CommissionGivenBackMissionsClosure
{
    /** @return int nombre de missions refermées */
    public static function run(): int
    {
        return DB::table('missions')
            ->where('type_mission', MissionType::Ugc->value)
            ->where('status', MissionStatus::Published->value)
            ->where(fn (Builder $givenBack) => $givenBack
                ->whereNotNull('commission_refund_requested_at')
                ->orWhereNotNull('commission_refunded_at'))
            ->update(['status' => MissionStatus::Closed->value, 'updated_at' => now()]);
    }
}
