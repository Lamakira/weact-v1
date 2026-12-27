<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\FrenchText;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class FrenchTextTest extends TestCase
{
    public function test_first_day_of_the_month_is_written_1er(): void
    {
        $this->assertSame('1er janvier', FrenchText::day(CarbonImmutable::parse('2027-01-01')));
        $this->assertSame('1er janvier 2027', FrenchText::dayWithYear(CarbonImmutable::parse('2027-01-01')));
        $this->assertSame('11 janvier 2027', FrenchText::dayWithYear(CarbonImmutable::parse('2027-01-11')));
    }

    /** Une date écrite à la main perd le « 1er » : les textes UGC passent tous par FrenchText. */
    public function test_ugc_texts_never_format_a_day_by_hand(): void
    {
        $app = dirname(__DIR__, 3).'/app';
        $files = array_merge(
            glob($app.'/Services/Ugc/*.php') ?: [],
            glob($app.'/Listeners/Ugc/*.php') ?: [],
            glob($app.'/Services/Account/*.php') ?: [],
            glob($app.'/Http/Controllers/Api/V1/*/Ugc*.php') ?: [],
        );
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression("/translatedFormat\\('j F/", (string) file_get_contents($file), basename($file));
        }
    }
}
