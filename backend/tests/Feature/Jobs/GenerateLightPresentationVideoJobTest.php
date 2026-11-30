<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Jobs\GenerateLightVideo;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\User;
use App\Services\PresentationVideoService;
use App\Support\MediaMetadataCleaner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsMediaFixtures;
use Tests\TestCase;

/**
 * Lot 3 (#251) : version légère 720p de la vidéo de présentation, fabriquée par le
 * job GenerateLightVideo avec de vrais fichiers générés par ffmpeg.
 */
class GenerateLightPresentationVideoJobTest extends TestCase
{
    use BuildsMediaFixtures;
    use RefreshDatabase;

    private const DIR = 'videos/faces/presentation';

    private const THUMB_DIR = 'videos/faces/presentation/thumbnails';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{face: Face, user: User}
     */
    private function makeStarterFace(array $attributes = []): array
    {
        $face = Face::factory()->create($attributes);
        $user = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        FaceSubscription::factory()->starter()->active()->create(['face_id' => $face->id]);

        return ['face' => $face, 'user' => $user];
    }

    /**
     * Vidéo réelle de 1 s, lourde (crf 10), avec un tag de localisation.
     */
    private function heavyVideo(string $path, int $width = 1280, int $height = 960): void
    {
        $args = [
            '-f', 'lavfi', '-i', "testsrc2=duration=1:size={$width}x{$height}:rate=15",
            '-f', 'lavfi', '-i', 'sine=duration=1', '-c:a', 'aac',
            '-c:v', 'libx264', '-crf', '10', '-metadata', 'location=+06.3703+002.3912/', $path,
        ];

        if (! $this->ffmpeg($args)) {
            $this->markTestSkipped('ffmpeg indisponible.');
        }
    }

    private function heavyUpload(): UploadedFile
    {
        $src = tempnam(sys_get_temp_dir(), 'lp').'.mp4';
        $this->heavyVideo($src);

        return new UploadedFile($src, 'presentation.mp4', 'video/mp4', null, true);
    }

    /**
     * Face + original posé sur le disque, sans passer par l'envoi.
     *
     * @param  \Closure(string): void  $fixture
     */
    private function storedPresentation(\Closure $fixture): Face
    {
        $face = Face::factory()->create(['presentation_video' => 'original-'.uniqid().'.mp4']);
        Storage::disk('public')->makeDirectory(self::DIR);
        $fixture(Storage::disk('public')->path(self::DIR.'/'.$face->presentation_video));

        return $face;
    }

    /**
     * @return array{width: int, height: int}
     */
    private function dimensions(string $path): array
    {
        $bin = (string) config('ffmpeg.ffprobe_binary', '/usr/bin/ffprobe');
        exec(escapeshellarg($bin).' -v error -select_streams v:0 -show_entries stream=width,height -of json '.escapeshellarg($path), $out);
        $data = json_decode(implode("\n", $out), true);

        return [
            'width' => (int) ($data['streams'][0]['width'] ?? 0),
            'height' => (int) ($data['streams'][0]['height'] ?? 0),
        ];
    }

    /**
     * @return list<string>
     */
    private function filesInDir(string $dir = self::DIR): array
    {
        $files = Storage::disk('public')->files($dir);
        sort($files);

        return $files;
    }

    /**
     * @param  list<string>  $filenames
     * @return list<string>
     */
    private function paths(array $filenames, string $dir = self::DIR): array
    {
        $paths = array_map(fn (string $name): string => $dir.'/'.$name, $filenames);
        sort($paths);

        return $paths;
    }

