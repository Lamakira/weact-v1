<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Face;
use App\Models\FaceVideo;
use App\Services\PresentationVideoService;
use App\Support\LightVideoEncoder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Fabrique la version légère 720p d'une vidéo (lot 3) à côté de l'original, sur le
 * disque `public` (LightVideoEncoder), puis la réclame en base. Tant qu'elle n'existe
 * pas, ou si l'encodage échoue, l'API sert l'original.
 *
 * Même convention que GenerateImageVariants : la cible est portée par
 * (type, id, nom de l'original au dispatch) et relue par id ; une ligne supprimée
 * ou un original remplacé entre-temps est un no-op journalisé, et aucune exception
 * autre qu'une QueryException ne sort du job (pas d'empoisonnement de la file).
 *
 * Course avec la suppression : la réclamation se fait sous `lockForUpdate`, par une
 * mise à jour conditionnelle (original inchangé, pas déjà de version légère) ; la
 * suppression relit la colonne légère sous le même verrou. Si la réclamation ne
 * touche aucune ligne, le fichier produit est supprimé : jamais d'orphelin.
 */
class GenerateLightVideo implements ShouldQueue
{
    use Queueable;

    /**
     * Borne explicite (secondes), STRICTEMENT inférieure à `retry_after` de la connexion
     * de queue (150 s) ; le process ffmpeg est borné à 130 s (LightVideoEncoder). Sur
     * dépassement, le job est marqué en échec et n'est jamais rejoué : l'original reste
     * servi, la commande de rattrapage pourra reprendre.
     */
    public int $timeout = 140;

    public bool $failOnTimeout = true;

    public int $tries = 1;

    public const TYPE_FACE_VIDEO = 'face_video';

    public const TYPE_PRESENTATION = 'presentation';

    public function __construct(
        public readonly string $targetType,
        public readonly int $targetId,
        public readonly string $expectedFilename,
    ) {
        // Attendre le commit de la transaction englobante : le job relit la ligne par id.
        $this->afterCommit = true;
    }

    public static function forFaceVideo(FaceVideo $video): self
    {
        return new self(self::TYPE_FACE_VIDEO, (int) $video->getKey(), $video->filename);
    }

    public static function forPresentation(Face $face): self
    {
        return new self(self::TYPE_PRESENTATION, (int) $face->getKey(), (string) $face->presentation_video);
    }

    public function handle(): void
    {
        $model = $this->resolveTarget();

        if ($model === null) {
            // Ligne supprimée entre le dispatch et l'exécution (ou type inconnu).
            $this->skip('cible introuvable');

            return;
        }

        $layout = self::layoutFor($model);

        if ($model->getAttribute($layout['original_column']) !== $this->expectedFilename) {
            $this->skip('original remplacé depuis le dispatch');

            return;
        }

        if ($model->getAttribute($layout['light_column']) !== null) {
            $this->skip('version légère déjà présente');

            return;
        }

        $dir = $layout['dir'];
        $disk = Storage::disk('public');
        $source = $disk->path($dir.'/'.$this->expectedFilename);

        if (! is_file($source)) {
            $this->skip('fichier original absent');

            return;
        }

        // Nom UUID neuf (jamais celui de l'original : même dossier, même extension).
        $uuid = Str::uuid()->toString();
        $lightFilename = $uuid.'.mp4';
        $temp = $disk->path($dir.'/'.$uuid.'.encoding.'.bin2hex(random_bytes(6)).'.mp4');
        $final = $disk->path($dir.'/'.$lightFilename);

        try {
            $lighter = LightVideoEncoder::encode($source, $temp);
        } catch (\Throwable $e) {
            @unlink($temp);

            // Source illisible, codec, timeout : déterministe, un retry n'y peut rien.
            Log::warning('GenerateLightVideo: échec d\'encodage, original servi', [
                ...$this->context(),
                'exception' => $e::class,
                'exception_message' => $e->getMessage(),
            ]);

            return;
        }

        if (! $lighter) {
            $this->skip('version légère pas plus légère que l\'original');

            return;
        }

        if (! @rename($temp, $final)) {
            @unlink($temp);
            Log::warning('GenerateLightVideo: renommage du temporaire impossible, original servi', $this->context());

            return;
        }

        // Mode de l'original (comme VideoMetadataStripper) : l'umask du worker pourrait
        // sinon rendre la version légère illisible par nginx.
        $perms = @fileperms($source);
        if ($perms !== false) {
            @chmod($final, $perms & 0777);
        }

        try {
            $claimed = DB::transaction(function () use ($model, $layout, $lightFilename): bool {
                $model->newQuery()->whereKey($this->targetId)->lockForUpdate()->first();

                return $model->newQuery()
                    ->whereKey($this->targetId)
                    ->where($layout['original_column'], $this->expectedFilename)
                    ->whereNull($layout['light_column'])
                    ->toBase()
                    ->update([$layout['light_column'] => $lightFilename]) === 1;
            });
        } catch (QueryException $e) {
            // Infra : on relance, mais sans laisser le fichier produit orphelin.
            @unlink($final);

            throw $e;
        }

        if (! $claimed) {
            @unlink($final);
            $this->skip('cible supprimée ou modifiée pendant l\'encodage');
        }
    }

    private function resolveTarget(): FaceVideo|Face|null
    {
        return match ($this->targetType) {
            self::TYPE_FACE_VIDEO => FaceVideo::find($this->targetId),
            self::TYPE_PRESENTATION => Face::find($this->targetId),
            default => null,
        };
    }

    /**
     * Disposition par cible : colonne de l'original, colonne de la version légère et
     * dossier commun sur le disque `public`.
     *
     * @return array{original_column: string, light_column: string, dir: string}
     */
    private static function layoutFor(FaceVideo|Face $model): array
    {
        if ($model instanceof Face) {
            return [
                'original_column' => 'presentation_video',
                'light_column' => 'presentation_video_light',
                'dir' => PresentationVideoService::STORAGE_PATH,
            ];
        }

        return [
            'original_column' => 'filename',
            'light_column' => 'light_filename',
            'dir' => 'videos/faces/'.$model->type->value,
        ];
    }

    private function skip(string $reason): void
    {
        Log::info('GenerateLightVideo: '.$reason.', job ignoré', $this->context());
    }

    /**
     * @return array<string, mixed>
     */
    private function context(): array
    {
        return [
            'target_type' => $this->targetType,
            'target_id' => $this->targetId,
            'expected_filename' => $this->expectedFilename,
        ];
    }
}
