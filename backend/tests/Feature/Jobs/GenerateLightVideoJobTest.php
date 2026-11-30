<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Jobs\GenerateLightVideo;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\FaceVideo;
use App\Models\User;
use App\Services\FaceVideoService;
use App\Support\MediaMetadataCleaner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsMediaFixtures;
use Tests\TestCase;

/**
 * Lot 3 (#250) : version légère 720p des vidéos de portfolio, fabriquée par le
 * job GenerateLightVideo avec de vrais fichiers générés par ffmpeg.
 */
class GenerateLightVideoJobTest extends TestCase
{
    use BuildsMediaFixtures;
    use RefreshDatabase;

    private const DIR = 'videos/faces/acting';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    /**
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

        return ['face' => $face, 'user' => $user];
    }

    /**
     * Vidéo réelle de 1 s, lourde (crf 10), avec un tag de localisation.
     */
    private function heavyVideo(string $path, int $width, int $height, bool $withAudio = true): void
    {
        $args = ['-f', 'lavfi', '-i', "testsrc2=duration=1:size={$width}x{$height}:rate=15"];
        if ($withAudio) {
            array_push($args, '-f', 'lavfi', '-i', 'sine=duration=1', '-c:a', 'aac');
        }
        array_push($args, '-c:v', 'libx264', '-crf', '10', '-metadata', 'location=+06.3703+002.3912/', $path);

        if (! $this->ffmpeg($args)) {
            $this->markTestSkipped('ffmpeg indisponible.');
        }
    }

    /**
     * Vidéo réelle déjà petite et très compressée : la réencoder ne gagne rien.
     */
    private function tinyCompressedVideo(string $path): void
    {
        if (! $this->ffmpeg(['-f', 'lavfi', '-i', 'testsrc=duration=2:size=320x240:rate=25', '-c:v', 'libx264', '-crf', '45', $path])) {
            $this->markTestSkipped('ffmpeg indisponible.');
        }
    }

