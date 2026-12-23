<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\PrestationLocation;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Mission;

/**
 * Ce que la Face lit, dans les messages du serveur, sur la date jusqu'à laquelle renoncer à une place de mission
 * prestation, et sur ce que coûte une absence ensuite. Miroir de prestationPlace.ts et PrestationConfirmCard.vue.
 */
final class PrestationRenounceText
{
    /**
     * Place à confirmer, dans l'app et en push : l'échéance, puis le dernier jour pour renoncer ou l'avertissement.
     * Tient dans un push (140 caractères), sans coupure. Null pour un produit.
     */
    public static function toConfirm(Candidature $candidature): ?string
    {
        $terms = $candidature->mission?->isPrestation() === true ? $candidature->renounceTerms() : null;
        $deadline = $candidature->reconfirmDeadline();
        if ($terms === null || $deadline === null) {
            return null;
        }

        $before = FrenchText::businessDay($deadline).' à '.Booking::formatForBusiness($deadline, 'H:i');

        return $terms['without_penalty']
            ? "Candidature acceptée\u{00A0}: confirmez votre place avant le {$before}. Vous pouvez renoncer sans sanction jusqu'au ".self::lastDay($candidature->mission).'.'
            : "Confirmez votre place avant le {$before}. Vous ne pourrez plus y renoncer sans sanction\u{00A0}: sans passage, UGC suspendu ".self::suspensionDays().'.';
    }

    /** La même chose en entier, pour l'e-mail. Null pour un produit. */
    public static function terms(Candidature $candidature): ?string
    {
        $mission = $candidature->mission;
        $terms = $mission?->isPrestation() === true ? $candidature->renounceTerms() : null;
        if ($terms === null) {
            return null;
        }

        return $terms['without_penalty']
            ? "Vous pouvez renoncer sans sanction jusqu'au ".self::lastDay($mission).'. '
                ."Après cette date, sans passage confirmé, votre accès aux missions UGC est suspendu ".self::suspensionDays().'.'
            : self::tooLate($mission, confirming: true);
    }

    /**
     * Date passée : ce que coûte une absence. À domicile, c'est le Producteur qui vient : la Face ne lit jamais
     * « si vous ne venez pas ».
     *
     * @param  bool  $confirming  la Face n'a pas encore confirmé sa place
     */
    public static function tooLate(Mission $mission, bool $confirming = false): string
    {
        $absence = match (true) {
            $mission->prestation_location === PrestationLocation::AtFaceHome => $confirming
                ? "Si vous confirmez votre place et qu'aucun passage n'est confirmé"
                : "Si aucun passage n'est confirmé",
            $confirming => 'Si vous confirmez et ne venez pas',
            default => 'Si vous ne venez pas',
        };

        return 'La date pour renoncer sans sanction était le '.self::lastDay($mission).'. '
            ."{$absence} avant le ".FrenchText::day($mission->validity_ends_on).', votre accès aux missions UGC est suspendu '.self::suspensionDays().'.';
    }

    public static function suspensionDays(): string
    {
        return (int) config('ugc.suspension_days')."\u{00A0}jours";
    }

    private static function lastDay(Mission $mission): string
    {
        return FrenchText::day($mission->lastRenounceDay());
    }
}
