<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;

/**
 * La Face d'un deal UGC telle qu'une phrase la nomme. Un compte supprimé porte le nom « Utilisateur
 * supprimé » : il n'entre dans aucune phrase, qui dit alors « la Face ».
 */
final class UgcDealFace
{
    /** Nom affichable ; '' sans nom ou si le compte est supprimé. */
    public static function name(Booking|Candidature $deal): string
    {
        return self::isDeleted($deal) ? '' : trim((string) self::profile($deal)?->display_name);
    }

    public static function isDeleted(Booking|Candidature $deal): bool
    {
        return self::profile($deal)?->anonymized_at !== null
            || ($deal instanceof Booking && $deal->face?->hasAnonymizedEmail() === true);
    }

    /** bookings.face_id = users.id ; candidatures.face_id = faces.id. */
    private static function profile(Booking|Candidature $deal): ?Face
    {
        $profile = $deal instanceof Booking ? $deal->face?->userable : $deal->face;

        return $profile instanceof Face ? $profile : null;
    }
}
