<?php

declare(strict_types=1);

namespace App\Enums;

/** Forme d'une preuve de prix (#315) : fichier (photo ou PDF) ou lien public. */
enum PriceProofKind: string
{
    case File = 'file';
    case Link = 'link';
}