    /**
     * Ligne + original posés sur le disque, sans passer par l'envoi.
     *
     * @param  \Closure(string): void  $fixture
     */
    private function storedVideo(\Closure $fixture): FaceVideo
    {
        $video = FaceVideo::factory()->acting()->create(['filename' => 'original-'.uniqid().'.mp4']);
        Storage::disk('public')->makeDirectory(self::DIR);
        $fixture(Storage::disk('public')->path(self::DIR.'/'.$video->filename));

        return $video;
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
    private function filesInDir(): array
    {
        $files = Storage::disk('public')->files(self::DIR);
        sort($files);

        return $files;
    }

    private function assertLightVersion(FaceVideo $video, int $expectedWidth, int $expectedHeight): void
    {
        $video->refresh();
        $this->assertNotNull($video->light_filename);
        $this->assertNotSame($video->filename, $video->light_filename);

        $disk = Storage::disk('public');
        $original = $disk->path(self::DIR.'/'.$video->filename);
        $light = $disk->path(self::DIR.'/'.$video->light_filename);

        $this->assertFileExists($original);
        $this->assertFileExists($light);
        $this->assertLessThan(filesize($original), filesize($light));
        $measured = $this->dimensions($light);
        $this->assertSame(['width' => $expectedWidth, 'height' => $expectedHeight], $measured);
        $this->assertLessThanOrEqual(720, min($measured['width'], $measured['height']), 'plus petit côté ≤ 720');
        $this->assertFalse(MediaMetadataCleaner::videoHasMetadata($light));
        $expected = [self::DIR.'/'.$video->filename, self::DIR.'/'.$video->light_filename];
        sort($expected);
        $this->assertSame($expected, $this->filesInDir(), 'aucun temporaire laissé à côté de l\'original et de sa version légère');
    }

    // =========================================================================
    // Envoi
    // =========================================================================

    public function test_upload_then_job_produces_a_lighter_720p_version_without_metadata(): void
    {
        ['user' => $user] = $this->makeProFace();
        $src = tempnam(sys_get_temp_dir(), 'lv').'.mp4';
        $this->heavyVideo($src, 1280, 960);

        // File sync (phpunit.xml) : le job tourne à la fin de l'envoi.
        $this->actingAs($user)
            ->post('/api/v1/face/videos', [
                'type' => 'acting',
                'video' => new UploadedFile($src, 'clip.mp4', 'video/mp4', null, true),
            ], ['Accept' => 'application/json'])
            ->assertCreated();

        $video = FaceVideo::query()->sole();
        $this->assertLightVersion($video, 960, 720);
    }

    public function test_upload_queues_the_job_and_encodes_nothing_in_the_request(): void
    {
        Queue::fake([GenerateLightVideo::class]);

        ['user' => $user] = $this->makeProFace();
        $src = tempnam(sys_get_temp_dir(), 'lv').'.mp4';
        $this->heavyVideo($src, 1280, 960);

        $response = $this->actingAs($user)
            ->post('/api/v1/face/videos', [
                'type' => 'acting',
                'video' => new UploadedFile($src, 'clip.mp4', 'video/mp4', null, true),
            ], ['Accept' => 'application/json'])
            ->assertCreated();

        $video = FaceVideo::query()->sole();
        $this->assertNull($video->light_filename);
        $this->assertNull($response->json('data.video_hd_url'));
        $this->assertSame([self::DIR.'/'.$video->filename], $this->filesInDir());

        Queue::assertPushed(
            GenerateLightVideo::class,
            fn (GenerateLightVideo $job): bool => $job->targetType === GenerateLightVideo::TYPE_FACE_VIDEO
                && $job->targetId === $video->id
                && $job->expectedFilename === $video->filename,
        );
    }

    // =========================================================================
    // Encodage
    // =========================================================================

    public function test_dirty_landscape_original_gets_a_clean_light_version(): void
    {
        $video = $this->storedVideo(fn (string $path) => $this->heavyVideo($path, 1280, 960));
        $this->assertTrue(MediaMetadataCleaner::videoHasMetadata(Storage::disk('public')->path(self::DIR.'/'.$video->filename)));

        (new GenerateLightVideo(GenerateLightVideo::TYPE_FACE_VIDEO, $video->id, $video->filename))->handle();

        $this->assertLightVersion($video, 960, 720);
    }

    public function test_portrait_original_has_its_short_side_brought_down_to_720(): void
    {
        $video = $this->storedVideo(fn (string $path) => $this->heavyVideo($path, 1080, 1920, withAudio: false));

        GenerateLightVideo::dispatchSync(GenerateLightVideo::TYPE_FACE_VIDEO, $video->id, $video->filename);

        $this->assertLightVersion($video, 720, 1280);
    }

    public function test_small_but_heavy_original_gets_a_light_version_at_the_same_dimensions(): void
    {
        // 640x360 (petit côté < 720) encodée sans perte : lourde, donc un gain existe, mais jamais d'agrandissement.
        $video = $this->storedVideo(function (string $path): void {
            if (! $this->ffmpeg(['-f', 'lavfi', '-i', 'testsrc2=duration=1:size=640x360:rate=15', '-c:v', 'libx264', '-crf', '0', $path])) {
                $this->markTestSkipped('ffmpeg indisponible.');
            }
        });

        GenerateLightVideo::dispatchSync(GenerateLightVideo::TYPE_FACE_VIDEO, $video->id, $video->filename);

        $this->assertLightVersion($video, 640, 360);
    }

    public function test_job_is_pushed_on_the_configured_media_queue(): void
    {
        Queue::fake();
        config(['queue.media_queue' => 'encodage']);

        $video = FaceVideo::factory()->acting()->create(['filename' => 'original.mp4']);

        dispatch(GenerateLightVideo::forFaceVideo($video));

        Queue::assertPushedOn('encodage', GenerateLightVideo::class);
    }

    public function test_media_queue_defaults_to_the_default_queue(): void
    {
        $this->assertSame('default', config('queue.media_queue'));
    }

    public function test_small_video_without_gain_gets_no_light_version_and_no_extra_file(): void
    {
        $video = $this->storedVideo(fn (string $path) => $this->tinyCompressedVideo($path));

        GenerateLightVideo::dispatchSync(GenerateLightVideo::TYPE_FACE_VIDEO, $video->id, $video->filename);

        $this->assertNull($video->refresh()->light_filename);
        $this->assertSame([self::DIR.'/'.$video->filename], $this->filesInDir());
        $this->assertNull($video->video_hd_url);
        $this->assertSame(asset('storage/'.self::DIR.'/'.$video->filename), $video->video_url);
    }

    public function test_light_file_takes_the_mode_of_the_original_whatever_the_worker_umask(): void
    {
        $video = $this->storedVideo(fn (string $path) => $this->heavyVideo($path, 1280, 960));
        $original = Storage::disk('public')->path(self::DIR.'/'.$video->filename);
        chmod($original, 0644);

        // Worker au umask restrictif : ffmpeg écrirait la sortie en 0600, illisible par nginx.
        $previous = umask(0077);
        try {
            GenerateLightVideo::dispatchSync(GenerateLightVideo::TYPE_FACE_VIDEO, $video->id, $video->filename);
        } finally {
            umask($previous);
        }

        $light = Storage::disk('public')->path(self::DIR.'/'.$video->refresh()->light_filename);
        clearstatcache();
        $this->assertSame(0644, fileperms($light) & 0777);
    }

    public function test_encoder_failure_keeps_the_original_served_logs_and_never_throws(): void
    {
        Log::spy();
        $video = $this->storedVideo(fn (string $path) => $this->heavyVideo($path, 1280, 960));
        config(['ffmpeg.ffmpeg_binary' => '/nonexistent/ffmpeg']);

        GenerateLightVideo::dispatchSync(GenerateLightVideo::TYPE_FACE_VIDEO, $video->id, $video->filename);

        $this->assertNull($video->refresh()->light_filename);
        $this->assertSame(asset('storage/'.self::DIR.'/'.$video->filename), $video->video_url);
        $this->assertSame([self::DIR.'/'.$video->filename], $this->filesInDir());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'GenerateLightVideo'))
            ->once();
    }

    public function test_corrupt_original_logs_a_warning_and_leaves_no_file(): void
    {
        Log::spy();
        $video = $this->storedVideo(fn (string $path) => file_put_contents($path, str_repeat('not a video', 1000)));

        GenerateLightVideo::dispatchSync(GenerateLightVideo::TYPE_FACE_VIDEO, $video->id, $video->filename);

        $this->assertNull($video->refresh()->light_filename);
        $this->assertSame([self::DIR.'/'.$video->filename], $this->filesInDir());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'GenerateLightVideo'))
            ->once();
    }

    public function test_queued_job_keeps_the_130_second_encoder_timeout(): void
    {
        Process::fake();
        $video = $this->storedVideo(fn (string $path) => file_put_contents($path, 'video'));

        GenerateLightVideo::dispatchSync(GenerateLightVideo::TYPE_FACE_VIDEO, $video->id, $video->filename);

        Process::assertRan(fn (PendingProcess $process): bool => $process->timeout === 130);
    }

    // =========================================================================
    // Courses : ligne supprimée ou original remplacé
    // =========================================================================

    public function test_job_for_a_deleted_video_is_a_no_op(): void
    {
        $video = $this->storedVideo(fn (string $path) => $this->heavyVideo($path, 1280, 960));
        $filename = $video->filename;
        $video->delete();

        GenerateLightVideo::dispatchSync(GenerateLightVideo::TYPE_FACE_VIDEO, $video->id, $filename);

        $this->assertSame([self::DIR.'/'.$filename], $this->filesInDir(), 'aucune version légère ni temporaire');
    }

    public function test_job_for_a_replaced_original_is_a_no_op(): void
    {
        $video = $this->storedVideo(fn (string $path) => $this->heavyVideo($path, 1280, 960));
        $dispatched = $video->filename;
        FaceVideo::query()->whereKey($video->id)->update(['filename' => 'other.mp4']);

        GenerateLightVideo::dispatchSync(GenerateLightVideo::TYPE_FACE_VIDEO, $video->id, $dispatched);

        $this->assertNull($video->refresh()->light_filename);
        $this->assertSame([self::DIR.'/'.$dispatched], $this->filesInDir());
    }

    public function test_video_deleted_during_encoding_leaves_no_file(): void
    {
        $video = $this->storedVideo(fn (string $path) => file_put_contents($path, str_repeat('x', 10_000)));

        // ffmpeg « réussit » en écrivant une sortie plus légère, pendant que la Face
        // supprime la vidéo (service réel : original + miniature effacés).
        Process::fake(function ($process) use ($video) {
            app(FaceVideoService::class)->deleteVideo($video);
            $cmd = $process->command;
            file_put_contents((string) end($cmd), 'light');

            return Process::result();
        });

        GenerateLightVideo::dispatchSync(GenerateLightVideo::TYPE_FACE_VIDEO, $video->id, $video->filename);

        $this->assertDatabaseMissing('face_videos', ['id' => $video->id]);
        $this->assertSame([], $this->filesInDir());
    }

    public function test_original_replaced_during_encoding_leaves_no_light_file(): void
    {
        $video = $this->storedVideo(fn (string $path) => file_put_contents($path, str_repeat('x', 10_000)));

        Process::fake(function ($process) use ($video) {
            FaceVideo::query()->whereKey($video->id)->update(['filename' => 'other.mp4']);
            $cmd = $process->command;
            file_put_contents((string) end($cmd), 'light');

            return Process::result();
        });

        $dispatched = $video->filename;
        GenerateLightVideo::dispatchSync(GenerateLightVideo::TYPE_FACE_VIDEO, $video->id, $dispatched);

        $this->assertNull($video->refresh()->light_filename);
        $this->assertSame([self::DIR.'/'.$dispatched], $this->filesInDir(), 'aucune version légère orpheline');
    }

    // =========================================================================
    // Suppression
    // =========================================================================

    public function test_deleting_a_video_also_deletes_its_light_version(): void
    {
        ['face' => $face, 'user' => $user] = $this->makeProFace();
        $video = FaceVideo::factory()->acting()->create([
            'face_id' => $face->id,
            'filename' => 'original.mp4',
            'light_filename' => 'light.mp4',
        ]);
        Storage::disk('public')->put(self::DIR.'/original.mp4', 'original');
        Storage::disk('public')->put(self::DIR.'/light.mp4', 'light');

        $this->actingAs($user)->deleteJson("/api/v1/face/videos/{$video->uuid}")->assertOk();

        $this->assertSame([], $this->filesInDir());
    }

    public function test_deleting_with_a_stale_model_still_deletes_the_light_version_claimed_meanwhile(): void
    {
        $video = FaceVideo::factory()->acting()->create(['filename' => 'original.mp4']);
        Storage::disk('public')->put(self::DIR.'/original.mp4', 'original');

        // Le job réclame la version légère après le chargement du modèle.
        Storage::disk('public')->put(self::DIR.'/light.mp4', 'light');
        FaceVideo::query()->whereKey($video->id)->update(['light_filename' => 'light.mp4']);
        $this->assertNull($video->light_filename);

        app(FaceVideoService::class)->deleteVideo($video);

        $this->assertSame([], $this->filesInDir());
    }
}
