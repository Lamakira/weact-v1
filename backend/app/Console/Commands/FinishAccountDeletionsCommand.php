<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Face;
use App\Models\Producer;
use App\Services\Account\AccountErasure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Termine les suppressions de compte restées en chemin (AccountErasure::resume). Passe sur tous les
 * comptes supprimés : rien ne dit d'avance lequel a été interrompu, et un compte fini ne change pas.
 */
class FinishAccountDeletionsCommand extends Command
{
    protected $signature = 'accounts:finish-deletions';

    protected $description = 'Efface les fichiers restants des comptes supprimés et ferme ce qu\'ils laissaient en attente (idempotent)';

    public function handle(AccountErasure $erasure): int
    {
        $checked = 0;
        $unfinished = [];

        foreach ([Face::class, Producer::class] as $type) {
            $type::query()->deletedAccounts()->chunkById(100, function ($profiles) use ($erasure, $type, &$checked, &$unfinished): void {
                foreach ($profiles as $profile) {
                    $checked++;

                    try {
                        $failures = $erasure->resume($profile);
                    } catch (Throwable $e) {
                        $failures = [$e::class];
                    }

                    if ($failures !== []) {
                        $unfinished[] = ['type' => $type, 'id' => $profile->id, 'restes' => $failures];
                    }
                }
            });
        }

        if ($unfinished !== []) {
            Log::critical('Suppression de compte : des données restent, à effacer à la main', ['comptes' => $unfinished]);
        }

        $this->info(sprintf('%d compte(s) supprimé(s) vérifié(s), %d à reprendre.', $checked, count($unfinished)));

        return $unfinished === [] ? self::SUCCESS : self::FAILURE;
    }
}
