<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;

/**
 * Fabrique la version légère d'une vidéo (lot 3) : H.264 + AAC dans un MP4, petit
 * côté ramené à 720 px s'il est plus grand (jamais agrandi, proportions gardées,
 * dimensions paires), qualité constante, préréglage rapide, `+faststart` pour la
 * lecture progressive.
 *
 * - `-map 0:V:0 -map 0:a:0?` : un seul flux vidéo (sans pochette) et au plus un flux
 *   audio, comme VideoMetadataStripper : les pistes de données des téléphones
 *   (mebx, mett, tmcd, gpmd…) sont écartées.
 * - `-map_metadata -1 -map_chapters -1` : aucune métadonnée (GPS, appareil) ne passe.
 * - L'autorotation de ffmpeg est appliquée avant le filtre : `iw`/`ih` sont les
 *   dimensions affichées, et la sortie est droite, sans matrice de rotation.
 * - Une version qui n'est pas strictement plus légère que l'original est jetée.
 */
final class LightVideoEncoder
{
    /** Le petit côté est ramené à cette valeur s'il est plus grand. */
    public const MAX_SHORT_SIDE = 720;

    /** Borne du process ffmpeg, sous le `$timeout` du job (140 s). */
    public const TIMEOUT_SECONDS = 130;

    /**
     * @return list<string>
     */
    public static function command(string $input, string $output): array
    {
        $side = self::MAX_SHORT_SIDE;

        return [
            (string) config('ffmpeg.ffmpeg_binary', '/usr/bin/ffmpeg'),
            '-y', '-v', 'error',
            '-i', $input,
            '-map', '0:V:0',
            '-map', '0:a:0?',
            '-map_metadata', '-1',
            '-map_chapters', '-1',
            // Portrait : largeur = petit côté ; sinon hauteur = petit côté. Les apostrophes
            // protègent les virgules des expressions pour ffmpeg (pas de shell ici).
            '-vf', "scale='if(gt(ih,iw),trunc(min({$side},iw)/2)*2,-2)':'if(gt(ih,iw),-2,trunc(min({$side},ih)/2)*2)'",
            '-c:v', 'libx264',
            '-preset', 'veryfast',
            '-crf', '26',
            '-pix_fmt', 'yuv420p',
            '-c:a', 'aac',
            '-b:a', '128k',
            '-movflags', '+faststart',
            '-f', 'mp4',
            $output,
        ];
    }

    /**
     * Encode $source vers $output.
     *
     * @param  int|null  $timeoutSeconds  Délai du process ffmpeg ; null = TIMEOUT_SECONDS
     * @return bool true si $output est écrit et strictement plus léger que $source ;
     *              false si l'encodage ne gagne rien ($output supprimé)
     *
     * @throws \RuntimeException Si l'encodage échoue ou dépasse le temps imparti ($output supprimé)
     */
    public static function encode(string $source, string $output, ?int $timeoutSeconds = null): bool
    {
        $sourceSize = @filesize($source);
        if ($sourceSize === false) {
            throw new \RuntimeException('Light video encoding failed: original not found.');
        }

        try {
            try {
                $result = Process::timeout($timeoutSeconds ?? self::TIMEOUT_SECONDS)->run(self::command($source, $output));
            } catch (ProcessTimedOutException) {
                throw new \RuntimeException('Light video encoding failed: ffmpeg timed out.');
            }

            if (! $result->successful()) {
                throw new \RuntimeException('Light video encoding failed: '.trim($result->errorOutput()));
            }

            clearstatcache(true, $output);
            $outputSize = @filesize($output);
            if ($outputSize === false || $outputSize === 0) {
                throw new \RuntimeException('Light video encoding failed: no output written.');
            }
        } catch (\Throwable $e) {
            @unlink($output);

            throw $e;
        }

        if ($outputSize >= $sourceSize) {
            @unlink($output);

            return false;
        }

        return true;
    }
}
