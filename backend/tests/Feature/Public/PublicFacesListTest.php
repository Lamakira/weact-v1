<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use App\Enums\FaceCategory;
use App\Enums\FaceNiche;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Producer;
use App\Models\User;
use App\Services\FaceListingRankingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PublicFacesListTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_paginated_list_of_faces_without_authentication(): void
    {
        // Create test faces with users
        for ($i = 0; $i < 20; $i++) {
            $face = Face::factory()->create(['is_available' => true]);
            User::factory()->create([
                'userable_type' => Face::class,
                'userable_id' => $face->id,
            ]);
        }

        $response = $this->getJson('/api/v1/public/faces');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'username',
                        'prenom',
                        'ville',
                        'categories',
                        'is_available',
                        'profile_photo_thumbnail_url',
                        'average_rating',
                        'has_elite_badge',
                    ],
                ],
                'meta' => [
                    'current_page',
                    'last_page',
                    'per_page',
                    'total',
                ],
                'message',
            ]);

        // Default pagination is 16 items (full grid rows, commit 55895ef9)
        $this->assertEquals(16, $response->json('meta.per_page'));
        $this->assertCount(16, $response->json('data'));
        $this->assertEquals(20, $response->json('meta.total'));
    }

    public function test_only_includes_public_safe_fields_in_response(): void
    {
        $face = Face::factory()->create([
            'nom' => 'TestNom',
            'prenom' => 'TestPrenom',
            'username' => 'testuser',
            'bio' => 'This is a bio',
            'tarif_horaire' => 50000,
            'tarif_journalier' => 200000,
            'ville' => 'Cotonou',
            'pays' => 'Bénin',
            'is_available' => true,
            'categories' => [FaceCategory::ACTEUR->value],
        ]);

        User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);

        $response = $this->getJson('/api/v1/public/faces');

        $response->assertOk();

        $faceData = $response->json('data.0');

        // Should include public fields
        $this->assertArrayHasKey('id', $faceData);
        $this->assertArrayHasKey('prenom', $faceData);
        $this->assertArrayHasKey('ville', $faceData);
        // Lot 1 (#256) : le pays de résidence est public, la vignette l'affiche hors Bénin.
        $this->assertArrayHasKey('pays', $faceData);
        $this->assertArrayHasKey('categories', $faceData);
        $this->assertArrayHasKey('is_available', $faceData);
        $this->assertArrayHasKey('profile_photo_thumbnail_url', $faceData);
        $this->assertArrayHasKey('average_rating', $faceData);

        // nom is now public (needed for search result context)
        $this->assertArrayHasKey('nom', $faceData);

        // username is now public (needed for slug-based URLs)
        $this->assertArrayHasKey('username', $faceData);

        // Should NOT include sensitive fields
        $this->assertArrayNotHasKey('bio', $faceData);
        $this->assertArrayNotHasKey('tarif_horaire', $faceData);
        $this->assertArrayNotHasKey('tarif_journalier', $faceData);
        $this->assertArrayNotHasKey('is_exclusive', $faceData);
        $this->assertArrayNotHasKey('quartier', $faceData);
        $this->assertArrayNotHasKey('whatsapp_number', $faceData);
    }

    public function test_supports_custom_per_page_parameter_with_max_30(): void
    {
        for ($i = 0; $i < 35; $i++) {
            $face = Face::factory()->create(['is_available' => true]);
            User::factory()->create([
                'userable_type' => Face::class,
                'userable_id' => $face->id,
            ]);
        }

        // Request 30 items (max allowed)
        $response = $this->getJson('/api/v1/public/faces?per_page=30');

        $response->assertOk();
        $this->assertEquals(30, $response->json('meta.per_page'));
        $this->assertCount(30, $response->json('data'));

        // Request 50 items (exceeds max 30, returns 422: bounds the public cache keys)
        $this->getJson('/api/v1/public/faces?per_page=50')->assertUnprocessable();
    }

    public function test_per_page_below_the_four_exclusive_places_is_rejected(): void
    {
        // The Exclusivités Élite hold ranks 1 to 4: a smaller page would push
        // some of them to page 2.
        $this->getJson('/api/v1/public/faces?per_page=3')
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'per_page' => 'Le nombre de Faces par page doit être d\'au moins 4.',
            ]);

        $this->getJson('/api/v1/public/faces?per_page=4')->assertOk();
    }

    public function test_supports_page_parameter_for_pagination(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $face = Face::factory()->create(['is_available' => true]);
            User::factory()->create([
                'userable_type' => Face::class,
                'userable_id' => $face->id,
            ]);
        }

        $response = $this->getJson('/api/v1/public/faces?page=2&per_page=15');

        $response->assertOk();
        $this->assertEquals(2, $response->json('meta.current_page'));
        $this->assertCount(5, $response->json('data')); // Remaining 5 items
    }

    public function test_returns_empty_data_array_when_no_faces_exist(): void
    {
        $response = $this->getJson('/api/v1/public/faces');

        $response->assertOk()
            ->assertJson([
                'data' => [],
                'meta' => [
                    'current_page' => 1,
                    'total' => 0,
                ],
            ]);
    }

    public function test_does_not_require_authentication(): void
    {
        $face = Face::factory()->create(['is_available' => true]);
        User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);

        // No auth token, no actingAs - should still work
        $response = $this->getJson('/api/v1/public/faces');

        $response->assertOk();
    }

    public function test_response_includes_correct_data_types(): void
    {
        $face = Face::factory()->create([
            'prenom' => 'Adjoua',
            'ville' => 'Cotonou',
            'categories' => [FaceCategory::ACTEUR->value],
            'is_available' => true,
        ]);

        User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);

        $response = $this->getJson('/api/v1/public/faces');

        $response->assertOk();

        $faceData = $response->json('data.0');

        $this->assertIsString($faceData['id']);
        $this->assertIsString($faceData['prenom']);
        $this->assertIsString($faceData['ville']);
        $this->assertIsArray($faceData['categories']);
        $this->assertIsBool($faceData['is_available']);
    }

    public function test_faces_without_profile_photo_have_null_thumbnail_url(): void
    {
        $face = Face::factory()->create([
            'profile_photo' => null,
            'profile_photo_thumbnail' => null,
            'is_available' => true,
        ]);

        User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);

        $response = $this->getJson('/api/v1/public/faces');

        $response->assertOk();

        $faceData = $response->json('data.0');
        $this->assertNull($faceData['profile_photo_thumbnail_url']);
    }

    public function test_success_message_is_returned(): void
    {
        $face = Face::factory()->create(['is_available' => true]);
        User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);

        $response = $this->getJson('/api/v1/public/faces');

        $response->assertOk();
        $this->assertNotEmpty($response->json('message'));
    }

    // ─── Filter Tests ─────────────────────────────────────────────────

    public function test_filters_faces_by_categorie(): void
    {
        $acteur = Face::factory()->create(['categories' => [FaceCategory::ACTEUR->value]]);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $acteur->id]);

        $mannequin = Face::factory()->create(['categories' => [FaceCategory::MANNEQUIN->value]]);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $mannequin->id]);

        $response = $this->getJson('/api/v1/public/faces?categorie=acteur');

        $response->assertOk();
        $this->assertEquals(1, $response->json('meta.total'));
        $this->assertEquals($acteur->uuid, $response->json('data.0.id'));
    }

    public function test_filters_faces_by_niche(): void
    {
        $beaute = Face::factory()->create(['niches' => [FaceNiche::BEAUTE->value]]);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $beaute->id]);

        $mode = Face::factory()->create(['niches' => [FaceNiche::MODE->value]]);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $mode->id]);

        $response = $this->getJson('/api/v1/public/faces?niche=beaute');

        $response->assertOk();
        $this->assertEquals(1, $response->json('meta.total'));
        $this->assertEquals($beaute->uuid, $response->json('data.0.id'));
    }

    public function test_filters_faces_by_ville_exact_match(): void
    {
        $cotonou = Face::factory()->create(['ville' => 'Cotonou']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $cotonou->id]);

        $parakou = Face::factory()->create(['ville' => 'Parakou']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $parakou->id]);

        $response = $this->getJson('/api/v1/public/faces?ville=Cotonou');

        $response->assertOk();
        $this->assertEquals(1, $response->json('meta.total'));
        $this->assertEquals($cotonou->uuid, $response->json('data.0.id'));
    }

    public function test_returns_422_for_invalid_ville_filter(): void
    {
        $response = $this->getJson('/api/v1/public/faces?ville=Coto');

        $response->assertUnprocessable();
    }

    public function test_combines_multiple_filters_with_and_logic(): void
    {
        $match = Face::factory()->create([
            'categories' => [FaceCategory::ACTEUR->value],
            'niches' => [FaceNiche::BEAUTE->value],
            'ville' => 'Cotonou',
        ]);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $match->id]);

        $noMatch = Face::factory()->create([
            'categories' => [FaceCategory::ACTEUR->value],
            'niches' => [FaceNiche::MODE->value],
            'ville' => 'Cotonou',
        ]);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $noMatch->id]);

        $response = $this->getJson('/api/v1/public/faces?categorie=acteur&niche=beaute&ville=Cotonou');

        $response->assertOk();
        $this->assertEquals(1, $response->json('meta.total'));
        $this->assertEquals($match->uuid, $response->json('data.0.id'));
    }

    public function test_returns_empty_results_with_non_matching_filters(): void
    {
        $face = Face::factory()->create(['categories' => [FaceCategory::ACTEUR->value]]);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);

        $response = $this->getJson('/api/v1/public/faces?categorie=mannequin');

        $response->assertOk();
        $this->assertEquals(0, $response->json('meta.total'));
        $this->assertEmpty($response->json('data'));
    }

    public function test_returns_422_for_invalid_categorie_filter(): void
    {
        $response = $this->getJson('/api/v1/public/faces?categorie=invalid_value');

        $response->assertUnprocessable();
    }

    public function test_returns_422_for_invalid_niche_filter(): void
    {
        $response = $this->getJson('/api/v1/public/faces?niche=invalid_value');

        $response->assertUnprocessable();
    }

    public function test_pagination_works_with_active_filters(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $face = Face::factory()->create(['categories' => [FaceCategory::ACTEUR->value]]);
            User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);
        }

        // Add a non-matching face
        $other = Face::factory()->create(['categories' => [FaceCategory::MANNEQUIN->value]]);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $other->id]);

        $response = $this->getJson('/api/v1/public/faces?categorie=acteur&per_page=10&page=2');

        $response->assertOk();
        $this->assertEquals(20, $response->json('meta.total'));
        $this->assertEquals(2, $response->json('meta.current_page'));
        $this->assertCount(10, $response->json('data'));
    }

    public function test_no_filters_returns_all_faces(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $face = Face::factory()->create();
            User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);
        }

        $response = $this->getJson('/api/v1/public/faces');

        $response->assertOk();
        $this->assertEquals(5, $response->json('meta.total'));
    }

    // ─── Search Tests ─────────────────────────────────────────────────

    public function test_search_by_prenom_returns_matching_faces(): void
    {
        $adjoua = Face::factory()->create(['prenom' => 'Adjoua']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $adjoua->id]);

        $kofi = Face::factory()->create(['prenom' => 'Kofi']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $kofi->id]);

        $response = $this->getJson('/api/v1/public/faces?search=Adjoua');

        $response->assertOk();
        $this->assertEquals(1, $response->json('meta.total'));
        $this->assertEquals($adjoua->uuid, $response->json('data.0.id'));
    }

    public function test_search_by_nom_does_not_return_the_face(): void
    {
        $face = Face::factory()->create(['nom' => 'Dossou']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);

        $this->getJson('/api/v1/public/faces?search=Dossou')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    // ─── Recherche multi-mots (chaque mot doit correspondre) ─────────

    private function makeMultiNameFace(): Face
    {
        $face = Face::factory()->create([
            'prenom' => 'Epiphanie Nassoudé Martine',
            'nom' => 'Dossou',
            'username' => 'epi_face',
            'bio' => 'Créatrice de contenus',
        ]);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);

        return $face;
    }

    /**
     * @return array<string, string>
     */
    private function producerHeaders(): array
    {
        $user = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => Producer::factory()->create()->id,
        ]);

        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    public function test_search_with_non_contiguous_first_names_finds_the_face(): void
    {
        $face = $this->makeMultiNameFace();

        foreach (['Epiphanie Martine', 'Martine Epiphanie', 'Nassoudé Epiphanie', 'epiphanie   martine'] as $search) {
            $response = $this->getJson('/api/v1/public/faces?search='.urlencode($search));

            $response->assertOk();
            $this->assertEquals(1, $response->json('meta.total'), "Recherche « {$search} »");
            $this->assertEquals($face->uuid, $response->json('data.0.id'));
        }
    }

    public function test_search_with_a_word_absent_from_the_face_excludes_it(): void
    {
        $this->makeMultiNameFace();

        $this->getJson('/api/v1/public/faces?search='.urlencode('Epiphanie Zinsou'))
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_search_words_may_match_different_fields(): void
    {
        $face = $this->makeMultiNameFace();

        $this->getJson('/api/v1/public/faces?search='.urlencode('martine EPI_FACE créatrice'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $face->uuid);
    }

    public function test_search_ignores_words_beyond_the_fifth(): void
    {
        $this->makeMultiNameFace();

        // Le 6e mot (absent de la Face) n'est pas pris en compte.
        $this->getJson('/api/v1/public/faces?search='.urlencode('Epiphanie Martine Nassoudé epi_face créatrice introuvable'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    public function test_producer_finds_a_face_by_last_name_and_by_first_and_last_name(): void
    {
        $face = $this->makeMultiNameFace();
        $headers = $this->producerHeaders();

        foreach (['Dossou', 'Martine Dossou', 'dossou epiphanie'] as $search) {
            $response = $this->getJson('/api/v1/public/faces?search='.urlencode($search), $headers);

            $response->assertOk();
            $this->assertEquals(1, $response->json('meta.total'), "Recherche Producer « {$search} »");
            $this->assertEquals($face->uuid, $response->json('data.0.id'));
        }
    }

    public function test_visitor_cannot_find_a_face_by_last_name(): void
    {
        $this->makeMultiNameFace();

        $this->getJson('/api/v1/public/faces?search=Dossou')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/public/faces?search='.urlencode('Martine Dossou'))->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_face_user_cannot_find_a_face_by_last_name(): void
    {
        $this->makeMultiNameFace();
        $other = Face::factory()->create();
        $otherUser = User::factory()->create(['userable_type' => Face::class, 'userable_id' => $other->id]);

        $this->getJson(
            '/api/v1/public/faces?search=Dossou',
            ['Authorization' => 'Bearer '.$otherUser->createToken('test')->plainTextToken],
        )->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_producer_multiword_search_combines_with_city_category_and_niche_filters(): void
    {
        $attributes = [
            'prenom' => 'Epiphanie Martine',
            'nom' => 'Dossou',
            'categories' => [FaceCategory::ACTEUR->value],
            'niches' => [FaceNiche::BEAUTE->value],
        ];
        $match = Face::factory()->create($attributes + ['ville' => 'Cotonou']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $match->id]);

        $otherCity = Face::factory()->create($attributes + ['ville' => 'Parakou']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $otherCity->id]);

        $response = $this->getJson(
            '/api/v1/public/faces?search='.urlencode('Martine Dossou').'&ville=Cotonou&categorie=acteur&niche=beaute',
            $this->producerHeaders(),
        );

        $response->assertOk();
        $this->assertEquals(1, $response->json('meta.total'));
        $this->assertEquals($match->uuid, $response->json('data.0.id'));
    }

    public function test_multiword_search_does_not_add_queries(): void
    {
        $this->makeMultiNameFace();

        $count = function (string $search): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/public/faces?search='.urlencode($search))->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->assertSame($count('Epiphanie'), $count('Epiphanie Martine Nassoudé epi_face'));
    }

    public function test_search_by_username_returns_matching_faces(): void
    {
        $face = Face::factory()->create(['username' => 'talent_adjoua']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);

        $other = Face::factory()->create(['username' => 'star_kofi']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $other->id]);

        $response = $this->getJson('/api/v1/public/faces?search=talent_adjoua');

        $response->assertOk();
        $this->assertEquals(1, $response->json('meta.total'));
        $this->assertEquals($face->uuid, $response->json('data.0.id'));
    }

    public function test_search_by_bio_keyword_returns_matching_faces(): void
    {
        $face = Face::factory()->create(['bio' => 'Passionnée de beauté et de mode']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);

        $other = Face::factory()->create(['bio' => 'Comédien professionnel']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $other->id]);

        $response = $this->getJson('/api/v1/public/faces?search=beauté');

        $response->assertOk();
        $this->assertEquals(1, $response->json('meta.total'));
        $this->assertEquals($face->uuid, $response->json('data.0.id'));
    }

    public function test_search_is_case_insensitive(): void
    {
        $face = Face::factory()->create(['prenom' => 'Adjoua']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);

        $response = $this->getJson('/api/v1/public/faces?search=adjoua');

        $response->assertOk();
        $this->assertEquals(1, $response->json('meta.total'));
        $this->assertEquals($face->uuid, $response->json('data.0.id'));
    }

    public function test_search_with_partial_match_works(): void
    {
        $face = Face::factory()->create(['prenom' => 'Adjoua']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);

        $response = $this->getJson('/api/v1/public/faces?search=Adj');

        $response->assertOk();
        $this->assertEquals(1, $response->json('meta.total'));
        $this->assertEquals($face->uuid, $response->json('data.0.id'));
    }

    public function test_search_combined_with_category_filter_uses_and_logic(): void
    {
        $match = Face::factory()->create([
            'prenom' => 'Adjoua',
            'categories' => [FaceCategory::ACTEUR->value],
        ]);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $match->id]);

        $nameMatchOnly = Face::factory()->create([
            'prenom' => 'Adjoua',
            'categories' => [FaceCategory::MANNEQUIN->value],
        ]);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $nameMatchOnly->id]);

        $response = $this->getJson('/api/v1/public/faces?search=Adjoua&categorie=acteur');

        $response->assertOk();
        $this->assertEquals(1, $response->json('meta.total'));
        $this->assertEquals($match->uuid, $response->json('data.0.id'));
    }

    public function test_search_with_no_results_returns_empty_array(): void
    {
        $face = Face::factory()->create(['prenom' => 'Kofi']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);

        $response = $this->getJson('/api/v1/public/faces?search=ZZNONEXISTENT');

        $response->assertOk();
        $this->assertEquals(0, $response->json('meta.total'));
        $this->assertEmpty($response->json('data'));
    }

    public function test_search_is_accent_insensitive(): void
    {
        $face = Face::factory()->create(['bio' => 'Passionnée de beauté et de mode']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);

        // Search without accent should match text with accent (utf8mb4_unicode_ci collation)
        $response = $this->getJson('/api/v1/public/faces?search=beaute');

        $response->assertOk();
        $this->assertEquals(1, $response->json('meta.total'));
        $this->assertEquals($face->uuid, $response->json('data.0.id'));
    }

    public function test_search_with_less_than_2_chars_returns_422(): void
    {
        $response = $this->getJson('/api/v1/public/faces?search=A');

        $response->assertUnprocessable();
    }

    public function test_search_with_special_characters_is_safe(): void
    {
        $face = Face::factory()->create(['prenom' => 'Test']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);

        // These should not cause SQL errors - % and _ are escaped
        $response = $this->getJson('/api/v1/public/faces?search=%25test');
        $response->assertOk();

        $response = $this->getJson('/api/v1/public/faces?search=test_injection');
        $response->assertOk();
    }

    public function test_pagination_works_with_active_search(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $face = Face::factory()->create(['prenom' => 'Adjoua']);
            User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);
        }

        // Add a non-matching face
        $other = Face::factory()->create(['prenom' => 'Kofi']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $other->id]);

        $response = $this->getJson('/api/v1/public/faces?search=Adjoua&per_page=10&page=2');

        $response->assertOk();
        $this->assertEquals(20, $response->json('meta.total'));
        $this->assertEquals(2, $response->json('meta.current_page'));
        $this->assertCount(10, $response->json('data'));
    }

    public function test_no_search_param_returns_all_faces_backward_compatible(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $face = Face::factory()->create();
            User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);
        }

        $response = $this->getJson('/api/v1/public/faces');

        $response->assertOk();
        $this->assertEquals(3, $response->json('meta.total'));
    }

    // ─── Response shape ──────────────────────────────

    public function test_public_response_omits_subscription_fields_for_a_subscribed_face(): void
    {
        $face = Face::factory()->create([
            'is_exclusive' => false,
            'profile_photo' => 'p.jpg',
            'profile_photo_thumbnail' => 'p-thumb.jpg',
            'tarif_journalier' => 100000,
        ]);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);
        FaceSubscription::factory()->active()->create(['face_id' => $face->id]);

        $response = $this->getJson('/api/v1/public/faces');
        $response->assertOk();
        $faceData = $response->json('data.0');

        $this->assertArrayNotHasKey('is_exclusive', $faceData);
        $this->assertArrayNotHasKey('is_featured_by_subscription', $faceData);
        $this->assertArrayNotHasKey('subscription_tier', $faceData);
        $this->assertArrayNotHasKey('subscriptions', $faceData);
        $this->assertArrayNotHasKey('active_subscription', $faceData);
    }

    // ─── Materialized Listing Rotation ─────────────────────────────────
    //
    // The controller ORDER BY follows the rank materialized nightly by
    // `faces:rebuild-listing-ranks` (rank IS NULL, rank ASC, id DESC).
    // Tier/rotation SEMANTICS (quotas, WRR, LRU, photo-less) are
    // covered by FaceListingRankingServiceTest and
    // RebuildFaceListingRanksCommandTest; here we prove the controller
    // follows the materialized rank to pick each page, then orders that page
    // by tier (a no-op for ranks seeded without a tier).

    /**
     * Create a Face attached to an active User (publicly listable).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function makeListedFace(array $attributes = []): Face
    {
        return Face::factory()->withActiveUser()->create($attributes);
    }

    /**
     * Seed one ranking generation directly (rank 1 = first array entry).
     * Ranks carry no tier unless $tierByFaceId says so.
     *
     * @param  list<int>  $faceIdsInRankOrder
     * @param  array<int, string>  $tierByFaceId
     */
    private function seedRankGeneration(int $generation, array $faceIdsInRankOrder, ?string $source = null, array $tierByFaceId = []): void
    {
        $rows = [];
        foreach ($faceIdsInRankOrder as $index => $faceId) {
            $rows[] = [
                'generation' => $generation,
                'face_id' => $faceId,
                'rank' => $index + 1,
                'tier' => $tierByFaceId[$faceId] ?? null,
                // NULL by default: a generation with no `source` is not
                // identifiable as the nightly base, which is exactly the state
                // the pre-carousel tests exercise (the filtered path then
                // falls back to MAX(generation)).
                'source' => $source,
            ];
        }

        DB::table('face_listing_ranks')->insert($rows);
    }

    public function test_default_per_page_matches_the_page_one_exposure_window(): void
    {
        $this->makeListedFace();

        $response = $this->getJson('/api/v1/public/faces');

        $response->assertOk();
        // Coupling guard: the rebuild stamps the first PAGE_ONE_WINDOW Faces
        // as "page-1 exposed" BECAUSE that window is the default page size.
        // If the public default per_page ever changes, change both together.
        $this->assertSame(
            FaceListingRankingService::PAGE_ONE_WINDOW,
            $response->json('meta.per_page'),
        );
    }

    public function test_list_order_follows_materialized_rank_after_command_run(): void
    {
        $elite = $this->makeListedFace();
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $elite->id]);
        $pro = $this->makeListedFace();
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $pro->id]);
        $this->makeListedFace();
        $this->makeListedFace(['is_exclusive' => true]);

        $this->artisan('faces:rebuild-listing-ranks')->assertExitCode(0);

        $rankedIds = DB::table('face_listing_ranks')
            ->orderBy('rank')
            ->pluck('face_id');
        $facesById = Face::query()->findMany($rankedIds)->keyBy('id');
        $expected = $rankedIds->map(fn ($id) => $facesById[(int) $id]->uuid)->all();

        $response = $this->getJson('/api/v1/public/faces?per_page=10');

        $response->assertOk();
        $this->assertSame($expected, array_column($response->json('data'), 'id'));
    }

    public function test_list_order_follows_seeded_untiered_rank_regardless_of_profile_attributes(): void
    {
        // Deliberately anti-correlated with every legacy FP-2.6 sort key:
        // the WORST profile (bare, old, not exclusive) gets rank 1, the best
        // (exclusive, photo, tarif, newest) gets rank 3. Rank must win.
        $bare = $this->makeListedFace([
            'is_exclusive' => false,
            'profile_photo' => null,
            'profile_photo_thumbnail' => null,
            'tarif_journalier' => null,
            'created_at' => now()->subDays(5),
        ]);
        $middle = $this->makeListedFace([
            'profile_photo' => 'photo.jpg',
            'profile_photo_thumbnail' => 'photo-thumb.jpg',
            'created_at' => now()->subDays(2),
        ]);
        $best = $this->makeListedFace([
            'is_exclusive' => true,
            'profile_photo' => 'best.jpg',
            'profile_photo_thumbnail' => 'best-thumb.jpg',
            'tarif_journalier' => 120000,
            'created_at' => now()->subHour(),
        ]);
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $best->id]);

        $this->seedRankGeneration(1, [$bare->id, $middle->id, $best->id]);

        $response = $this->getJson('/api/v1/public/faces?per_page=10');

        $response->assertOk();
        $this->assertSame(
            [$bare->uuid, $middle->uuid, $best->uuid],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_only_the_max_generation_ranks_drive_the_order(): void
    {
        $a = $this->makeListedFace();
        $b = $this->makeListedFace();
        $c = $this->makeListedFace();

        $this->seedRankGeneration(1, [$a->id, $b->id, $c->id]);
        $this->seedRankGeneration(2, [$c->id, $a->id, $b->id]);

        $response = $this->getJson('/api/v1/public/faces?per_page=10');

        $response->assertOk();
        $this->assertSame(
            [$c->uuid, $a->uuid, $b->uuid],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_face_created_after_rebuild_falls_to_the_end_of_the_list(): void
    {
        $a = $this->makeListedFace();
        $b = $this->makeListedFace();
        $this->seedRankGeneration(1, [$b->id, $a->id]);

        // Created after the rebuild: no rank row. Under the pre-rotation
        // id DESC fallback it would come FIRST — `rank IS NULL` pushes it LAST.
        $late = $this->makeListedFace();

        $response = $this->getJson('/api/v1/public/faces?per_page=10');

        $response->assertOk();
        $this->assertSame(
            [$b->uuid, $a->uuid, $late->uuid],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_multiple_unranked_faces_order_by_id_desc_at_the_end(): void
    {
        $ranked = $this->makeListedFace();
        $this->seedRankGeneration(1, [$ranked->id]);

        $lateOlder = $this->makeListedFace();
        $lateNewer = $this->makeListedFace();

        $response = $this->getJson('/api/v1/public/faces?per_page=10');

        $response->assertOk();
        $this->assertSame(
            [$ranked->uuid, $lateNewer->uuid, $lateOlder->uuid],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_empty_ranks_table_falls_back_to_id_desc(): void
    {
        // Deployment window before the first rebuild: no rank rows at all.
        $first = $this->makeListedFace();
        $second = $this->makeListedFace();
        $third = $this->makeListedFace();

        $response = $this->getJson('/api/v1/public/faces?per_page=10');

        $response->assertOk();
        $this->assertSame(
            [$third->uuid, $second->uuid, $first->uuid],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_deactivated_user_face_is_excluded_despite_having_a_rank(): void
    {
        $a = $this->makeListedFace();
        $b = $this->makeListedFace();
        $c = $this->makeListedFace();
        $this->seedRankGeneration(1, [$a->id, $b->id, $c->id]);

        // Deactivated AFTER the rebuild: exclusion is live (WHERE), the
        // stale rank row is a harmless hole in the ordering.
        User::query()
            ->where('userable_type', Face::class)
            ->where('userable_id', $b->id)
            ->update(['is_active' => false]);

        $response = $this->getJson('/api/v1/public/faces?per_page=10');

        $response->assertOk();
        $this->assertSame(2, $response->json('meta.total'));
        $this->assertSame(
            [$a->uuid, $c->uuid],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_reactivated_user_face_reappears_at_its_rank_position(): void
    {
        $a = $this->makeListedFace();
        $b = $this->makeListedFace();
        $c = $this->makeListedFace();
        $this->seedRankGeneration(1, [$a->id, $b->id, $c->id]);

        $userQuery = User::query()
            ->where('userable_type', Face::class)
            ->where('userable_id', $b->id);
        $userQuery->clone()->update(['is_active' => false]);
        $userQuery->clone()->update(['is_active' => true]);

        // The rank ORDERS, it never filters: the Face slots right back in.
        $response = $this->getJson('/api/v1/public/faces?per_page=10');

        $response->assertOk();
        $this->assertSame(
            [$a->uuid, $b->uuid, $c->uuid],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_filters_preserve_rank_relative_order(): void
    {
        $acteurLow = $this->makeListedFace(['categories' => [FaceCategory::ACTEUR->value]]);
        $mannequin = $this->makeListedFace(['categories' => [FaceCategory::MANNEQUIN->value]]);
        $acteurTop = $this->makeListedFace(['categories' => [FaceCategory::ACTEUR->value]]);
        $this->seedRankGeneration(1, [$acteurTop->id, $mannequin->id, $acteurLow->id]);

        $acteurUnranked = $this->makeListedFace(['categories' => [FaceCategory::ACTEUR->value]]);

        $response = $this->getJson('/api/v1/public/faces?categorie=acteur&per_page=10');

        $response->assertOk();
        // Subset of the ranked order (quotas not guaranteed — expected).
        $this->assertSame(
            [$acteurTop->uuid, $acteurLow->uuid, $acteurUnranked->uuid],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_search_preserves_rank_relative_order(): void
    {
        $adjouaLow = $this->makeListedFace(['prenom' => 'Adjoua', 'nom' => 'Dossou']);
        $kofi = $this->makeListedFace(['prenom' => 'Kofi']);
        $adjouaTop = $this->makeListedFace(['prenom' => 'Adjoua', 'nom' => 'Agbangla']);
        $this->seedRankGeneration(1, [$adjouaTop->id, $kofi->id, $adjouaLow->id]);

        $response = $this->getJson('/api/v1/public/faces?search=Adjoua&per_page=10');

        $response->assertOk();
        $this->assertSame(
            [$adjouaTop->uuid, $adjouaLow->uuid],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_pagination_slices_the_ranked_order_without_duplicates(): void
    {
        $faces = [];
        for ($i = 0; $i < 20; $i++) {
            $faces[] = $this->makeListedFace();
        }

        // Deterministic shuffle (evens first, then odds) so the rank order
        // matches neither id ASC nor the id DESC fallback — the assertion
        // can only pass if the rank really drives the pagination.
        $order = [];
        foreach ($faces as $i => $face) {
            if ($i % 2 === 0) {
                $order[] = $face->id;
            }
        }
        foreach ($faces as $i => $face) {
            if ($i % 2 === 1) {
                $order[] = $face->id;
            }
        }
        $this->seedRankGeneration(1, $order);

        $uuidById = collect($faces)->keyBy('id')->map(fn (Face $f) => $f->uuid);

        $pageOne = $this->getJson('/api/v1/public/faces?per_page=15&page=1');
        $pageTwo = $this->getJson('/api/v1/public/faces?per_page=15&page=2');

        $pageOne->assertOk();
        $pageTwo->assertOk();

        $expected = array_map(fn (int $id) => $uuidById[$id], $order);
        $this->assertSame(array_slice($expected, 0, 15), array_column($pageOne->json('data'), 'id'));
        $this->assertSame(array_slice($expected, 15), array_column($pageTwo->json('data'), 'id'));
    }

    public function test_any_per_page_serves_the_first_ranked_faces_ordered_by_tier_within_the_page(): void
    {
        // Rank order, by index: the tier sort applies INSIDE a page, so a
        // smaller page is the first n ranked Faces regrouped by tier, not a
        // prefix of the larger page.
        $tiers = ['pro', 'elite', 'free', 'elite', 'starter', 'pro', 'free', 'elite', 'starter', 'free'];
        $faces = [];
        $tierByFaceId = [];
        foreach ($tiers as $i => $tier) {
            $faces[$i] = $this->makeListedFace();
            $tierByFaceId[$faces[$i]->id] = $tier;
        }
        $this->seedRankGeneration(1, array_map(fn (Face $f) => $f->id, $faces), null, $tierByFaceId);

        // Worked by hand: stable sort of the first n by elite, pro, starter, free.
        $expectedIndexes = [
            4 => [1, 3, 0, 2],
            9 => [1, 3, 7, 0, 5, 4, 8, 2, 6],
            30 => [1, 3, 7, 0, 5, 4, 8, 2, 6, 9],
        ];

        foreach ($expectedIndexes as $perPage => $indexes) {
            $response = $this->getJson("/api/v1/public/faces?per_page={$perPage}");
            $response->assertOk();
            $this->assertSame(
                array_map(fn (int $i) => $faces[$i]->uuid, $indexes),
                array_column($response->json('data'), 'id'),
                "per_page={$perPage} must serve the first {$perPage} ranked Faces, grouped by tier.",
            );
        }
    }

    public function test_page_one_composition_respects_tier_quotas_after_command_run(): void
    {
        $tierByUuid = [];
        $seed = function (int $count, string $tier, ?callable $subscribe) use (&$tierByUuid): void {
            for ($i = 0; $i < $count; $i++) {
                $face = $this->makeListedFace();
                if ($subscribe !== null) {
                    $subscribe($face);
                }
                $tierByUuid[$face->uuid] = $tier;
            }
        };

        $seed(12, 'elite', fn (Face $f) => FaceSubscription::factory()->elite()->active()->create(['face_id' => $f->id]));
        $seed(6, 'pro', fn (Face $f) => FaceSubscription::factory()->pro()->active()->create(['face_id' => $f->id]));
        $seed(3, 'starter', fn (Face $f) => FaceSubscription::factory()->starter()->active()->create(['face_id' => $f->id]));
        $seed(3, 'free', null);

        $this->artisan('faces:rebuild-listing-ranks')->assertExitCode(0);

        $response = $this->getJson('/api/v1/public/faces');
        $response->assertOk();

        $counts = ['elite' => 0, 'pro' => 0, 'starter' => 0, 'free' => 0];
        foreach (array_column($response->json('data'), 'id') as $uuid) {
            $counts[$tierByUuid[$uuid]]++;
        }

        // Deterministic smoothed-WRR split of the default 16-item page for
        // quotas 56/25/13/6: 9 élite, 4 pro, 2 starter, 1 free (PO-calibrated
        // so Starter visibly outranks Free).
        $this->assertSame(['elite' => 9, 'pro' => 4, 'starter' => 2, 'free' => 1], $counts);
    }

    /**
     * Seed Faces per tier (forme de prod : 20 Élite, 7 Pro, 6 Starter, beaucoup
     * de Découverte) and return tier by Face uuid.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, string>
     */
    private function seedTiers(int $elite, int $pro, int $starter, int $free, array $attributes = []): array
    {
        $tierByUuid = [];
        foreach (['elite' => $elite, 'pro' => $pro, 'starter' => $starter, 'free' => $free] as $tier => $count) {
            for ($i = 0; $i < $count; $i++) {
                $face = $this->makeListedFace($attributes);
                if ($tier !== 'free') {
                    FaceSubscription::factory()->{$tier}()->active()->create(['face_id' => $face->id]);
                }
                $tierByUuid[$face->uuid] = $tier;
            }
        }

        return $tierByUuid;
    }

    /**
     * @param  array<string, string>  $tierByUuid
     * @return list<string> tiers of the page, in served order
     */
    private function pageTiers(string $url, array $tierByUuid): array
    {
        $response = $this->getJson($url);
        $response->assertOk();

        return array_map(fn (string $uuid): string => $tierByUuid[$uuid], array_column($response->json('data'), 'id'));
    }

    public function test_every_page_lists_its_tiers_in_blocks_elite_first(): void
    {
        $tierByUuid = $this->seedTiers(20, 7, 6, 40);
        $this->artisan('faces:rebuild-listing-ranks')->assertExitCode(0);

        $this->assertSame(
            [...array_fill(0, 9, 'elite'), ...array_fill(0, 4, 'pro'), ...array_fill(0, 2, 'starter'), 'free'],
            $this->pageTiers('/api/v1/public/faces', $tierByUuid),
        );

        $order = ['elite' => 0, 'pro' => 1, 'starter' => 2, 'free' => 3];
        foreach ([2, 3, 4, 5] as $page) {
            $indexes = array_map(fn (string $t): int => $order[$t], $this->pageTiers("/api/v1/public/faces?page={$page}", $tierByUuid));
            $sorted = $indexes;
            sort($sorted);
            $this->assertSame($sorted, $indexes, "page {$page} is not ordered by tier");
        }
    }

    public function test_reordering_keeps_the_same_faces_on_each_page_and_the_total(): void
    {
        $this->seedTiers(20, 7, 6, 40);
        $this->artisan('faces:rebuild-listing-ranks')->assertExitCode(0);

        $facesByRank = Face::query()->get()->keyBy('id');
        $rankedUuids = DB::table('face_listing_ranks')->orderBy('rank')->pluck('face_id')
            ->map(fn ($id) => $facesByRank[(int) $id]->uuid)->all();

        foreach ([1, 2, 3] as $page) {
            $response = $this->getJson("/api/v1/public/faces?page={$page}");
            $served = array_column($response->json('data'), 'id');
            $expected = array_slice($rankedUuids, ($page - 1) * 16, 16);
            $this->assertEqualsCanonicalizing($expected, $served);
            $this->assertSame(73, $response->json('meta.total'));
        }
    }

    public function test_empty_middle_tiers_keep_elite_then_free_in_blocks(): void
    {
        // Pro et Starter vides : leurs places remontent vers l'Élite, l'ordre
        // reste en blocs.
        $tierByUuid = $this->seedTiers(20, 0, 0, 30);
        $this->artisan('faces:rebuild-listing-ranks')->assertExitCode(0);

        $tiers = $this->pageTiers('/api/v1/public/faces', $tierByUuid);

        $this->assertCount(16, $tiers);
        $eliteCount = count(array_filter($tiers, fn (string $t): bool => $t === 'elite'));
        $this->assertSame(
            [...array_fill(0, $eliteCount, 'elite'), ...array_fill(0, 16 - $eliteCount, 'free')],
            $tiers,
        );
        $this->assertGreaterThanOrEqual(9, $eliteCount);
    }

    public function test_filtered_pages_are_ordered_by_tier_without_rotation(): void
    {
        $tierByUuid = $this->seedTiers(20, 7, 6, 40, ['ville' => 'Cotonou']);
        $this->artisan('faces:rebuild-listing-ranks')->assertExitCode(0);

        $order = ['elite' => 0, 'pro' => 1, 'starter' => 2, 'free' => 3];
        foreach ([1, 2] as $page) {
            $tiers = $this->pageTiers("/api/v1/public/faces?ville=Cotonou&page={$page}", $tierByUuid);
            $indexes = array_map(fn (string $t): int => $order[$t], $tiers);
            $sorted = $indexes;
            sort($sorted);
            $this->assertSame($sorted, $indexes, "filtered page {$page} is not ordered by tier");
        }

        $this->assertSame(
            [...array_fill(0, 9, 'elite'), ...array_fill(0, 4, 'pro'), ...array_fill(0, 2, 'starter'), 'free'],
            $this->pageTiers('/api/v1/public/faces?ville=Cotonou', $tierByUuid),
        );
    }

    public function test_unranked_faces_stay_at_the_end_of_the_page_whatever_their_tier(): void
    {
        $tierByUuid = $this->seedTiers(2, 0, 0, 2, ['ville' => 'Cotonou']);
        $this->artisan('faces:rebuild-listing-ranks')->assertExitCode(0);

        // Créée après le calcul de nuit : non classée, Élite en direct.
        $late = $this->makeListedFace(['ville' => 'Cotonou']);
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $late->id]);
        $tierByUuid[$late->uuid] = 'elite-late';

        foreach (['/api/v1/public/faces', '/api/v1/public/faces?ville=Cotonou'] as $url) {
            $tiers = $this->pageTiers($url, $tierByUuid);
            $this->assertSame(['elite', 'elite', 'free', 'free', 'elite-late'], $tiers, $url);
        }
    }

    public function test_expired_subscription_face_ranks_in_the_free_queue(): void
    {
        // KEEP this test even though tier classification is also covered at
        // the command level: with the élite and pro queues EMPTY, every WRR
        // slot here goes through the redistribution scan — this is the only
        // test in the suite where the priority ORDER of that scan (elite →
        // pro → starter → free) is observable. Inverting the priority
        // ordering in tierWeightsByPriority() flips this expectation while
        // every other test stays green.
        $expiredElite = $this->makeListedFace();
        FaceSubscription::factory()->elite()->expired()->create(['face_id' => $expiredElite->id]);
        $starter = $this->makeListedFace();
        FaceSubscription::factory()->starter()->active()->create(['face_id' => $starter->id]);

        $this->artisan('faces:rebuild-listing-ranks')->assertExitCode(0);

        $response = $this->getJson('/api/v1/public/faces?per_page=10');

        $response->assertOk();
        // No active row => free queue: the active starter outranks the
        // expired élite (equal depth, priority breaks the tie).
        $this->assertSame(
            [$starter->uuid, $expiredElite->uuid],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_rank_join_adds_no_per_row_queries(): void
    {
        // The ranking is read for the whole page in set-based statements — it
        // must add zero per-Face queries. Proven by querying a 5-Face ranked
        // list and a 10-Face ranked list (cached total warmed on both): the
        // count is identical.
        $faces = [];
        for ($i = 0; $i < 5; $i++) {
            $faces[] = $this->makeListedFace();
        }
        $this->seedRankGeneration(1, array_map(fn (Face $f) => $f->id, $faces));

        DB::enableQueryLog();

        try {
            $this->getJson('/api/v1/public/faces?per_page=15')->assertOk();
            DB::flushQueryLog();
            $this->getJson('/api/v1/public/faces?per_page=15')->assertOk();
            $fiveFaces = count(DB::getQueryLog());

            for ($i = 0; $i < 5; $i++) {
                $faces[] = $this->makeListedFace();
            }
            $this->seedRankGeneration(2, array_map(fn (Face $f) => $f->id, $faces));

            Cache::flush();
            $this->getJson('/api/v1/public/faces?per_page=15')->assertOk();
            DB::flushQueryLog();
            $this->getJson('/api/v1/public/faces?per_page=15')->assertOk();
            $tenFaces = count(DB::getQueryLog());

            $this->assertGreaterThan(0, $fiveFaces);
            $this->assertSame(
                $fiveFaces,
                $tenFaces,
                'The materialized-rank read must not add a query per ranked Face.',
            );
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_listing_does_not_depend_on_tier_sort_priority_config(): void
    {
        // The listing no longer reads sort_priority at request time: the
        // order is the materialized rank. Swapping the (valid) priorities
        // AFTER the rebuild must leave the served order untouched. An
        // INVALID priority is a different story — buildCapabilities now
        // fail-louds on it everywhere, by design.
        $free = $this->makeListedFace();
        $elite = $this->makeListedFace();
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $elite->id]);

        $this->artisan('faces:rebuild-listing-ranks')->assertExitCode(0);

        config([
            'face_subscription_tiers.tiers.elite.capabilities.sort_priority' => 4,
            'face_subscription_tiers.tiers.free.capabilities.sort_priority' => 1,
        ]);

        $response = $this->getJson('/api/v1/public/faces?per_page=10');

        $response->assertOk();
        $this->assertSame(
            [$elite->uuid, $free->uuid],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_failed_rebuild_keeps_serving_the_previous_generation(): void
    {
        $a = $this->makeListedFace();
        $b = $this->makeListedFace();
        $c = $this->makeListedFace();

        $this->artisan('faces:rebuild-listing-ranks')->assertExitCode(0);

        $before = $this->getJson('/api/v1/public/faces?per_page=10');
        $before->assertOk();

        // Break the quotas (sum 101): the next rebuild must fail loud and
        // roll back, leaving generation 1 as the served ranking.
        config(['face_subscription_tiers.tiers.elite.capabilities.listing_quota' => 61]);
        $this->artisan('faces:rebuild-listing-ranks')->assertExitCode(1);

        $after = $this->getJson('/api/v1/public/faces?per_page=10');
        $after->assertOk();

        $this->assertSame(
            array_column($before->json('data'), 'id'),
            array_column($after->json('data'), 'id'),
        );
    }

    // ===================================================================
    // FP-2.12.1 — has_elite_badge in public faces listing
    // ===================================================================

    public function test_public_list_emits_has_elite_badge_true_for_active_elite_face(): void
    {
        $face = Face::factory()->create();
        User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $face->id]);

        $this->getJson('/api/v1/public/faces')
            ->assertOk()
            ->assertJsonPath('data.0.has_elite_badge', true);
    }

    public function test_public_list_emits_has_elite_badge_false_for_non_elite_tiers(): void
    {
        // Free (no subscription)
        $free = Face::factory()->create();
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $free->id]);

        // Starter active
        $starter = Face::factory()->create();
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $starter->id]);
        FaceSubscription::factory()->starter()->active()->create(['face_id' => $starter->id]);

        // Pro active
        $pro = Face::factory()->create();
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $pro->id]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $pro->id]);

        $response = $this->getJson('/api/v1/public/faces')->assertOk();

        // Élite-bucket is empty so the 3 returned rows are all non-Élite.
        $this->assertCount(3, $response->json('data'));
        foreach ($response->json('data') as $row) {
            $this->assertFalse($row['has_elite_badge'], "Face {$row['username']} should not have elite badge");
        }
    }

    public function test_public_list_emits_has_elite_badge_false_for_expired_and_cancelled_elite(): void
    {
        $expired = Face::factory()->create();
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $expired->id]);
        FaceSubscription::factory()->elite()->expired()->create(['face_id' => $expired->id]);

        $cancelled = Face::factory()->create();
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $cancelled->id]);
        FaceSubscription::factory()->elite()->cancelled()->create(['face_id' => $cancelled->id]);

        $response = $this->getJson('/api/v1/public/faces')->assertOk();

        $this->assertCount(2, $response->json('data'));
        foreach ($response->json('data') as $row) {
            $this->assertFalse($row['has_elite_badge'], "Non-Active Élite face {$row['username']} must not earn the badge");
        }
    }

    // ─── Carousel: which generation the request is served from ────────

    public function test_unfiltered_list_serves_the_latest_generation_and_reports_it(): void
    {
        $a = $this->makeListedFace();
        $b = $this->makeListedFace();
        $c = $this->makeListedFace();

        $this->seedRankGeneration(1, [$a->id, $b->id, $c->id], 'nightly');
        $this->seedRankGeneration(2, [$c->id, $b->id, $a->id], 'tick');

        $response = $this->getJson('/api/v1/public/faces?per_page=10');

        $response->assertOk();
        $this->assertSame(
            [$c->uuid, $b->uuid, $a->uuid],
            array_column($response->json('data'), 'id'),
        );
        // The served generation is echoed back so the client can pin it for
        // its next pages — it is NOT a URL parameter of the public page.
        $this->assertSame(2, $response->json('meta.generation'));
    }

    public function test_a_filtered_list_is_served_by_the_nightly_base_not_by_a_tick(): void
    {
        // A filtered result is a search, not a shop window: it must not
        // reshuffle under the visitor every five minutes.
        $a = $this->makeListedFace(['categories' => [FaceCategory::ACTEUR->value]]);
        $b = $this->makeListedFace(['categories' => [FaceCategory::ACTEUR->value]]);
        $c = $this->makeListedFace(['categories' => [FaceCategory::ACTEUR->value]]);

        $this->seedRankGeneration(1, [$a->id, $b->id, $c->id], 'nightly');
        $this->seedRankGeneration(2, [$c->id, $b->id, $a->id], 'tick');

        $response = $this->getJson('/api/v1/public/faces?categorie=acteur&per_page=10');

        $response->assertOk();
        $this->assertSame(
            [$a->uuid, $b->uuid, $c->uuid],
            array_column($response->json('data'), 'id'),
        );
        $this->assertSame(1, $response->json('meta.generation'));
    }

    public function test_a_filtered_list_ignores_a_pinned_tick_generation(): void
    {
        $a = $this->makeListedFace(['ville' => 'Cotonou']);
        $b = $this->makeListedFace(['ville' => 'Cotonou']);

        $this->seedRankGeneration(1, [$a->id, $b->id], 'nightly');
        $this->seedRankGeneration(2, [$b->id, $a->id], 'tick');

        // Even explicitly asked for, a tick generation never orders a filtered
        // result: the nightly base wins.
        $response = $this->getJson('/api/v1/public/faces?ville=Cotonou&generation=2&per_page=10');

        $response->assertOk();
        $this->assertSame(
            [$a->uuid, $b->uuid],
            array_column($response->json('data'), 'id'),
        );
        $this->assertSame(1, $response->json('meta.generation'));
    }

    public function test_a_filtered_list_falls_back_to_max_generation_without_a_nightly_base(): void
    {
        // Ranks written before the `source` column existed: nothing is
        // identifiable as the nightly base, and the filtered path degrades to
        // the pre-carousel behaviour instead of losing its ordering.
        $a = $this->makeListedFace(['categories' => [FaceCategory::ACTEUR->value]]);
        $b = $this->makeListedFace(['categories' => [FaceCategory::ACTEUR->value]]);

        $this->seedRankGeneration(1, [$a->id, $b->id]);
        $this->seedRankGeneration(2, [$b->id, $a->id]);

        $response = $this->getJson('/api/v1/public/faces?categorie=acteur&per_page=10');

        $response->assertOk();
        $this->assertSame(
            [$b->uuid, $a->uuid],
            array_column($response->json('data'), 'id'),
        );
        $this->assertSame(2, $response->json('meta.generation'));
    }

    public function test_pinning_a_generation_keeps_page_two_a_continuation_of_page_one(): void
    {
        $faces = [];
        for ($i = 0; $i < 20; $i++) {
            $faces[] = $this->makeListedFace();
        }
        $ids = array_map(fn (Face $f) => $f->id, $faces);
        $uuidById = collect($faces)->keyBy('id')->map(fn (Face $f) => $f->uuid);

        // Generation 1 and its rotated successor are DELIBERATELY reversed:
        // paging without a pin would mix the two windows.
        $this->seedRankGeneration(1, $ids, 'nightly');
        $this->seedRankGeneration(2, array_reverse($ids), 'tick');

        $pageOne = $this->getJson('/api/v1/public/faces?per_page=10&page=1');
        $pageOne->assertOk();
        $servedGeneration = $pageOne->json('meta.generation');
        $this->assertSame(2, $servedGeneration);

        // A rotation fires between the two requests.
        $this->seedRankGeneration(3, $ids, 'tick');

        $pageTwo = $this->getJson("/api/v1/public/faces?per_page=10&page=2&generation={$servedGeneration}");
        $pageTwo->assertOk();
        $this->assertSame($servedGeneration, $pageTwo->json('meta.generation'));

        $expected = array_map(fn (int $id) => $uuidById[$id], array_reverse($ids));
        $returned = array_merge(
            array_column($pageOne->json('data'), 'id'),
            array_column($pageTwo->json('data'), 'id'),
        );

        $this->assertSame($expected, $returned);
        $this->assertSame($returned, array_values(array_unique($returned)), 'No Face may appear twice.');
    }

    public function test_a_purged_pinned_generation_falls_back_silently(): void
    {
        $a = $this->makeListedFace();
        $b = $this->makeListedFace();

        // Generation 1 has been purged by the retention window; only 5 exists.
        $this->seedRankGeneration(5, [$b->id, $a->id], 'tick');

        foreach ([1, 4, 99] as $purged) {
            $response = $this->getJson("/api/v1/public/faces?generation={$purged}&per_page=10");

            // Continuity is a courtesy, never a resource: no 4xx.
            $response->assertOk();
            $this->assertSame(5, $response->json('meta.generation'));
            $this->assertSame(
                [$b->uuid, $a->uuid],
                array_column($response->json('data'), 'id'),
            );
        }
    }

    public function test_generation_parameter_is_validated(): void
    {
        $this->makeListedFace();

        $this->getJson('/api/v1/public/faces?generation=0')->assertStatus(422);
        $this->getJson('/api/v1/public/faces?generation=abc')->assertStatus(422);
    }

    public function test_the_unpinned_listing_resolves_the_current_generation_once_for_every_statement(): void
    {
        // The current window is resolved ONCE per request and bound in EVERY
        // statement that reads the ranking (ranked page, unranked tail, ranked
        // count): a rotation committing mid-request cannot make two statements
        // disagree and skip or repeat a Face.
        $a = $this->makeListedFace();
        $b = $this->makeListedFace();
        $unranked = $this->makeListedFace();
        $this->seedRankGeneration(6, [$a->id, $b->id], 'nightly');
        $this->seedRankGeneration(7, [$b->id, $a->id], 'tick');

        /** @var list<array{sql: string, bindings: array<int, mixed>}> $executed */
        $executed = [];
        DB::listen(function ($query) use (&$executed): void {
            $executed[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
        });

        $response = $this->getJson('/api/v1/public/faces?per_page=10')->assertOk();

        $this->assertSame([$b->uuid, $a->uuid, $unranked->uuid], array_column($response->json('data'), 'id'));

        $rankReaders = array_values(array_filter(
            $executed,
            fn (array $q): bool => str_contains($q['sql'], 'face_listing_ranks')
                && ! str_contains($q['sql'], 'max(`generation`)'),
        ));

        $this->assertGreaterThanOrEqual(2, count($rankReaders), 'Ranked page and unranked tail both read the ranking.');
        foreach ($rankReaders as $query) {
            $this->assertStringNotContainsString('select max(generation)', $query['sql']);
            $this->assertContains(7, $query['bindings'], 'Every ranking read is bound to the one resolved generation: '.$query['sql']);
        }
    }

    public function test_a_pinned_generation_is_joined_on_its_exact_value(): void
    {
        // The mirror of the test above: an explicitly resolved generation
        // (pinned, or the nightly base of a filtered request) is a fixed
        // number — re-resolving MAX inside the query would defeat the pin.
        $a = $this->makeListedFace();
        $b = $this->makeListedFace();
        $this->seedRankGeneration(1, [$a->id, $b->id], 'nightly');
        $this->seedRankGeneration(2, [$b->id, $a->id], 'tick');

        /** @var list<string> $executed */
        $executed = [];
        DB::listen(function ($query) use (&$executed): void {
            $executed[] = $query->sql;
        });

        $response = $this->getJson('/api/v1/public/faces?per_page=10&generation=1');

        $response->assertOk();
        $this->assertSame(
            [$a->uuid, $b->uuid],
            array_column($response->json('data'), 'id'),
        );
        foreach ($executed as $sql) {
            $this->assertStringNotContainsString('select max(generation) from face_listing_ranks', $sql);
        }
    }

    public function test_an_empty_generation_parameter_is_ignored_not_rejected(): void
    {
        // A public page must not answer 422 because a proxy, or a hand-built
        // URL, kept the key without a value. Empty = no pin, same path.
        $a = $this->makeListedFace();
        $b = $this->makeListedFace();

        $this->seedRankGeneration(1, [$a->id, $b->id], 'nightly');
        $this->seedRankGeneration(2, [$b->id, $a->id], 'tick');

        $response = $this->getJson('/api/v1/public/faces?generation=&per_page=10');

        $response->assertOk();
        $this->assertSame(2, $response->json('meta.generation'));
        $this->assertSame(
            [$b->uuid, $a->uuid],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_meta_generation_is_null_while_nothing_has_been_ranked(): void
    {
        $this->makeListedFace();

        $response = $this->getJson('/api/v1/public/faces');

        $response->assertOk();
        $this->assertNull($response->json('meta.generation'));
    }

    public function test_a_disabled_carousel_serves_the_nightly_order_whatever_the_pin(): void
    {
        // THE kill switch: `tick_minutes = 0` + `config:clear` must give back
        // EXACTLY the pre-carousel behaviour. Serving MAX(generation) would
        // keep serving the last permutation the rotation happened to write
        // before being switched off — the incident would survive its own fix.
        $a = $this->makeListedFace();
        $b = $this->makeListedFace();
        $c = $this->makeListedFace();

        $this->seedRankGeneration(1, [$a->id, $b->id, $c->id], 'nightly');
        $this->seedRankGeneration(2, [$c->id, $b->id, $a->id], 'tick');
        $this->seedRankGeneration(3, [$b->id, $c->id, $a->id], 'tick');

        config(['face_listing_rotation.tick_minutes' => 0]);

        // No pin, a pin on the last tick, a pin on an older tick: the nightly
        // order wins in all three cases.
        foreach (['', '&generation=3', '&generation=2'] as $pin) {
            $response = $this->getJson("/api/v1/public/faces?per_page=10{$pin}");

            $response->assertOk();
            $this->assertSame(
                [$a->uuid, $b->uuid, $c->uuid],
                array_column($response->json('data'), 'id'),
                "A disabled carousel must serve the nightly order (pin: '{$pin}').",
            );
            $this->assertSame(1, $response->json('meta.generation'));
        }
    }

    public function test_a_disabled_carousel_without_a_nightly_base_keeps_the_legacy_order(): void
    {
        // Ranks written before the `source` column existed: nothing is
        // identifiable as nightly, so the kill switch degrades to
        // MAX(generation) — the pre-carousel behaviour, again.
        $a = $this->makeListedFace();
        $b = $this->makeListedFace();

        $this->seedRankGeneration(1, [$a->id, $b->id]);
        $this->seedRankGeneration(2, [$b->id, $a->id]);

        config(['face_listing_rotation.tick_minutes' => 0]);

        $response = $this->getJson('/api/v1/public/faces?per_page=10');

        $response->assertOk();
        $this->assertSame(
            [$b->uuid, $a->uuid],
            array_column($response->json('data'), 'id'),
        );
        $this->assertSame(2, $response->json('meta.generation'));
    }
}
