<?php

declare(strict_types=1);

namespace App\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Profil (Face ou Producteur) dont le compte peut être supprimé, donc anonymisé. `anonymized_at`
 * est posé par AccountErasure ; c'est le seul repère d'un profil sans compte utilisateur.
 *
 * @mixin \Illuminate\Database\Eloquent\Model
 */
trait HasAnonymization
{
    /**
     * Sans les comptes supprimés. Même règle que User::isDeletedProfile, à modifier ensemble : la
     * date, ou l'adresse anonymisée du compte. À appliquer aux listes et aux totaux, jamais en scope
     * global : les bookings et missions d'un compte supprimé doivent encore lire son profil.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWithoutDeletedAccounts(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('anonymized_at'))
            ->whereDoesntHave('user', fn (Builder $user) => $user->scopes('deletedAccounts'));
    }

    /**
     * Les comptes supprimés seulement : l'inverse exact de withoutDeletedAccounts.
     *
     * @param  Builder<static>  $query
     */
    public function scopeDeletedAccounts(Builder $query): void
    {
        $query->where(fn (Builder $deleted) => $deleted
            ->whereNotNull($this->qualifyColumn('anonymized_at'))
            ->orWhereHas('user', fn (Builder $user) => $user->scopes('deletedAccounts')));
    }
}
