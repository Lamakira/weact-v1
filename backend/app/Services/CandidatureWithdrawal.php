<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CandidatureStatus;
use App\Models\Candidature;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Retire une candidature en attente à la place de la Face (suspension UGC, compte supprimé) et
 * prévient le Producteur par une notification NEUTRE : la raison n'est jamais révélée. Pas d'e-mail.
 */
final class CandidatureWithdrawal
{
    /** @return bool faux si la candidature n'était plus en attente */
    public function withdraw(Candidature $candidature): bool
    {
        $cancelled = DB::transaction(function () use ($candidature): bool {
            /** @var Candidature $locked */
            $locked = Candidature::query()->lockForUpdate()->findOrFail($candidature->id);
            if ($locked->status !== CandidatureStatus::Pending) {
                return false;
            }

            $locked->update(['status' => CandidatureStatus::Cancelled]);

            return true;
        });

        $mission = $candidature->mission;

        if (! $cancelled || $mission === null) {
            return $cancelled;
        }

        $producerUserId = User::where('userable_type', Producer::class)
            ->where('userable_id', $mission->producer_id)
            ->value('id');

        if ($producerUserId) {
            Notification::create([
                'user_id' => $producerUserId,
                'type' => 'candidature_withdrawn_unavailable',
                'data' => [
                    'message' => "Une candidature à votre mission « {$mission->titre} » n'est plus disponible.",
                    'mission_id' => $mission->id,
                    'url' => "/producer/missions/{$mission->uuid}?tab=candidatures",
                ],
            ]);
        }

        return true;
    }
}
