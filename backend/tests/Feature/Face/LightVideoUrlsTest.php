<?php

declare(strict_types=1);

namespace Tests\Feature\Face;

use App\Enums\FaceVideoType;
use App\Models\Admin;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\FaceVideo;
use App\Models\Producer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lot 3 (#250) : l'API de lecture sert la version légère dans `video_url` et
 * l'original dans `video_hd_url` (null sans version légère), avec le même
 * masquage par palier sur les quatre surfaces.
 */
class LightVideoUrlsTest extends TestCase
{
    use RefreshDatabase;

    private const ACTING_ORIGINAL = 'acting-original.mp4';

    private const ACTING_LIGHT = 'acting-light.mp4';

    private const LOCKED_ORIGINAL = 'locked-original.mp4';

    private const LOCKED_LIGHT = 'locked-light.mp4';

    private const UGC_ORIGINAL = 'ugc-original.mp4';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    /**
     * Face Pro : acting n°1 (avec version légère, visible), acting n°2 (avec version
     * légère, hors quota Pro donc masquée aux autres), UGC n°1 (sans version légère,
     * hors palier Pro).
     *
     * @return array{face: Face, user: User}
     */
    private function makeProFace(): array
    {
        $face = Face::factory()->create();
        $user = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $face->id]);

        FaceVideo::factory()->create([
            'face_id' => $face->id, 'type' => FaceVideoType::Acting, 'position' => 1,
            'filename' => self::ACTING_ORIGINAL, 'light_filename' => self::ACTING_LIGHT,
        ]);
        FaceVideo::factory()->create([
            'face_id' => $face->id, 'type' => FaceVideoType::Acting, 'position' => 2,
            'filename' => self::LOCKED_ORIGINAL, 'light_filename' => self::LOCKED_LIGHT,
        ]);
        FaceVideo::factory()->create([
            'face_id' => $face->id, 'type' => FaceVideoType::Ugc, 'position' => 1,
            'filename' => self::UGC_ORIGINAL, 'light_filename' => null,
        ]);

        return ['face' => $face, 'user' => $user];
    }

    private function url(string $type, string $filename): string
    {
        return asset('storage/videos/faces/'.$type.'/'.$filename);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function videosByOriginal(TestResponse $response, string $path): array
    {
        $byOriginal = [];
        foreach ((array) $response->json($path) as $video) {
            $this->assertArrayNotHasKey('light_filename', $video);
            $this->assertArrayNotHasKey('filename', $video);
            $key = basename((string) ($video['video_hd_url'] ?? $video['video_url']));
            $byOriginal[$key] = $video;
        }

        return $byOriginal;
    }

    private function assertNonPrivilegedLens(TestResponse $response, string $path): void
    {
        $response->assertOk()->assertJsonCount(1, $path);
        $videos = $this->videosByOriginal($response, $path);

        $this->assertSame($this->url('acting', self::ACTING_LIGHT), $videos[self::ACTING_ORIGINAL]['video_url']);
        $this->assertSame($this->url('acting', self::ACTING_ORIGINAL), $videos[self::ACTING_ORIGINAL]['video_hd_url']);

        // Masquage par palier identique pour les deux URL : rien de la vidéo hors quota ne fuit.
        $this->assertStringNotContainsString(self::LOCKED_ORIGINAL, $response->getContent());
        $this->assertStringNotContainsString(self::LOCKED_LIGHT, $response->getContent());
    }

    private function assertPrivilegedLens(TestResponse $response, string $path): void
    {
        $response->assertOk()->assertJsonCount(3, $path);
        $videos = $this->videosByOriginal($response, $path);

        $this->assertSame($this->url('acting', self::ACTING_LIGHT), $videos[self::ACTING_ORIGINAL]['video_url']);
        $this->assertSame($this->url('acting', self::ACTING_ORIGINAL), $videos[self::ACTING_ORIGINAL]['video_hd_url']);
        $this->assertSame($this->url('acting', self::LOCKED_LIGHT), $videos[self::LOCKED_ORIGINAL]['video_url']);
        $this->assertSame($this->url('acting', self::LOCKED_ORIGINAL), $videos[self::LOCKED_ORIGINAL]['video_hd_url']);

        // Sans version légère : l'original seul, pas d'URL HD.
        $this->assertSame($this->url('ugc', self::UGC_ORIGINAL), $videos[self::UGC_ORIGINAL]['video_url']);
        $this->assertArrayHasKey('video_hd_url', $videos[self::UGC_ORIGINAL]);
        $this->assertNull($videos[self::UGC_ORIGINAL]['video_hd_url']);
    }

    public function test_public_profile_serves_light_url_and_hd_url_within_tier(): void
    {
        ['face' => $face] = $this->makeProFace();

        $this->assertNonPrivilegedLens($this->getJson("/api/v1/public/faces/{$face->username}"), 'data.videos');
    }

    public function test_producer_candidate_profile_serves_light_url_and_hd_url_within_tier(): void
    {
        ['face' => $face] = $this->makeProFace();
        $producer = Producer::factory()->create();
        $producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $producer->id,
        ]);

        $this->assertNonPrivilegedLens(
            $this->actingAs($producerUser)->getJson("/api/v1/producer/candidates/{$face->uuid}"),
            'data.videos',
        );
    }

    /**
     * Face Pro dont l'unique vidéo acting (visible par le palier) n'a pas de version légère.
     */
    private function makeFaceWithVisibleVideoWithoutLightVersion(): Face
    {
        $face = Face::factory()->create();
        User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $face->id]);
        FaceVideo::factory()->create([
            'face_id' => $face->id, 'type' => FaceVideoType::Acting, 'position' => 1,
            'filename' => self::ACTING_ORIGINAL, 'light_filename' => null,
        ]);

        return $face;
    }

    private function assertOriginalServedWithoutHdUrl(TestResponse $response): void
    {
        $response->assertOk()->assertJsonCount(1, 'data.videos');
        $this->assertSame($this->url('acting', self::ACTING_ORIGINAL), $response->json('data.videos.0.video_url'));
        $this->assertArrayHasKey('video_hd_url', $response->json('data.videos.0'));
        $this->assertNull($response->json('data.videos.0.video_hd_url'));
    }

    public function test_public_profile_serves_the_original_without_hd_url_when_there_is_no_light_version(): void
    {
        $face = $this->makeFaceWithVisibleVideoWithoutLightVersion();

        $this->assertOriginalServedWithoutHdUrl($this->getJson("/api/v1/public/faces/{$face->username}"));
    }

    public function test_producer_candidate_profile_serves_the_original_without_hd_url_when_there_is_no_light_version(): void
    {
        $face = $this->makeFaceWithVisibleVideoWithoutLightVersion();
        $producer = Producer::factory()->create();
        $producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $producer->id,
        ]);

        $this->assertOriginalServedWithoutHdUrl(
            $this->actingAs($producerUser)->getJson("/api/v1/producer/candidates/{$face->uuid}"),
        );
    }

    public function test_admin_face_detail_serves_light_url_and_hd_url_for_every_video(): void
    {
        ['face' => $face] = $this->makeProFace();
        $token = Admin::factory()->create()->createToken('admin-token', ['2fa'])->plainTextToken;

        $this->assertPrivilegedLens(
            $this->withToken($token)->getJson("/api/v1/admin/faces/{$face->uuid}"),
            'data.videos',
        );
    }

    public function test_face_space_profile_and_video_list_serve_light_url_and_hd_url(): void
    {
        ['user' => $user] = $this->makeProFace();

        $this->assertPrivilegedLens($this->actingAs($user)->getJson('/api/v1/face/profile'), 'data.videos');
        $this->assertPrivilegedLens($this->actingAs($user)->getJson('/api/v1/face/videos'), 'data');
    }
}
