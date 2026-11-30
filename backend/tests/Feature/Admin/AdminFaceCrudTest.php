<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\FaceCategory;
use App\Enums\FaceVideoType;
use App\Enums\MissionPaymentStatus;
use App\Enums\MissionStatus;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\EscrowTransaction;
use App\Models\Experience;
use App\Models\Face;
use App\Models\FacePhoto;
use App\Models\FaceSubscription;
use App\Models\FaceVideo;
use App\Models\Mission;
use App\Models\MissionPayment;
use App\Models\MissionPaymentCandidature;
use App\Models\Producer;
use App\Models\User;
use App\Services\FaceExclusivityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminFaceCrudTest extends TestCase
{
    use RefreshDatabase;

    private Admin $admin;

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = Admin::factory()->create();
        $this->adminToken = $this->admin->createToken('admin-token', ['2fa'])->plainTextToken;
    }

    // ─── INDEX (LIST) ─────────────────────────────────────────────

    public function test_returns_paginated_list_of_faces(): void
    {
        Face::factory()->count(3)->create();

        $response = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/faces');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [['id', 'nom', 'prenom', 'username', 'is_available', 'categories', 'profile_completion_percentage', 'created_at']],
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            ])
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 15);
    }

    public function test_search_by_name_returns_filtered_results(): void
    {
        Face::factory()->create(['nom' => 'Dupont', 'prenom' => 'Jean']);
        Face::factory()->create(['nom' => 'Martin', 'prenom' => 'Paul']);

        $response = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/faces?search=Dupont');

        $response->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.nom', 'Dupont');
    }

    public function test_search_by_username_returns_filtered_results(): void
    {
        Face::factory()->create(['username' => 'jdupont']);
        Face::factory()->create(['username' => 'pmartin']);

        $response = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/faces?search=jdupont');

        $response->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.username', 'jdupont');
    }

    public function test_search_with_trailing_backslash_finds_literal_backslash_username(): void
    {
        // Backslash littéral : « \ » doit être échappé AVANT les wildcards —
        // sans ça, « back\ » devient le pattern '%back\%' où '\%' est un %
        // LITTÉRAL, et le username contenant réellement « back\ » devient
        // introuvable.
        Face::factory()->create(['username' => 'back\\slash']);
        Face::factory()->create(['username' => 'backslash']);

        $response = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/faces?search='.urlencode('back\\'));

        $response->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.username', 'back\\slash');
    }

    public function test_search_by_email_returns_filtered_results(): void
    {
        $face1 = Face::factory()->create();
        User::factory()->create([
            'email' => 'unique-search-test@example.com',
            'userable_type' => Face::class,
            'userable_id' => $face1->id,
        ]);
        $face2 = Face::factory()->create();
        User::factory()->create([
            'email' => 'other@example.com',
            'userable_type' => Face::class,
            'userable_id' => $face2->id,
        ]);

        $response = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/faces?search=unique-search-test');

        $response->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    public function test_filter_by_category_returns_correct_faces(): void
    {
        Face::factory()->create(['categories' => [FaceCategory::ACTEUR->value]]);
        Face::factory()->create(['categories' => [FaceCategory::MANNEQUIN->value]]);
        Face::factory()->create(['categories' => [FaceCategory::ACTEUR->value]]);

        $response = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/faces?category=acteur');

        $response->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    public function test_filter_by_availability_returns_correct_faces(): void
    {
        Face::factory()->create(['is_available' => true]);
        Face::factory()->create(['is_available' => false]);
        Face::factory()->create(['is_available' => true]);

        $response = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/faces?is_available=1');

        $response->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    // ─── SHOW ─────────────────────────────────────────────────────

    public function test_show_returns_single_face_with_full_detail(): void
    {
        $face = Face::factory()->create([
            'nom' => 'Doe',
            'prenom' => 'Jane',
            'bio' => 'Test bio',
            'whatsapp_number' => '+22997000000',
            'categories' => [FaceCategory::ACTEUR->value],
            'is_exclusive' => true,
        ]);

        $response = $this->withToken($this->adminToken)
            ->getJson("/api/v1/admin/faces/{$face->uuid}");

        $response->assertOk()
            ->assertJsonStructure([
                'data' => ['id', 'nom', 'prenom', 'username', 'bio', 'categories', 'is_available', 'profile_completion_percentage', 'average_rating', 'ratings_count'],
                'message',
            ])
            ->assertJsonPath('data.nom', 'Doe')
            ->assertJsonPath('data.prenom', 'Jane')
            ->assertJsonPath('data.bio', 'Test bio')
            ->assertJsonPath('data.whatsapp_number', '+22997000000')
            ->assertJsonPath('data.is_exclusive', true)
            ->assertJsonPath('data.categories.0.value', 'acteur');
    }

    public function test_show_returns_404_for_nonexistent_face(): void
    {
        $response = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/faces/00000000-0000-0000-0000-000000000000');

        $response->assertNotFound();
    }

    // ─── SHOW DETAIL (Story 13-7) ────────────────────────────────

    public function test_show_face_includes_photos_and_experiences(): void
    {
        $face = Face::factory()->create();
        FacePhoto::factory()->create(['face_id' => $face->id, 'position' => 1]);
        FacePhoto::factory()->create(['face_id' => $face->id, 'position' => 2]);
        Experience::factory()->create([
            'face_id' => $face->id,
            'titre' => 'Pub TV Bénin',
        ]);

        $response = $this->withToken($this->adminToken)
            ->getJson("/api/v1/admin/faces/{$face->uuid}");

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'photos' => [['id', 'photo_url', 'thumbnail_url', 'position']],
                    'experiences' => [['id', 'titre', 'description', 'date_debut', 'date_fin', 'is_ongoing', 'formatted_period']],
                    'photos_count',
                    'experiences_count',
                ],
            ])
            ->assertJsonCount(2, 'data.photos')
            ->assertJsonCount(1, 'data.experiences')
            ->assertJsonPath('data.photos_count', 2)
            ->assertJsonPath('data.experiences_count', 1)
            ->assertJsonPath('data.experiences.0.titre', 'Pub TV Bénin');
    }

    public function test_show_face_includes_video_urls(): void
    {
        $face = Face::factory()->create([
            'presentation_video' => 'test-presentation.mp4',
            'presentation_video_thumbnail' => 'test-presentation-thumb.jpg',
        ]);

        $response = $this->withToken($this->adminToken)
            ->getJson("/api/v1/admin/faces/{$face->uuid}");

        $response->assertOk()
            ->assertJsonPath('data.presentation_video_url', fn ($url) => str_contains($url, 'test-presentation.mp4'))
            ->assertJsonPath('data.presentation_video_thumbnail_url', fn ($url) => str_contains($url, 'test-presentation-thumb.jpg'));
    }

    public function test_show_face_includes_physical_and_tariffs(): void
    {
        $face = Face::factory()->create([
            'taille' => 175,
            'poids' => 68,
            'tarif_horaire' => 25000,
            'tarif_journalier' => 150000,
        ]);

        $response = $this->withToken($this->adminToken)
            ->getJson("/api/v1/admin/faces/{$face->uuid}");

        $response->assertOk()
            ->assertJsonPath('data.taille', 175)
            ->assertJsonPath('data.poids', 68)
            ->assertJsonPath('data.tarif_horaire', 25000)
            ->assertJsonPath('data.tarif_journalier', 150000)
            ->assertJsonPath('data.formatted_tarif_horaire', '25 000 F CFA / demi-journée')
            ->assertJsonPath('data.formatted_tarif_journalier', '150 000 F CFA / jour');
    }

    public function test_show_face_exposes_clothing_sizes_to_admin(): void
    {
        $face = Face::factory()->create([
            'taille_tshirt' => 'M',
            'taille_veste' => 'L',
            'taille_pantalon' => 40,
            'pointure' => 42,
        ]);

        $this->withToken($this->adminToken)
            ->getJson("/api/v1/admin/faces/{$face->uuid}")
            ->assertOk()
            ->assertJsonPath('data.taille_tshirt', 'M')
            ->assertJsonPath('data.taille_veste', 'L')
            ->assertJsonPath('data.taille_pantalon', 40)
            ->assertJsonPath('data.pointure', 42);
    }

    public function test_show_face_returns_empty_arrays_when_no_relations(): void
    {
        $face = Face::factory()->create();

        $response = $this->withToken($this->adminToken)
            ->getJson("/api/v1/admin/faces/{$face->uuid}");

        $response->assertOk()
            ->assertJsonPath('data.photos', [])
            ->assertJsonPath('data.experiences', [])
            ->assertJsonPath('data.photos_count', 0)
            ->assertJsonPath('data.experiences_count', 0);
    }

    // ─── UPDATE ───────────────────────────────────────────────────

    public function test_update_face_fields_successfully(): void
    {
        $face = Face::factory()->create([
            'nom' => 'OldName',
            'bio' => 'Old bio',
            'is_exclusive' => false,
        ]);
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $face->id]);
        User::factory()->create([
            'email' => 'face-admin@example.com',
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        FacePhoto::factory()->create(['face_id' => $face->id, 'position' => 1]);
        Experience::factory()->create([
            'face_id' => $face->id,
            'titre' => 'Campagne test',
        ]);

        $response = $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$face->uuid}", [
                'nom' => 'NewName',
                'bio' => 'Updated bio',
                'is_available' => false,
                'is_exclusive' => true,
            ]);

        $response->assertOk()
            ->assertJsonPath('data.nom', 'NewName')
            ->assertJsonPath('data.bio', 'Updated bio')
            ->assertJsonPath('data.is_available', false)
            ->assertJsonPath('data.is_exclusive', true)
            ->assertJsonPath('data.email', 'face-admin@example.com')
            ->assertJsonPath('data.photos_count', 1)
            ->assertJsonPath('data.experiences_count', 1)
            ->assertJsonCount(1, 'data.photos')
            ->assertJsonCount(1, 'data.experiences')
            ->assertJsonPath('message', 'Profil Face mis à jour avec succès');

        $this->assertDatabaseHas('faces', [
            'id' => $face->id,
            'nom' => 'NewName',
            'bio' => 'Updated bio',
            'is_exclusive' => true,
        ]);
    }

    // ─── Exclusivité Élite (#244) ─────────────────────────────────

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeEliteFace(array $attributes = []): Face
    {
        $face = Face::factory()->create($attributes);
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $face->id]);

        return $face;
    }

    public function test_admin_can_grant_exclusivity_to_an_elite_face(): void
    {
        $face = $this->makeEliteFace(['is_exclusive' => false]);

        $response = $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$face->uuid}", ['is_exclusive' => true]);

        $response->assertOk()
            ->assertJsonPath('data.is_exclusive', true)
            ->assertJsonPath('data.exclusive_slots_taken', 1)
            ->assertJsonPath('data.exclusive_slots_max', 4);

        $this->assertTrue($face->fresh()->is_exclusive);
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function nonEliteTiers(): array
    {
        return [
            'pro' => ['pro'],
            'starter' => ['starter'],
            'découverte' => [null],
        ];
    }

    #[DataProvider('nonEliteTiers')]
    public function test_granting_exclusivity_to_a_non_elite_face_is_refused(?string $tier): void
    {
        $face = Face::factory()->create(['nom' => 'Avant', 'is_exclusive' => false]);
        if ($tier !== null) {
            FaceSubscription::factory()->{$tier}()->active()->create(['face_id' => $face->id]);
        }

        $response = $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$face->uuid}", ['nom' => 'Après', 'is_exclusive' => true]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['is_exclusive' => 'réservée aux Faces Élite'])
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $face->refresh();
        $this->assertFalse($face->is_exclusive);
        $this->assertSame('Avant', $face->nom, 'A refused request must not persist the other fields either.');
    }

    public function test_a_fifth_exclusivity_is_refused(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->makeEliteFace(['is_exclusive' => true]);
        }
        $fifth = $this->makeEliteFace(['is_exclusive' => false]);

        $response = $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$fifth->uuid}", ['is_exclusive' => true]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['is_exclusive' => 'Les 4 places'])
            // Stable code: the admin screen tells "the last place was just
            // taken" apart from the other refusals without reading the text.
            ->assertJsonPath('error.code', 'EXCLUSIVITY_SLOTS_FULL');

        $this->assertFalse($fifth->fresh()->is_exclusive);
        $this->assertSame(4, Face::query()->exclusive()->count());
    }

    /**
     * @return array<string, array{0: int|string}>
     */
    public static function looseTrueValues(): array
    {
        return [
            'integer 1' => [1],
            'string "1"' => ['1'],
        ];
    }

    #[DataProvider('looseTrueValues')]
    public function test_a_loose_true_value_goes_through_the_same_checks(int|string $value): void
    {
        $pro = Face::factory()->create(['is_exclusive' => false]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $pro->id]);

        $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$pro->uuid}", ['is_exclusive' => $value])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['is_exclusive' => 'réservée aux Faces Élite']);
        $this->assertFalse($pro->fresh()->is_exclusive);

        for ($i = 0; $i < 4; $i++) {
            $this->makeEliteFace(['is_exclusive' => true]);
        }
        $fifth = $this->makeEliteFace(['is_exclusive' => false]);

        $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$fifth->uuid}", ['is_exclusive' => $value])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['is_exclusive' => 'Les 4 places']);
        $this->assertFalse($fifth->fresh()->is_exclusive);
    }

    public function test_resending_exclusivity_on_an_already_exclusive_face_is_accepted_when_full(): void
    {
        $faces = [];
        for ($i = 0; $i < 4; $i++) {
            $faces[] = $this->makeEliteFace(['is_exclusive' => true]);
        }

        $response = $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$faces[0]->uuid}", ['is_exclusive' => true]);

        $response->assertOk()
            ->assertJsonPath('data.is_exclusive', true)
            ->assertJsonPath('data.exclusive_slots_taken', 4);
    }

    public function test_removing_exclusivity_is_always_accepted(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->makeEliteFace(['is_exclusive' => true]);
        }
        // A Face that lost the Élite tier but still carries the flag.
        $formerElite = Face::factory()->create(['is_exclusive' => true]);

        $response = $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$formerElite->uuid}", ['is_exclusive' => false]);

        $response->assertOk()
            ->assertJsonPath('data.is_exclusive', false)
            ->assertJsonPath('data.exclusive_slots_taken', 3);

        $this->assertFalse($formerElite->fresh()->is_exclusive);
    }

    public function test_a_freed_slot_can_be_granted_again(): void
    {
        $faces = [];
        for ($i = 0; $i < 4; $i++) {
            $faces[] = $this->makeEliteFace(['is_exclusive' => true]);
        }
        $fifth = $this->makeEliteFace(['is_exclusive' => false]);

        $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$faces[0]->uuid}", ['is_exclusive' => false])
            ->assertOk();

        $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$fifth->uuid}", ['is_exclusive' => true])
            ->assertOk()
            ->assertJsonPath('data.exclusive_slots_taken', 4);
    }

    public function test_exclusivity_is_not_granted_while_another_grant_holds_the_lock(): void
    {
        $face = $this->makeEliteFace(['is_exclusive' => false]);

        $lock = Cache::lock(FaceExclusivityService::LOCK_KEY, 10);
        $this->assertTrue($lock->get());

        try {
            $response = $this->withToken($this->adminToken)
                ->putJson("/api/v1/admin/faces/{$face->uuid}", ['is_exclusive' => true]);
        } finally {
            $lock->release();
        }

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['is_exclusive'])
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->assertFalse($face->fresh()->is_exclusive);
    }

    public function test_exclusive_slots_are_exposed_on_admin_show_and_index(): void
    {
        $this->makeEliteFace(['is_exclusive' => true]);
        $face = $this->makeEliteFace(['is_exclusive' => true]);

        $this->withToken($this->adminToken)
            ->getJson("/api/v1/admin/faces/{$face->uuid}")
            ->assertOk()
            ->assertJsonPath('data.is_exclusive', true)
            ->assertJsonPath('data.exclusive_slots_taken', 2)
            ->assertJsonPath('data.exclusive_slots_max', 4);

        $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/faces')
            ->assertOk()
            ->assertJsonPath('data.0.exclusive_slots_taken', 2)
            ->assertJsonPath('data.1.exclusive_slots_taken', 2);
    }

    public function test_update_with_invalid_data_returns_422(): void
    {
        $face = Face::factory()->create();

        $response = $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$face->uuid}", [
                'categories' => ['invalid_category'],
            ]);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'error' => ['code', 'message', 'details'],
            ]);
    }

    public function test_update_clears_ville_when_country_changes_away_from_benin(): void
    {
        $face = Face::factory()->create([
            'pays' => 'Bénin',
            'ville' => 'Cotonou',
        ]);

        $response = $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$face->uuid}", [
                'pays' => 'Togo',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.pays', 'Togo')
            ->assertJsonPath('data.ville', null);

        $this->assertDatabaseHas('faces', [
            'id' => $face->id,
            'pays' => 'Togo',
            'ville' => null,
        ]);
    }

    public function test_update_rejects_pays_outside_the_list_but_keeps_the_stored_legacy_value(): void
    {
        $face = Face::factory()->create(['pays' => 'Béni', 'ville' => null]);

        $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$face->uuid}", ['pays' => 'Béninoise'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['pays']);

        $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$face->uuid}", ['pays' => 'Béni', 'bio' => 'ok'])
            ->assertOk();
    }

    public function test_update_username_uniqueness_validation(): void
    {
        $face1 = Face::factory()->create(['username' => 'taken_username']);
        $face2 = Face::factory()->create(['username' => 'my_username']);

        $response = $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$face2->uuid}", [
                'username' => 'taken_username',
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('error.details.username.0', "Ce nom d'utilisateur est déjà utilisé.");
    }

    public function test_update_username_allows_keeping_own_username(): void
    {
        $face = Face::factory()->create(['username' => 'my_username']);

        $response = $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$face->uuid}", [
                'username' => 'my_username',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.username', 'my_username');
    }

    public function test_admin_cannot_set_a_reserved_username(): void
    {
        $face = Face::factory()->create(['username' => 'my_username']);

        foreach (['options', 'admin'] as $reserved) {
            $this->withToken($this->adminToken)
                ->putJson("/api/v1/admin/faces/{$face->uuid}", ['username' => $reserved])
                ->assertStatus(422)
                ->assertJsonStructure(['error' => ['details' => ['username']]]);
        }

        $this->assertDatabaseHas('faces', ['id' => $face->id, 'username' => 'my_username']);
    }

    public function test_admin_username_follows_the_public_format_rules(): void
    {
        $face = Face::factory()->create(['username' => 'my_username']);

        foreach (['ab', 'Has Space', str_repeat('a', 51)] as $candidate) {
            $this->withToken($this->adminToken)
                ->putJson("/api/v1/admin/faces/{$face->uuid}", ['username' => $candidate])
                ->assertStatus(422)
                ->assertJsonStructure(['error' => ['details' => ['username']]]);
        }
    }

    public function test_admin_can_edit_another_field_while_the_username_is_legacy(): void
    {
        $face = Face::factory()->create(['username' => 'Jean.Dupont']);

        $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$face->uuid}", [
                'username' => 'Jean.Dupont',
                'bio' => 'Nouvelle bio',
            ])
            ->assertOk()
            ->assertJsonPath('data.username', 'Jean.Dupont')
            ->assertJsonPath('data.bio', 'Nouvelle bio');

        $this->assertDatabaseHas('faces', ['id' => $face->id, 'username' => 'Jean.Dupont', 'bio' => 'Nouvelle bio']);
    }

    // ─── DESTROY ──────────────────────────────────────────────────

    public function test_delete_face_and_associated_user(): void
    {
        $face = Face::factory()->create();
        $user = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);

        $response = $this->withToken($this->adminToken)
            ->deleteJson("/api/v1/admin/faces/{$face->uuid}");

        $response->assertOk()
            ->assertJsonPath('message', 'Profil Face supprimé avec succès');

        $this->assertDatabaseMissing('faces', ['id' => $face->id]);
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_delete_face_removes_all_video_files_from_disk(): void
    {
        Storage::fake('public');

        $face = Face::factory()->create([
            'presentation_video' => 'pres.mp4',
            'presentation_video_light' => 'pres-light.mp4',
            'presentation_video_thumbnail' => 'pres-thumb.jpg',
        ]);
        User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        FaceVideo::factory()->create([
            'face_id' => $face->id, 'type' => FaceVideoType::Acting, 'position' => 1,
            'filename' => 'act.mp4', 'light_filename' => 'act-light.mp4', 'thumbnail' => 'act-thumb.jpg',
        ]);
        FaceVideo::factory()->create([
            'face_id' => $face->id, 'type' => FaceVideoType::Ugc, 'position' => 1,
            'filename' => 'ugc.mp4', 'light_filename' => 'ugc-light.mp4', 'thumbnail' => 'ugc-thumb.jpg',
        ]);

        $paths = [
            'videos/faces/acting/act.mp4',
            'videos/faces/acting/act-light.mp4',
            'videos/faces/acting/thumbnails/act-thumb.jpg',
            'videos/faces/ugc/ugc.mp4',
            'videos/faces/ugc/ugc-light.mp4',
            'videos/faces/ugc/thumbnails/ugc-thumb.jpg',
            'videos/faces/presentation/pres.mp4',
            'videos/faces/presentation/pres-light.mp4',
            'videos/faces/presentation/thumbnails/pres-thumb.jpg',
        ];
        foreach ($paths as $path) {
            Storage::disk('public')->put($path, 'x');
        }

        $this->withToken($this->adminToken)
            ->deleteJson("/api/v1/admin/faces/{$face->uuid}")
            ->assertOk();

        foreach ($paths as $path) {
            Storage::disk('public')->assertMissing($path);
        }
    }

    public function test_delete_blocked_by_active_candidatures(): void
    {
        $face = Face::factory()->create();
        $producer = Producer::factory()->create();
        $producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $producer->id,
        ]);
        $mission = Mission::factory()->create(['producer_id' => $producer->id]);

        Candidature::factory()->create([
            'face_id' => $face->id,
            'mission_id' => $mission->id,
            'status' => CandidatureStatus::Accepted,
        ]);

        $response = $this->withToken($this->adminToken)
            ->deleteJson("/api/v1/admin/faces/{$face->uuid}");

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'active_candidatures')
            ->assertJsonPath('error.message', 'Impossible de supprimer ce profil. Des candidatures actives existent.');

        $this->assertDatabaseHas('faces', ['id' => $face->id]);
    }

    public function test_delete_allowed_with_completed_candidatures_only(): void
    {
        $face = Face::factory()->create();
        User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        $producer = Producer::factory()->create();
        User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $producer->id,
        ]);
        $mission = Mission::factory()->create(['producer_id' => $producer->id]);

        Candidature::factory()->create([
            'face_id' => $face->id,
            'mission_id' => $mission->id,
            'status' => CandidatureStatus::Completed,
        ]);

        $response = $this->withToken($this->adminToken)
            ->deleteJson("/api/v1/admin/faces/{$face->uuid}");

        $response->assertOk();
        $this->assertDatabaseMissing('faces', ['id' => $face->id]);
    }

    // ─── DESTROY : GARDE ESCROW (spec-admin-delete-escrow-guard) ──

    public function test_delete_blocked_by_locked_candidature_escrow(): void
    {
        // Candidature terminale (Completed) — la garde candidatures-actives est
        // silencieuse — mais son escrow est resté Locked à tort. Seule la garde
        // escrow doit bloquer : c'est exactement la classe de bug ciblée.
        $face = Face::factory()->create();
        User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        $producer = Producer::factory()->create();
        $mission = Mission::factory()->create([
            'producer_id' => $producer->id,
            'status' => MissionStatus::Closed,
        ]);
        $candidature = Candidature::factory()->create([
            'face_id' => $face->id,
            'mission_id' => $mission->id,
            'status' => CandidatureStatus::Completed,
        ]);

        $payment = MissionPayment::create([
            'mission_id' => $mission->id,
            'producer_id' => $producer->id,
            'nombre_faces_retenues' => 1,
            'budget_par_face' => 100000,
            'montant_sous_total' => 100000,
            'commission_producteur' => 10000,
            'montant_total_producteur' => 110000,
            'commission_faces_total' => 10000,
            'montant_total_faces' => 90000,
            'status' => MissionPaymentStatus::Paid,
            'paid_at' => now(),
        ]);
        MissionPaymentCandidature::create([
            'mission_payment_id' => $payment->id,
            'candidature_id' => $candidature->id,
            'face_id' => $face->id,
            'montant_face_recoit' => 90000,
            'escrow_status' => EscrowStatus::Locked,
            'locked_at' => now(),
        ]);

        $response = $this->withToken($this->adminToken)
            ->deleteJson("/api/v1/admin/faces/{$face->uuid}");

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'locked_escrow')
            ->assertJsonPath('error.message', 'Impossible de supprimer ce profil : des fonds sont encore bloqués en séquestre. Dénouez le(s) deal(s) concerné(s) avant suppression.');

        // Lecture pure : rien n'a bougé.
        $this->assertDatabaseHas('faces', ['id' => $face->id]);
        $this->assertDatabaseHas('mission_payment_candidatures', [
            'candidature_id' => $candidature->id,
            'escrow_status' => EscrowStatus::Locked->value,
        ]);
    }

    public function test_delete_blocked_by_wallet_balance_returns_the_shared_409(): void
    {
        $face = Face::factory()->create();
        $user = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        $user->forceFill(['balance' => 5000])->save();

        $this->withToken($this->adminToken)
            ->deleteJson("/api/v1/admin/faces/{$face->uuid}")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'ACCOUNT_DELETION_BLOCKED');

        $this->assertDatabaseHas('faces', ['id' => $face->id]);
        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_delete_blocked_by_pending_withdrawal_returns_the_shared_409(): void
    {
        $face = Face::factory()->create();
        $user = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        \App\Models\WithdrawalRequest::factory()->create(['user_id' => $user->id, 'status' => 'pending']);

        $this->withToken($this->adminToken)
            ->deleteJson("/api/v1/admin/faces/{$face->uuid}")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'ACCOUNT_DELETION_BLOCKED');

        $this->assertDatabaseHas('faces', ['id' => $face->id]);
    }

    public function test_delete_blocked_by_locked_booking_escrow(): void
    {
        $face = Face::factory()->create();
        $faceUser = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        $booking = Booking::factory()->create(['face_id' => $faceUser->id]);
        EscrowTransaction::factory()->create([
            'booking_id' => $booking->id,
            'status' => EscrowStatus::Locked->value,
        ]);

        $response = $this->withToken($this->adminToken)
            ->deleteJson("/api/v1/admin/faces/{$face->uuid}");

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'locked_escrow');

        $this->assertDatabaseHas('faces', ['id' => $face->id]);
        $this->assertDatabaseHas('escrow_transactions', [
            'booking_id' => $booking->id,
            'status' => EscrowStatus::Locked->value,
        ]);
    }

    public function test_delete_allowed_when_booking_escrow_released(): void
    {
        // Escrow présent mais Released (déjà dénoué) : la garde escrow ne doit PAS
        // bloquer — elle ne remonte que du Locked. La suppression procède.
        $face = Face::factory()->create();
        $faceUser = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        $booking = Booking::factory()->create(['face_id' => $faceUser->id]);
        EscrowTransaction::factory()->released()->create(['booking_id' => $booking->id]);

        $response = $this->withToken($this->adminToken)
            ->deleteJson("/api/v1/admin/faces/{$face->uuid}");

        $response->assertOk()
            ->assertJsonPath('message', 'Profil Face supprimé avec succès');

        $this->assertDatabaseMissing('faces', ['id' => $face->id]);
        $this->assertDatabaseMissing('users', ['id' => $faceUser->id]);
    }

    // ─── AUTH GUARDS ──────────────────────────────────────────────

    public function test_returns_401_for_unauthenticated_request(): void
    {
        $response = $this->getJson('/api/v1/admin/faces');
        $response->assertUnauthorized();
    }

    public function test_returns_403_for_non_admin_user(): void
    {
        $face = Face::factory()->create();
        $user = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withToken($token)
            ->getJson('/api/v1/admin/faces');

        $response->assertForbidden();
    }

    // ─── Subscription tier and exclusivity exposed to the admin ────

    public function test_admin_show_exposes_subscription_tier_for_active_subscriber(): void
    {
        $face = Face::factory()->create(['is_exclusive' => false]);
        FaceSubscription::factory()->active()->create(['face_id' => $face->id]);

        $response = $this->withToken($this->adminToken)
            ->getJson("/api/v1/admin/faces/{$face->uuid}");

        $response->assertOk()
            ->assertJsonPath('data.is_exclusive', false)
            ->assertJsonPath('data.subscription_tier', 'pro');

        $this->assertArrayNotHasKey('is_featured_by_subscription', $response->json('data'));
    }

    public function test_admin_show_exposes_free_subscription_tier_when_no_active_subscription(): void
    {
        $face = Face::factory()->create(['is_exclusive' => false]);
        FaceSubscription::factory()->expired()->create(['face_id' => $face->id]);

        $response = $this->withToken($this->adminToken)
            ->getJson("/api/v1/admin/faces/{$face->uuid}");

        $response->assertOk()
            ->assertJsonPath('data.is_exclusive', false)
            ->assertJsonPath('data.subscription_tier', 'free');
    }

    public function test_admin_show_reports_the_exclusivity_flag_and_the_live_tier_independently(): void
    {
        $exclusiveElite = Face::factory()->create(['is_exclusive' => true]);
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $exclusiveElite->id]);

        $plainElite = Face::factory()->create(['is_exclusive' => false]);
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $plainElite->id]);

        // Flag left behind by a lapsed Élite subscription, before the hourly job drops it.
        $lapsedElite = Face::factory()->create(['is_exclusive' => true]);
        FaceSubscription::factory()->elite()->expired()->create(['face_id' => $lapsedElite->id]);

        $this->withToken($this->adminToken)
            ->getJson("/api/v1/admin/faces/{$exclusiveElite->uuid}")
            ->assertOk()
            ->assertJsonPath('data.is_exclusive', true)
            ->assertJsonPath('data.subscription_tier', 'elite');

        $this->withToken($this->adminToken)
            ->getJson("/api/v1/admin/faces/{$plainElite->uuid}")
            ->assertOk()
            ->assertJsonPath('data.is_exclusive', false)
            ->assertJsonPath('data.subscription_tier', 'elite');

        $this->withToken($this->adminToken)
            ->getJson("/api/v1/admin/faces/{$lapsedElite->uuid}")
            ->assertOk()
            ->assertJsonPath('data.is_exclusive', true)
            ->assertJsonPath('data.subscription_tier', 'free');
    }

    public function test_admin_index_exposes_subscription_tier_for_each_face(): void
    {
        $activeSubscriber = Face::factory()->create([
            'prenom' => 'Active Subscriber',
            'created_at' => now()->subHour(),
        ]);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $activeSubscriber->id]);
        FaceSubscription::factory()->active()->create(['face_id' => $activeSubscriber->id]);

        $freeFace = Face::factory()->create([
            'prenom' => 'Free Face',
            'created_at' => now()->subDay(),
        ]);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $freeFace->id]);

        $response = $this->withToken($this->adminToken)
            ->getJson('/api/v1/admin/faces');

        $response->assertOk()
            ->assertJsonPath('data.0.id', $activeSubscriber->uuid)
            ->assertJsonPath('data.0.subscription_tier', 'pro')
            ->assertJsonPath('data.1.id', $freeFace->uuid)
            ->assertJsonPath('data.1.subscription_tier', 'free');
    }

    public function test_producer_view_does_not_expose_subscription_tier(): void
    {
        $face = Face::factory()->create(['is_exclusive' => false]);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);
        FaceSubscription::factory()->active()->create(['face_id' => $face->id]);

        $producer = Producer::factory()->create();
        $producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $producer->id,
        ]);
        $producerToken = $producerUser->createToken('producer-token')->plainTextToken;

        $response = $this->withToken($producerToken)
            ->getJson("/api/v1/producer/candidates/{$face->uuid}");

        $response->assertOk();
        $body = $response->json('data');
        $this->assertArrayNotHasKey('is_exclusive', $body);
        $this->assertArrayNotHasKey('exclusive_slots_taken', $body);
        $this->assertArrayNotHasKey('exclusive_slots_max', $body);
        $this->assertArrayNotHasKey('is_featured_by_subscription', $body);
        $this->assertArrayNotHasKey('subscription_tier', $body);
    }

    public function test_face_owner_profile_does_not_expose_subscription_tier(): void
    {
        $face = Face::factory()->create(['is_exclusive' => false]);
        FaceSubscription::factory()->active()->create(['face_id' => $face->id]);

        $faceUser = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        $faceToken = $faceUser->createToken('face-token')->plainTextToken;

        $response = $this->withToken($faceToken)
            ->getJson('/api/v1/face/profile');

        $response->assertOk();
        $body = $response->json('data');
        $this->assertArrayNotHasKey('is_exclusive', $body);
        $this->assertArrayNotHasKey('exclusive_slots_taken', $body);
        $this->assertArrayNotHasKey('exclusive_slots_max', $body);
        $this->assertArrayNotHasKey('is_featured_by_subscription', $body);
        $this->assertArrayNotHasKey('subscription_tier', $body);
    }

    public function test_admin_show_exposes_starter_subscription_tier(): void
    {
        $face = Face::factory()->create(['is_exclusive' => false]);
        FaceSubscription::factory()->starter()->active()->create(['face_id' => $face->id]);

        $response = $this->withToken($this->adminToken)
            ->getJson("/api/v1/admin/faces/{$face->uuid}");

        $response->assertOk()
            ->assertJsonPath('data.subscription_tier', 'starter');
    }

    public function test_admin_show_exposes_elite_subscription_tier(): void
    {
        $face = Face::factory()->create(['is_exclusive' => false]);
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $face->id]);

        $response = $this->withToken($this->adminToken)
            ->getJson("/api/v1/admin/faces/{$face->uuid}");

        $response->assertOk()
            ->assertJsonPath('data.subscription_tier', 'elite');
    }

    public function test_admin_update_ignores_the_clothing_sizes(): void
    {
        $face = Face::factory()->create(['nom' => 'Avant']);

        $this->withToken($this->adminToken)
            ->putJson("/api/v1/admin/faces/{$face->uuid}", [
                'nom' => 'Après',
                'taille_tshirt' => 'XL',
                'taille_veste' => 'XL',
                'taille_pantalon' => 40,
                'pointure' => 42,
            ])
            ->assertOk();

        $fresh = $face->fresh();
        $this->assertSame('Après', $fresh->nom);
        $this->assertNull($fresh->taille_tshirt);
        $this->assertNull($fresh->taille_veste);
        $this->assertNull($fresh->taille_pantalon);
        $this->assertNull($fresh->pointure);
    }
}
