<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use App\Models\Face;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lot 1 : le pays de résidence est public (vignette du listing), les tailles
 * de vêtement ne le sont jamais (listing et profil public).
 */
class ClothingSizesAndCountryExposureTest extends TestCase
{
    use RefreshDatabase;

    private const SIZE_KEYS = ['taille_tshirt', 'taille_veste', 'taille_pantalon', 'pointure'];

    public function test_public_listing_carries_pays_and_never_the_clothing_sizes(): void
    {
        Face::factory()->withActiveUser()->create([
            'ville' => 'Abidjan',
            'pays' => "Côte d'Ivoire",
            'taille_tshirt' => 'M',
            'taille_veste' => 'L',
            'taille_pantalon' => 40,
            'pointure' => 42,
        ]);

        $response = $this->getJson('/api/v1/public/faces')->assertOk();

        $this->assertSame("Côte d'Ivoire", $response->json('data.0.pays'));
        foreach (self::SIZE_KEYS as $key) {
            $response->assertJsonMissingPath("data.0.{$key}");
        }
    }

    public function test_public_profile_never_exposes_the_clothing_sizes_to_a_visitor(): void
    {
        $face = Face::factory()->withActiveUser()->create([
            'taille_tshirt' => 'M',
            'taille_veste' => 'L',
            'taille_pantalon' => 40,
            'pointure' => 42,
        ]);

        $response = $this->getJson("/api/v1/public/faces/{$face->username}")->assertOk();

        foreach (self::SIZE_KEYS as $key) {
            $response->assertJsonMissingPath("data.{$key}");
        }
    }
}
