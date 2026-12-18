<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Signalement de fiabilité (#317) : ouvert par un « Non » de la Face, classé une fois pour toutes
 * par l'admin. Seul un écart prouvé compte contre le Producteur (#318).
 */
enum ReliabilityReportStatus: string
{
    case Open = 'open';
    case Proven = 'proven';
    case NotProven = 'not_proven';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'À classer',
            self::Proven => 'Écart prouvé',
            self::NotProven => 'Écart non prouvé',
        };
    }

    /**
     * Les deux conclusions possibles de l'admin.
     *
     * @return list<string>
     */
    public static function decisions(): array
    {
        return [self::Proven->value, self::NotProven->value];
    }
}
