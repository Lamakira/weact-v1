<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Models\Candidature;
use App\Models\UgcDispute;
use App\Models\User;

/**
 * Effacement des messages de litige (données personnelles de leur auteur). La ligne, la
 * décision, le motif de l'admin et l'argent restent : seul `message` passe à null.
 *
 * Écrit hors UgcDisputeService volontairement : il ne touche ni au statut ni à l'argent.
 */
final class UgcDisputeErasure
{
    /**
     * Messages écrits par une personne dont le compte est supprimé (AccountErasure).
     */
    public static function messagesWrittenBy(User $user): void
    {
        UgcDispute::query()->where('opened_by_user_id', $user->id)->update(['message' => null]);
    }

    /**
     * Messages des deux parties d'un deal qui disparaît : la ligne reste orpheline, sans texte.
     */
    public static function messagesOfDeal(Candidature $deal): void
    {
        $deal->ugcDisputes()->update(['message' => null]);
    }
}
