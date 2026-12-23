<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Models\Mission;
use App\Models\Producer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Aucune route ne crée encore une mission prestation (#332) : une requête qui porte la nature et ses
 * champs les voit ignorés, à la création comme à la modification. La création s'ouvre avec #333 ; la
 * modification d'une mission standard, jamais.
 */
class MissionPrestationFieldsIgnoredTest extends TestCase
{
    use RefreshDatabase;

    private const PRESTATION_INPUT = [
        'ugc_nature' => 'prestation',
        'prestation_description' => 'Nettoyage, gommage, masque et massage du visage.',
        'prestation_location' => 'on_site',
        'prestation_address' => 'Rue 12.104, Haie Vive, Cotonou',
        'validity_starts_on' => '2026-12-24',
        'validity_ends_on' => '2027-01-05',
    ];

    private User $producerUser;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-22 10:00:00');
        Storage::fake('public');
        Storage::fake('local');
        Queue::fake();

        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => Producer::factory()->create()->id,
        ]);
    }

    /** Les six colonnes, lues en base : la réponse de l'API ne les montre pas encore. */
    private function assertStillAProduct(int $missionId): void
    {
        $row = (array) DB::table('missions')->find($missionId);

        $this->assertSame([
            'ugc_nature' => 'product',
            'prestation_description' => null,
            'prestation_location' => null,
            'prestation_address' => null,
            'validity_starts_on' => null,
            'validity_ends_on' => null,
        ], array_intersect_key($row, self::PRESTATION_INPUT));
    }

    public function test_creating_a_ugc_mission_ignores_the_prestation_fields(): void
    {
        $this->actingAs($this->producerUser)->post('/api/v1/producer/missions', [
            'titre' => 'Unboxing du coffret Karité',
            'description' => 'Nous cherchons des Faces pour un unboxing et un avis.',
            'profil_recherche' => 'Faces lifestyle, lumière naturelle',
            'date_limite_candidature' => '2026-12-29',
            'nombre_faces_voulu' => 2,
            'type_mission' => 'ugc',
            'genre_voulu' => 'femme',
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 20000,
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
            'price_proof_links' => ['https://boutique.example.com/karite'],
            ...self::PRESTATION_INPUT,
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->assertStillAProduct(Mission::query()->sole()->id);
    }

    public function test_creating_a_standard_mission_ignores_the_prestation_fields(): void
    {
        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', [...$this->standardInput(), ...self::PRESTATION_INPUT])
            ->assertCreated();

        $this->assertStillAProduct(Mission::query()->sole()->id);
    }

    public function test_updating_a_standard_mission_ignores_the_prestation_fields(): void
    {
        $mission = Mission::factory()->published()->create([
            'producer_id' => $this->producerUser->userable_id,
            'date_tournage' => '2027-02-10',
            'date_limite_candidature' => '2027-01-20',
        ]);

        $this->actingAs($this->producerUser)
            ->putJson("/api/v1/producer/missions/{$mission->uuid}", [...$this->standardInput(), ...self::PRESTATION_INPUT])
            ->assertOk()
            ->assertJsonPath('data.titre', 'Défilé de la rentrée');

        $this->assertStillAProduct($mission->id);
    }

    /** @return array<string, mixed> */
    private function standardInput(): array
    {
        return [
            'titre' => 'Défilé de la rentrée',
            'description' => 'Défilé de prêt-à-porter, deux passages.',
            'date_tournage' => '2027-02-15',
            'profil_recherche' => 'Mannequins à l\'aise sur un podium',
            'budget' => 200000,
            'date_limite_candidature' => '2027-01-25',
            'nombre_faces_voulu' => 3,
            'type_mission' => 'film',
            'genre_voulu' => 'tous',
            'lieu' => 'Cotonou',
            'duree' => '1 jour',
        ];
    }
}
