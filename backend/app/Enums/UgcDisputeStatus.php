<?php

declare(strict_types=1);

namespace App\Enums;

enum UgcDisputeStatus: string
{
    case Open = 'open';
    case Resolved = 'resolved';
    case Withdrawn = 'withdrawn';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Litige ouvert',
            self::Resolved => 'Litige tranché',
            self::Withdrawn => 'Litige retiré',
        };
    }
}
