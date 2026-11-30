<?php

declare(strict_types=1);

namespace Tests\Feature\Commands;

use App\Jobs\GenerateLightVideo;
use App\Models\Face;
use App\Models\FaceVideo;
use App\Services\PresentationVideoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsMediaFixtures;
use Tests\TestCase;

/**
 * Lot 3 (#253) : rattrapage des versions légères des vidéos déjà en ligne
 * (portfolio + présentation) par `videos:generate-light`.
 */
class GenerateLightVideosCommandTest extends TestCase
{
    use BuildsMediaFixtures;
    use RefreshDatabase;

    private const PRESENTATION_DIR = PresentationVideoService::STORAGE_PATH;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    /**
     * Vidéo réelle de 1 s, lourde (crf 10) : sa version légère est plus petite.
     */
    private function heavyVideo(string $path): void
    {
        if (! $this->ffmpeg(['-f', 'lavfi', '-i', 'testsrc2=duration=1:size=1280x720:rate=15', '-c:v', 'libx264', '-crf', '10', $path])) {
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
     * Vidéo de portfolio déjà en ligne, sans version légère ; original posé sur le disque
     * par $fixture (rien posé si null : original absent).
     *
     * @param  (\Closure(string): void)|null  $fixture
     */
    private function legacyPortfolioVideo(?\Closure $fixture = null, ?string $light = null): FaceVideo
    {
        $video = FaceVideo::factory()->acting()->create([
            'filename' => 'original-'.uniqid().'.mp4',
            'light_filename' => $light,
        ]);
        $dir = 'videos/faces/acting';
        Storage::disk('public')->makeDirectory($dir);
        if ($fixture !== null) {
            $fixture(Storage::disk('public')->path($dir.'/'.$video->filename));
        }

        return $video;
    }

    /**
     * @param  (\Closure(string): void)|null  $fixture
     */
    private function legacyPresentationVideo(?\Closure $fixture = null, ?string $light = null): Face
    {
        $face = Face::factory()->create([
            'presentation_video' => 'presentation-'.uniqid().'.mp4',
            'presentation_video_light' => $light,
        ]);
        Storage::disk('public')->makeDirectory(self::PRESENTATION_DIR);
        if ($fixture !== null) {
            $fixture(Storage::disk('public')->path(self::PRESENTATION_DIR.'/'.$face->presentation_video));
        }

        return $face;
    }

    private function placeholder(): \Closure
    {
        return function (string $path): void {
            file_put_contents($path, 'video');
        };
    }

    public function test_default_mode_queues_one_job_per_missing_light_version_on_the_requested_queue(): void
    {
        Queue::fake();

        $video = $this->legacyPortfolioVideo($this->placeholder());
        $face = $this->legacyPresentationVideo($this->placeholder());
        $this->legacyPortfolioVideo($this->placeholder(), light: 'already-light.mp4');
        $this->legacyPresentationVideo($this->placeholder(), light: 'already-light.mp4');
        // Face sans vidéo de présentation : hors champ.
        Face::factory()->create(['presentation_video' => null]);

        $this->artisan('videos:generate-light', ['--queue' => 'media'])
            ->expectsOutputToContain('2 vidéo(s) mise(s) en file, 0 traitée(s), 2 déjà faite(s) ignorée(s), 0 original(aux) absent(s), 0 échec(s), 0 sans gain')
            ->assertSuccessful();

        Queue::assertPushed(GenerateLightVideo::class, 2);
        Queue::assertPushedOn('media', GenerateLightVideo::class, fn (GenerateLightVideo $job): bool => $job->targetType === GenerateLightVideo::TYPE_FACE_VIDEO
            && $job->targetId === $video->id
            && $job->expectedFilename === $video->filename
            && $job->encodeTimeoutSeconds === null);
        Queue::assertPushedOn('media', GenerateLightVideo::class, fn (GenerateLightVideo $job): bool => $job->targetType === GenerateLightVideo::TYPE_PRESENTATION
            && $job->targetId === $face->id
            && $job->expectedFilename === $face->presentation_video
            && $job->encodeTimeoutSeconds === null);
    }

    public function test_default_mode_without_queue_option_uses_the_default_queue_and_skips_missing_originals(): void
    {
        Queue::fake();

        $this->legacyPortfolioVideo($this->placeholder());
        $this->legacyPortfolioVideo();       // original absent du disque
        $this->legacyPresentationVideo();    // original absent du disque

        $this->artisan('videos:generate-light')
            ->expectsOutputToContain('1 vidéo(s) mise(s) en file, 0 traitée(s), 0 déjà faite(s) ignorée(s), 2 original(aux) absent(s), 0 échec(s), 0 sans gain')
            ->assertSuccessful();

        Queue::assertPushed(GenerateLightVideo::class, 1);
        Queue::assertPushed(GenerateLightVideo::class, fn (GenerateLightVideo $job): bool => $job->queue === 'default');
    }

    public function test_default_mode_uses_the_configured_media_queue_and_the_queue_option_wins(): void
    {
        Queue::fake();
        config(['queue.media_queue' => 'encodage']);

        $this->legacyPortfolioVideo($this->placeholder());

        $this->artisan('videos:generate-light')->assertSuccessful();
        Queue::assertPushedOn('encodage', GenerateLightVideo::class);

        $this->artisan('videos:generate-light', ['--queue' => 'rattrapage'])->assertSuccessful();
        Queue::assertPushedOn('rattrapage', GenerateLightVideo::class);
    }

    public function test_dry_run_writes_nothing_and_counts_what_would_be_processed(): void
    {
        Queue::fake();

        $video = $this->legacyPortfolioVideo(fn (string $path) => $this->heavyVideo($path));
        $face = $this->legacyPresentationVideo(fn (string $path) => $this->heavyVideo($path));
        $this->legacyPortfolioVideo();
        $before = Storage::disk('public')->allFiles();

        $this->artisan('videos:generate-light', ['--dry-run' => true])
            ->expectsOutputToContain('Dry-run terminé : 2 vidéo(s) mise(s) en file, 0 traitée(s), 0 déjà faite(s) ignorée(s), 1 original(aux) absent(s), 0 échec(s), 0 sans gain')
            ->assertSuccessful();

        $this->artisan('videos:generate-light', ['--dry-run' => true, '--sync' => true])
            ->expectsOutputToContain('Dry-run terminé : 0 vidéo(s) mise(s) en file, 2 traitée(s), 0 déjà faite(s) ignorée(s), 1 original(aux) absent(s), 0 échec(s), 0 sans gain')
            ->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertSame($before, Storage::disk('public')->allFiles());
        $this->assertNull($video->fresh()->light_filename);
        $this->assertNull($face->fresh()->presentation_video_light);
    }

    public function test_sync_mode_builds_the_missing_light_versions_and_never_reprocesses_them(): void
    {
        $video = $this->legacyPortfolioVideo(fn (string $path) => $this->heavyVideo($path));
        $face = $this->legacyPresentationVideo(fn (string $path) => $this->heavyVideo($path));

        $this->artisan('videos:generate-light', ['--sync' => true])
            ->expectsOutputToContain('Rattrapage terminé : 0 vidéo(s) mise(s) en file, 2 traitée(s), 0 déjà faite(s) ignorée(s), 0 original(aux) absent(s), 0 échec(s), 0 sans gain')
            ->assertSuccessful();

        $video->refresh();
        $face->refresh();
        $this->assertNotNull($video->light_filename);
        $this->assertNotNull($face->presentation_video_light);
        $disk = Storage::disk('public');
        $portfolioLight = $disk->path('videos/faces/acting/'.$video->light_filename);
        $presentationLight = $disk->path(self::PRESENTATION_DIR.'/'.$face->presentation_video_light);
        $this->assertFileExists($portfolioLight);
        $this->assertFileExists($presentationLight);
        $this->assertLessThan(filesize($disk->path('videos/faces/acting/'.$video->filename)), filesize($portfolioLight));
        $this->assertLessThan(filesize($disk->path(self::PRESENTATION_DIR.'/'.$face->presentation_video)), filesize($presentationLight));
        $filesAfterFirstRun = $disk->allFiles();
        $mtimes = [filemtime($portfolioLight), filemtime($presentationLight)];

        // Second passage : rien n'est retraité, aucun fichier en plus, versions légères inchangées.
        $this->artisan('videos:generate-light', ['--sync' => true])
            ->expectsOutputToContain('Rattrapage terminé : 0 vidéo(s) mise(s) en file, 0 traitée(s), 2 déjà faite(s) ignorée(s), 0 original(aux) absent(s), 0 échec(s), 0 sans gain')
            ->assertSuccessful();

        $this->assertSame($filesAfterFirstRun, $disk->allFiles());
        $this->assertSame($video->light_filename, $video->fresh()->light_filename);
        $this->assertSame($face->presentation_video_light, $face->fresh()->presentation_video_light);
        clearstatcache();
        $this->assertSame($mtimes, [filemtime($portfolioLight), filemtime($presentationLight)]);
    }

    public function test_sync_mode_counts_a_video_without_gain_apart_and_still_succeeds(): void
    {
        $video = $this->legacyPortfolioVideo(fn (string $path) => $this->tinyCompressedVideo($path));

        $this->artisan('videos:generate-light', ['--sync' => true])
            ->expectsOutputToContain('0 traitée(s), 0 déjà faite(s) ignorée(s), 0 original(aux) absent(s), 0 échec(s), 1 sans gain')
            ->assertSuccessful();

        $this->assertNull($video->fresh()->light_filename);
        $this->assertSame(['videos/faces/acting/'.$video->filename], Storage::disk('public')->files('videos/faces/acting'));
    }

    public function test_sync_mode_counts_a_video_modified_in_the_meantime_apart_from_the_already_done(): void
    {
        $video = $this->legacyPortfolioVideo($this->placeholder());

        // Original remplacé entre la sélection (chunk) et l'encodage (relecture du job).
        $replaced = false;
        FaceVideo::retrieved(function (FaceVideo $model) use (&$replaced): void {
            if (! $replaced) {
                $replaced = true;
                DB::table('face_videos')->where('id', $model->id)->update(['filename' => 'replaced.mp4']);
            }
        });

        Log::spy();

        $this->artisan('videos:generate-light', ['--sync' => true])
            ->expectsOutputToContain('0 traitée(s), 0 déjà faite(s) ignorée(s), 0 original(aux) absent(s), 0 échec(s), 0 sans gain (retentée(s) au prochain passage), 1 ignorée(s) car modifiée(s) entre-temps')
            ->assertSuccessful();

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []): bool => $message === 'videos:generate-light terminé'
            && ($context['skipped'] ?? null) === 1
            && ($context['already_done'] ?? null) === 0)->once();
        $this->assertNull($video->fresh()->light_filename);
    }