    private function assertLightVersion(Face $face): void
    {
        $face->refresh();
        $this->assertNotNull($face->presentation_video_light);
        $this->assertNotSame($face->presentation_video, $face->presentation_video_light);

        $disk = Storage::disk('public');
        $original = $disk->path(self::DIR.'/'.$face->presentation_video);
        $light = $disk->path(self::DIR.'/'.$face->presentation_video_light);

        $this->assertFileExists($original);
        $this->assertFileExists($light);
        $this->assertLessThan(filesize($original), filesize($light));
        $measured = $this->dimensions($light);
        $this->assertSame(['width' => 960, 'height' => 720], $measured);
        $this->assertLessThanOrEqual(720, min($measured['width'], $measured['height']), 'plus petit côté ≤ 720');
        $this->assertFalse(MediaMetadataCleaner::videoHasMetadata($light));
        $this->assertSame(
            $this->paths([$face->presentation_video, $face->presentation_video_light]),
            $this->filesInDir(),
            'aucun temporaire laissé à côté de l\'original et de sa version légère',
        );
        $this->assertSame(asset('storage/'.self::DIR.'/'.$face->presentation_video_light), $face->presentation_video_url);
        $this->assertSame(asset('storage/'.self::DIR.'/'.$face->presentation_video), $face->presentation_video_hd_url);
    }

    // =========================================================================
    // Envoi
    // =========================================================================

    public function test_upload_then_job_produces_a_lighter_720p_version_without_metadata(): void
    {
        ['face' => $face, 'user' => $user] = $this->makeStarterFace();

        // File sync (phpunit.xml) : le job tourne à la fin de l'envoi.
        $response = $this->actingAs($user)
            ->post('/api/v1/face/presentation-video', ['video' => $this->heavyUpload()], ['Accept' => 'application/json'])
            ->assertCreated();

        $this->assertLightVersion($face);
        $face->refresh();
        $this->assertSame($face->presentation_video_url, $response->json('data.presentation_video_url'));
        $this->assertSame($face->presentation_video_hd_url, $response->json('data.presentation_video_hd_url'));
    }

    public function test_upload_queues_the_job_and_encodes_nothing_in_the_request(): void
    {
        Queue::fake([GenerateLightVideo::class]);
        ['face' => $face, 'user' => $user] = $this->makeStarterFace();

        $response = $this->actingAs($user)
            ->post('/api/v1/face/presentation-video', ['video' => $this->heavyUpload()], ['Accept' => 'application/json'])
            ->assertCreated();

        $face->refresh();
        $this->assertNull($face->presentation_video_light);
        $this->assertNull($response->json('data.presentation_video_hd_url'));
        $this->assertSame(asset('storage/'.self::DIR.'/'.$face->presentation_video), $response->json('data.presentation_video_url'));
        $this->assertSame($this->paths([$face->presentation_video]), $this->filesInDir());

        Queue::assertPushed(
            GenerateLightVideo::class,
            fn (GenerateLightVideo $job): bool => $job->targetType === GenerateLightVideo::TYPE_PRESENTATION
                && $job->targetId === $face->id
                && $job->expectedFilename === $face->presentation_video,
        );
    }

    // =========================================================================
    // Encodage
    // =========================================================================

    public function test_dirty_original_gets_a_clean_light_version(): void
    {
        $face = $this->storedPresentation(fn (string $path) => $this->heavyVideo($path));
        $this->assertTrue(MediaMetadataCleaner::videoHasMetadata(Storage::disk('public')->path(self::DIR.'/'.$face->presentation_video)));

        GenerateLightVideo::forPresentation($face)->handle();

        $this->assertLightVersion($face);
    }

