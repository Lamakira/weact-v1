<?php

declare(strict_types=1);

namespace App\Enums;

/** Où se passe la prestation d'un booking ou d'une mission UGC (#319, #332) : chez le Producteur, ou au domicile de la Face. */
enum PrestationLocation: string
{
    case OnSite = 'on_site';
    case AtFaceHome = 'at_face_home';

    public function label(): string
    {
        return match ($this) {
            self::OnSite => 'Sur place',
            self::AtFaceHome => 'À domicile',
        };
    }
}
