<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Petits accords de français partagés par les textes écrits par le serveur.
 */
final class FrenchText
{
    /** « de Nala », « d'Aïcha » : élision devant une voyelle (ni h ni y, trop souvent prononcés). */
    public static function of(string $name): string
    {
        return (preg_match('/^[aàâäeéèêëiîïoôöuùûüœæ]/iu', $name) === 1 ? "d'" : 'de ').$name;
    }

    /** « 1er janvier », « 5 janvier » : jour de calendrier, sans conversion de fuseau. */
    public static function day(CarbonInterface $date): string
    {
        $date = $date->copy()->locale('fr');

        return ($date->day === 1 ? '1er' : (string) $date->day).$date->translatedFormat(' F');
    }

    /** « 1er janvier 2027 » : jour de calendrier, sans conversion de fuseau. */
    public static function dayWithYear(CarbonInterface $date): string
    {
        return self::day($date).' '.$date->year;
    }

    /** Le même jour pour un instant enregistré en UTC, lu au Bénin. */
    public static function businessDay(CarbonInterface $instant): string
    {
        return self::day($instant->copy()->setTimezone((string) config('app.business_timezone')));
    }
}