    public function test_encoder_failure_keeps_the_original_served_logs_and_never_throws(): void
    {
        Log::spy();
        $face = $this->storedPresentation(fn (string $path) => $this->heavyVideo($path));
        config(['ffmpeg.ffmpeg_binary' => '/nonexistent/ffmpeg']);

        GenerateLightVideo::dispatchSync(GenerateLightVideo::TYPE_PRESENTATION, $face->id, $face->presentation_video);

        $face->refresh();
        $this->assertNull($face->presentation_video_light);
        $this->assertSame(asset('storage/'.self::DIR.'/'.$face->presentation_video), $face->presentation_video_url);
        $this->assertNull($face->presentation_video_hd_url);
        $this->assertSame($this->paths([$face->presentation_video]), $this->filesInDir());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'GenerateLightVideo'))
            ->once();
    }

    public function test_light_file_takes_the_mode_of_the_original_whatever_the_worker_umask(): void
    {
        $face = $this->storedPresentation(fn (string $path) => $this->heavyVideo($path));
        $original = Storage::disk('public')->path(self::DIR.'/'.$face->presentation_video);
        chmod($original, 0644);

        // Worker au umask restrictif : ffmpeg écrirait la sortie en 0600, illisible par nginx.
        $previous = umask(0077);
        try {
            GenerateLightVideo::dispatchSync(GenerateLightVideo::TYPE_PRESENTATION, $face->id, $face->presentation_video);
        } finally {
            umask($previous);
        }

        $light = Storage::disk('public')->path(self::DIR.'/'.$face->refresh()->presentation_video_light);
        clearstatcache();
        $this->assertSame(0644, fileperms($light) & 0777);
    }

    // =========================================================================
    // Remplacement et suppression
    // =========================================================================

    public function test_replacing_deletes_the_old_light_version_and_builds_a_new_one(): void
    {
        ['face' => $face] = $this->makeStarterFace([
            'presentation_video' => 'old.mp4',
            'presentation_video_light' => 'old-light.mp4',
            'presentation_video_thumbnail' => 'old.jpg',
        ]);
        Storage::disk('public')->put(self::DIR.'/old.mp4', 'old');
        Storage::disk('public')->put(self::DIR.'/old-light.mp4', 'old light');
        Storage::disk('public')->put(self::THUMB_DIR.'/old.jpg', 'old thumb');

        app(PresentationVideoService::class)->uploadPresentationVideo($face, $this->heavyUpload());

        $this->assertLightVersion($face);
        $this->assertNotSame('old-light.mp4', $face->presentation_video_light);
        $this->assertSame($this->paths([$face->presentation_video_thumbnail], self::THUMB_DIR), $this->filesInDir(self::THUMB_DIR));
    }

    public function test_replacing_with_a_stale_model_still_deletes_the_light_version_claimed_meanwhile(): void
    {
        Queue::fake([GenerateLightVideo::class]);
        ['face' => $face] = $this->makeStarterFace(['presentation_video' => 'old.mp4']);
        Storage::disk('public')->put(self::DIR.'/old.mp4', 'old');

        // Le job de l'ancienne vidéo réclame sa version légère après le chargement du modèle.
        Storage::disk('public')->put(self::DIR.'/old-light.mp4', 'old light');
        Face::query()->whereKey($face->id)->update(['presentation_video_light' => 'old-light.mp4']);
        $this->assertNull($face->presentation_video_light);

        app(PresentationVideoService::class)->uploadPresentationVideo($face, $this->heavyUpload());

        $fresh = $face->fresh();
        $this->assertNotNull($fresh);
        $this->assertNull($fresh->presentation_video_light, 'la colonne ne pointe plus vers l\'ancienne version légère');
        $this->assertSame(asset('storage/'.self::DIR.'/'.$fresh->presentation_video), $fresh->presentation_video_url);
        $this->assertSame($this->paths([$fresh->presentation_video]), $this->filesInDir());
    }

    public function test_deleting_also_deletes_the_light_version(): void
    {
        ['face' => $face, 'user' => $user] = $this->makeStarterFace([
            'presentation_video' => 'original.mp4',
            'presentation_video_light' => 'light.mp4',
            'presentation_video_thumbnail' => 'thumb.jpg',
        ]);
        Storage::disk('public')->put(self::DIR.'/original.mp4', 'original');
        Storage::disk('public')->put(self::DIR.'/light.mp4', 'light');
        Storage::disk('public')->put(self::THUMB_DIR.'/thumb.jpg', 'thumb');

        $this->actingAs($user)->deleteJson('/api/v1/face/presentation-video')->assertOk();

        $this->assertSame([], $this->filesInDir());
        $this->assertSame([], $this->filesInDir(self::THUMB_DIR));
        $this->assertNull($face->refresh()->presentation_video_light);
    }

    public function test_deleting_with_a_stale_model_still_deletes_the_light_version_claimed_meanwhile(): void
    {
        $face = Face::factory()->create(['presentation_video' => 'original.mp4']);
        Storage::disk('public')->put(self::DIR.'/original.mp4', 'original');

        // Le job réclame la version légère après le chargement du modèle.
        Storage::disk('public')->put(self::DIR.'/light.mp4', 'light');
        Face::query()->whereKey($face->id)->update(['presentation_video_light' => 'light.mp4']);
        $this->assertNull($face->presentation_video_light);

        app(PresentationVideoService::class)->deletePresentationVideo($face);

        $fresh = $face->fresh();
        $this->assertNotNull($fresh);
        $this->assertNull($fresh->presentation_video);
        $this->assertNull($fresh->presentation_video_light);
        $this->assertNull($fresh->presentation_video_url);
        $this->assertSame([], $this->filesInDir());
    }

    // =========================================================================
    // Courses : remplacement pendant le traitement de l'ancienne vidéo
    // =========================================================================

    public function test_old_job_running_after_a_replacement_leaves_no_file_and_no_wrong_light_version(): void
    {
        ['face' => $face] = $this->makeStarterFace(['presentation_video' => 'old.mp4']);
        Storage::disk('public')->makeDirectory(self::DIR);
        $this->heavyVideo(Storage::disk('public')->path(self::DIR.'/old.mp4'));
        $oldJob = new GenerateLightVideo(GenerateLightVideo::TYPE_PRESENTATION, $face->id, 'old.mp4');

        // Remplacement réel (son propre job tourne en file sync), puis le job de l'ancienne.
        app(PresentationVideoService::class)->uploadPresentationVideo($face, $this->heavyUpload());
        $face->refresh();
        $newLight = $face->presentation_video_light;
        $this->assertNotNull($newLight);

        $oldJob->handle();

        $this->assertSame($newLight, $face->refresh()->presentation_video_light);
        $this->assertSame($this->paths([$face->presentation_video, $newLight]), $this->filesInDir());
    }

    public function test_replaced_between_encoding_and_claim_leaves_no_light_file(): void
    {
        $face = $this->storedPresentation(fn (string $path) => file_put_contents($path, str_repeat('x', 10_000)));

        Process::fake(function ($process) use ($face) {
            Face::query()->whereKey($face->id)->update(['presentation_video' => 'other.mp4']);
            $cmd = $process->command;
            file_put_contents((string) end($cmd), 'light');

            return Process::result();
        });

        $dispatched = $face->presentation_video;
        GenerateLightVideo::dispatchSync(GenerateLightVideo::TYPE_PRESENTATION, $face->id, $dispatched);

        $this->assertNull($face->refresh()->presentation_video_light);
        $this->assertSame($this->paths([$dispatched]), $this->filesInDir(), 'aucune version légère orpheline');
    }

    public function test_deleted_during_encoding_leaves_no_file(): void
    {
        $face = $this->storedPresentation(fn (string $path) => file_put_contents($path, str_repeat('x', 10_000)));

        Process::fake(function ($process) use ($face) {
            app(PresentationVideoService::class)->deletePresentationVideo($face);
            $cmd = $process->command;
            file_put_contents((string) end($cmd), 'light');

            return Process::result();
        });

        GenerateLightVideo::dispatchSync(GenerateLightVideo::TYPE_PRESENTATION, $face->id, (string) $face->presentation_video);

        $this->assertNull($face->refresh()->presentation_video_light);
        $this->assertSame([], $this->filesInDir());
    }
}
