<?php

declare(strict_types=1);

namespace Tests\Feature\Face;

use App\Models\Admin;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Producer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lot 3 (#251) : l'API de lecture sert la version légère de la vidéo de présentation
 * dans `presentation_video_url` et l'original dans `presentation_video_hd_url` (null
 * sans version légère), avec la même règle de palier pour les deux champs.
 */
class PresentationLightVideoUrlsTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGINAL = 'presentation-original.mp4';

    private const LIGHT = 'presentation-light.mp4';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    /**
     * @return array{face: Face, user: User}
     */
    private function makeFace(?string $light, bool $paying = true): array
    {
        $face = Face::factory()->create([
            'presentation_video' => self::ORIGINAL,
            'presentation_video_light' => $light,
            'presentation_video_thumbnail' => 'thumb.jpg',
        ]);
        $user = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        if ($paying) {
            FaceSubscription::factory()->starter()->active()->create(['face_id' => $face->id]);
        }

        return ['face' => $face, 'user' => $user];
    }

    private function url(string $filename): string
    {
        return asset('storage/videos/faces/presentation/'.$filename);
    }

    private function producerUser(): User
    {
        $producer = Producer::factory()->create();

        return User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $producer->id,
        ]);
    }

    private function adminToken(): string
    {
        return Admin::factory()->create()->createToken('admin-token', ['2fa'])->plainTextToken;
    }

    private function assertServesLightAndHd(TestResponse $response, string $prefix = 'data'): void
    {
        $response->assertOk();
        $this->assertSame($this->url(self::LIGHT), $response->json($prefix.'.presentation_video_url'));
        $this->assertSame($this->url(self::ORIGINAL), $response->json($prefix.'.presentation_video_hd_url'));
        $this->assertStringNotContainsString('"presentation_video_light"', $response->getContent());
    }

    private function assertServesOriginalOnly(TestResponse $response, string $prefix = 'data'): void
    {
        $response->assertOk();
        $this->assertSame($this->url(self::ORIGINAL), $response->json($prefix.'.presentation_video_url'));
        $this->assertArrayHasKey('presentation_video_hd_url', (array) $response->json($prefix));
        $this->assertNull($response->json($prefix.'.presentation_video_hd_url'));
    }

    private function assertBothHidden(TestResponse $response, string $prefix = 'data'): void
    {
        $response->assertOk();
        $this->assertArrayHasKey('presentation_video_hd_url', (array) $response->json($prefix));
        $this->assertNull($response->json($prefix.'.presentation_video_url'));
        $this->assertNull($response->json($prefix.'.presentation_video_hd_url'));
        $this->assertStringNotContainsString(self::ORIGINAL, $response->getContent());
        $this->assertStringNotContainsString(self::LIGHT, $response->getContent());
    }

    // =========================================================================
    // Profil public
    // =========================================================================

    public function test_public_profile_serves_light_url_and_hd_url(): void
    {
        ['face' => $face] = $this->makeFace(self::LIGHT);

        $this->assertServesLightAndHd($this->getJson("/api/v1/public/faces/{$face->username}"));
    }

    public function test_public_profile_without_light_version_serves_the_original_only(): void
    {
        ['face' => $face] = $this->makeFace(null);

        $this->assertServesOriginalOnly($this->getJson("/api/v1/public/faces/{$face->username}"));
    }

    public function test_public_profile_hides_both_urls_below_the_presentation_tier(): void
    {
        ['face' => $face] = $this->makeFace(self::LIGHT, paying: false);

        $this->assertBothHidden($this->getJson("/api/v1/public/faces/{$face->username}"));
    }

    // =========================================================================
    // Candidature côté Producteur
    // =========================================================================

    public function test_producer_candidate_profile_serves_light_url_and_hd_url(): void
    {
        ['face' => $face] = $this->makeFace(self::LIGHT);

        $this->assertServesLightAndHd(
            $this->actingAs($this->producerUser())->getJson("/api/v1/producer/candidates/{$face->uuid}"),
        );
    }

    public function test_producer_candidate_profile_without_light_version_serves_the_original_only(): void
    {
        ['face' => $face] = $this->makeFace(null);

        $this->assertServesOriginalOnly(
            $this->actingAs($this->producerUser())->getJson("/api/v1/producer/candidates/{$face->uuid}"),
        );
    }

    public function test_producer_candidate_profile_hides_both_urls_below_the_presentation_tier(): void
    {
        ['face' => $face] = $this->makeFace(self::LIGHT, paying: false);

        $this->assertBothHidden(
            $this->actingAs($this->producerUser())->getJson("/api/v1/producer/candidates/{$face->uuid}"),
        );
    }

    // =========================================================================
    // Fiche admin (privilégiée : visible quel que soit le palier)
    // =========================================================================

    public function test_admin_face_detail_serves_light_url_and_hd_url_even_below_the_tier(): void
    {
        ['face' => $face] = $this->makeFace(self::LIGHT, paying: false);

        $this->assertServesLightAndHd(
            $this->withToken($this->adminToken())->getJson("/api/v1/admin/faces/{$face->uuid}"),
        );
    }

    public function test_admin_face_detail_without_light_version_serves_the_original_only(): void
    {
        ['face' => $face] = $this->makeFace(null);

        $this->assertServesOriginalOnly(
            $this->withToken($this->adminToken())->getJson("/api/v1/admin/faces/{$face->uuid}"),
        );
    }

    // =========================================================================
    // Espace Face
    // =========================================================================

    public function test_face_space_profile_and_presentation_endpoint_serve_light_url_and_hd_url(): void
    {
        ['user' => $user] = $this->makeFace(self::LIGHT);

        $this->assertServesLightAndHd($this->actingAs($user)->getJson('/api/v1/face/profile'));
        $this->assertServesLightAndHd($this->actingAs($user)->getJson('/api/v1/face/presentation-video'));
    }

    public function test_face_space_without_light_version_serves_the_original_only(): void
    {
        ['user' => $user] = $this->makeFace(null);

        $this->assertServesOriginalOnly($this->actingAs($user)->getJson('/api/v1/face/profile'));
        $this->assertServesOriginalOnly($this->actingAs($user)->getJson('/api/v1/face/presentation-video'));
    }
}
