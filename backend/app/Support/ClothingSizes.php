<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Seule source des tailles de vêtement et pointures qu'une Face peut indiquer
 * (validation, API, écran).
 */
final class ClothingSizes
{
    /** @var list<string> */
    public const TOPS = ['XS', 'S', 'M', 'L', 'XL', '2XL', '3XL'];

    public const PANTS_MIN = 34;

    public const PANTS_MAX = 56;

    public const SHOE_MIN = 35;

    public const SHOE_MAX = 48;

    /**
     * Pantalon EU, tailles paires de 34 à 56.
     *
     * @return list<int>
     */
    public static function pants(): array
    {
        return range(self::PANTS_MIN, self::PANTS_MAX, 2);
    }

    /**
     * Pointure EU, entières de 35 à 48.
     *
     * @return list<int>
     */
    public static function shoes(): array
    {
        return range(self::SHOE_MIN, self::SHOE_MAX);
    }

    /**
     * @return array{tshirt: list<string>, veste: list<string>, pantalon: list<int>, pointure: list<int>}
     */
    public static function options(): array
    {
        return [
            'tshirt' => self::TOPS,
            'veste' => self::TOPS,
            'pantalon' => self::pants(),
            'pointure' => self::shoes(),
        ];
    }
}
