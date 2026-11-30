<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\GenerateLightVideo;
use App\Models\Face;
use App\Models\FaceVideo;
use App\Services\PresentationVideoService;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class GenerateLightVideosCommand extends Command implements Isolatable
{
    /**
     * @var string
     */
    protected $signature = 'videos:generate-light
        {--dry-run : Compte ce qui serait traité sans rien écrire (ni fichier, ni ligne, ni job)}
        {--queue= : File visée par les jobs (sans option : la file MEDIA_QUEUE, par défaut la file par défaut)}
        {--sync : Encode directement, sans passer par la file}
        {--timeout=600 : Délai de l\'encodeur en secondes, avec --sync}';

    /**
     * @var string
     */
    protected $description = 'Rattrapage des versions légères 720p manquantes (vidéos de portfolio et de présentation) : met un job en file par vidéo, ou encode directement avec --sync. Idempotent : une vidéo qui a sa version légère n\'est jamais retraitée ; une vidéo sans gain (version légère pas plus légère) est retentée à chaque passage.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $sync = (bool) $this->option('sync');
        $queueOption = $this->option('queue');
        $queue = is_string($queueOption) && $queueOption !== '' ? $queueOption : null;
        $timeoutOption = $this->option('timeout');
        $timeout = is_numeric($timeoutOption) && (int) $timeoutOption > 0 ? (int) $timeoutOption : 600;

        $totals = [
            'queued' => 0,
            'processed' => 0,
            'already_done' => 0,
            'missing_sources' => 0,
            'failed' => 0,
            'no_gain' => 0,
            'skipped' => 0,
        ];

        $totals['already_done'] = FaceVideo::query()->whereNotNull('filename')->whereNotNull('light_filename')->count()
            + Face::query()->whereNotNull('presentation_video')->whereNotNull('presentation_video_light')->count();

        $this->processVideos(
            FaceVideo::query()->select(['id', 'type', 'filename', 'light_filename'])->whereNotNull('filename')->whereNull('light_filename'),
            fn (FaceVideo $video): string => $video->storageDirectory().'/'.$video->filename,
            fn (FaceVideo $video): GenerateLightVideo => GenerateLightVideo::forFaceVideo($video, $sync ? $timeout : null),
            $dryRun,
            $sync,
            $queue,
            $totals,
        );

        $this->processVideos(
            Face::query()->select(['id', 'presentation_video', 'presentation_video_light'])->whereNotNull('presentation_video')->whereNull('presentation_video_light'),
            fn (Face $face): string => PresentationVideoService::STORAGE_PATH.'/'.$face->presentation_video,
            fn (Face $face): GenerateLightVideo => GenerateLightVideo::forPresentation($face, $sync ? $timeout : null),
            $dryRun,
            $sync,
            $queue,
            $totals,
        );

        Log::info('videos:generate-light terminé', ['dry_run' => $dryRun, 'sync' => $sync, 'queue' => $queue] + $totals);

        $this->info(sprintf(
            // En simulation, rien n'est mis en file ni traité : on dit ce qui le serait.
            '%s : %d vidéo(s) %s, %d %s, %d déjà faite(s) ignorée(s), %d original(aux) absent(s), %d échec(s), %d sans gain (retentée(s) au prochain passage), %d ignorée(s) car modifiée(s) entre-temps.',
            $dryRun ? 'Dry-run terminé' : 'Rattrapage terminé',
            $totals['queued'],
            $dryRun ? 'à mettre en file' : 'mise(s) en file',
            $totals['processed'],
            $dryRun ? 'à traiter' : 'traitée(s)',
            $totals['already_done'],
            $totals['missing_sources'],
            $totals['failed'],
            $totals['no_gain'],
            $totals['skipped'],
        ));

        // Seule l'exécution directe connaît l'issue des encodages ; une vidéo sans gain
        // n'est pas un échec (sinon chaque passage sortirait en erreur).
        return $totals['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @template TModel of FaceVideo|Face
     *
     * @param  Builder<TModel>  $query
     * @param  \Closure(TModel): string  $originalPath
     * @param  \Closure(TModel): GenerateLightVideo  $makeJob
     * @param  array{queued: int, processed: int, already_done: int, missing_sources: int, failed: int, no_gain: int, skipped: int}  $totals
     */
    private function processVideos(Builder $query, \Closure $originalPath, \Closure $makeJob, bool $dryRun, bool $sync, ?string $queue, array &$totals): void
    {
        $disk = Storage::disk('public');

        $query->chunkById(100, function ($models) use ($disk, $originalPath, $makeJob, $dryRun, $sync, $queue, &$totals): void {
            foreach ($models as $model) {
                if (! is_file($disk->path($originalPath($model)))) {
                    $totals['missing_sources']++;
                    Log::info('videos:generate-light: fichier original absent, vidéo ignorée', [
                        'model' => $model::class,
                        'id' => $model->getKey(),
                    ]);

                    continue;
                }

                if ($dryRun) {
                    $totals[$sync ? 'processed' : 'queued']++;

                    continue;
                }

                $job = $makeJob($model);

                if (! $sync) {
                    if ($queue !== null) {
                        $job->onQueue($queue);
                    }
                    dispatch($job);
                    $totals['queued']++;

                    continue;
                }

                try {
                    $outcome = $job->run();
                } catch (\Throwable $e) {
                    // QueryException relancée par le job : on journalise et on continue.
                    $outcome = GenerateLightVideo::OUTCOME_FAILED;
                    Log::warning('videos:generate-light: échec sur une vidéo, rattrapage poursuivi', [
                        'model' => $model::class,
                        'id' => $model->getKey(),
                        'exception' => $e::class,
                        'exception_message' => $e->getMessage(),
                    ]);
                }

                match ($outcome) {
                    GenerateLightVideo::OUTCOME_GENERATED => $totals['processed']++,
                    GenerateLightVideo::OUTCOME_NO_GAIN => $totals['no_gain']++,
                    GenerateLightVideo::OUTCOME_MISSING_SOURCE => $totals['missing_sources']++,
                    GenerateLightVideo::OUTCOME_FAILED => $totals['failed']++,
                    // Ligne supprimée, original remplacé ou version légère réclamée entre la sélection et l'encodage.
                    default => $totals['skipped']++,
                };
            }
        });
    }
}
