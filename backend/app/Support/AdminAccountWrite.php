<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\AccountDeletedException;
use App\Models\Face;
use App\Models\Producer;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Passage obligé des écritures de l'admin sur une fiche, son compte ou son abonnement : un compte
 * supprimé ne se modifie plus. La décision est prise sous le verrou qu'AccountErasure prend aussi
 * (la ligne `users`, ou le profil sans compte), donc une suppression simultanée n'est jamais défaite.
 */
final class AdminAccountWrite
{
    /**
     * @template T
     *
     * @param  \Closure(): T  $write  Rejouée si la base annule l'essai : elle relit ce qu'elle modifie
     * @return T
     *
     * @throws AccountDeletedException
     */
    public static function run(Face|Producer $profile, \Closure $write): mixed
    {
        return DB::transaction(function () use ($profile, $write): mixed {
            if (User::isDeletedProfile($profile::class, $profile->id, lock: true)) {
                throw new AccountDeletedException;
            }

            return $write();
            // Trois essais : le webhook d'abonnement verrouille l'abonnement puis l'utilisateur, l'inverse d'ici.
        }, 3);
    }
}
