<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Support\PrestationRenounceText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Le front écrit deux durées du serveur dans ses phrases (#330). Changer la configuration sans changer le
 * front annoncerait une fausse durée à la Face : ce test lit la constante dans le fichier du front.
 */
class UgcFrontConstantsTest extends TestCase
{
    private const FRONT_FILE = '../frontend/src/components/ugc/prestationPeriod.ts';

    /** @return array<string, array{string, string}> */
    public static function constants(): array
    {
        return [
            'durée d\'une suspension UGC' => ['UGC_SUSPENSION_DAYS', 'ugc.suspension_days'],
            'marge avant la fin de la période' => ['PRESTATION_APPLICATION_MARGIN_DAYS', 'ugc.mission_prestation.application_margin_days'],
        ];
    }

    #[DataProvider('constants')]
    public function test_the_front_constant_is_the_configured_value(string $constant, string $key): void
    {
        $path = base_path(self::FRONT_FILE);
        $this->assertFileExists($path);
        $this->assertSame(
            1,
            preg_match('/^export const '.$constant.' = (\d+)$/m', (string) file_get_contents($path), $found),
            "{$constant} doit rester une constante simple de ".self::FRONT_FILE,
        );

        $this->assertSame(config($key), (int) $found[1], "Mettre à jour {$constant} dans ".self::FRONT_FILE);
    }

    /** Une durée réécrite à la main échapperait à la constante. */
    public function test_no_front_sentence_writes_the_suspension_length_by_hand(): void
    {
        $byHand = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('../frontend/src'), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = (string) $file;
            if (! preg_match('/\.(vue|ts)$/', $path) || str_contains($path, '__tests__')) {
                continue;
            }
            if (preg_match('/suspendue?s?(\s|&nbsp;|\\\\u00A0)+\d+/iu', (string) file_get_contents($path)) === 1) {
                $byHand[] = $path;
            }
        }

        $this->assertSame([], $byHand);
    }

    public function test_the_server_writes_the_configured_length(): void
    {
        config(['ugc.suspension_days' => 5]);

        $this->assertSame("5\u{00A0}jours", PrestationRenounceText::suspensionDays());
        foreach (['app/Services/Ugc/UgcDisputeNotices.php', 'app/Services/Ugc/UgcDisputeOptions.php'] as $file) {
            $this->assertDoesNotMatchRegularExpression('/suspendue? \d/u', (string) file_get_contents(base_path($file)), $file);
        }
    }
}