    public function test_sync_mode_reports_an_encoding_failure_and_exits_with_failure(): void
    {
        $broken = $this->legacyPortfolioVideo(fn (string $path) => file_put_contents($path, 'not a video'));
        $good = $this->legacyPresentationVideo(fn (string $path) => $this->heavyVideo($path));

        $this->artisan('videos:generate-light', ['--sync' => true])
            ->expectsOutputToContain('0 vidéo(s) mise(s) en file, 1 traitée(s), 0 déjà faite(s) ignorée(s), 0 original(aux) absent(s), 1 échec(s), 0 sans gain')
            ->assertFailed();

        $this->assertNull($broken->fresh()->light_filename);
        $this->assertNotNull($good->fresh()->presentation_video_light);
    }

    public function test_sync_mode_passes_its_timeout_to_the_encoder(): void
    {
        Process::fake();
        $this->legacyPortfolioVideo($this->placeholder());

        $this->artisan('videos:generate-light', ['--sync' => true, '--timeout' => 900]);

        Process::assertRan(fn (PendingProcess $process): bool => $process->timeout === 900);
    }

    public function test_sync_mode_defaults_to_a_600_second_encoder_timeout(): void
    {
        Process::fake();
        $this->legacyPortfolioVideo($this->placeholder());

        $this->artisan('videos:generate-light', ['--sync' => true]);

        Process::assertRan(fn (PendingProcess $process): bool => $process->timeout === 600);
    }
}
