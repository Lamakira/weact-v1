<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Producer;

use App\Enums\ErrorCodes;
use App\Http\Controllers\Controller;
use App\Models\Deliverable;
use App\Support\UploadedMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Streaming des médias livrables (disque privé) pour l'écran de validation
 * Producteur (5A, UGC 4.4). Accès via URL signée (D-4.4.c) : la signature EST
 * la garde (un <video src> ne peut pas porter api.token). response()->file()
 * gère les Range requests (seek). Aucune mutation.
 *
 * Seule exception à la signature : une vidéo retirée par un litige qui a clos le deal (#313).
 * Le livrable est relu à chaque requête, donc un lien émis avant le retrait ne sert plus rien.
 */
class ProducerDeliverableMediaController extends Controller
{
    public function video(Deliverable $deliverable): BinaryFileResponse|JsonResponse
    {
        return $this->withdrawn($deliverable) ?? $this->serve($deliverable->video_path);
    }

    public function thumbnail(Deliverable $deliverable): BinaryFileResponse|JsonResponse
    {
        if ($withdrawn = $this->withdrawn($deliverable)) {
            return $withdrawn;
        }
        abort_if($deliverable->thumbnail_path === null, 404);

        return $this->serve($deliverable->thumbnail_path);
    }

    /**
     * Téléchargement de la vidéo validée (bibliothèque d'assets, UGC 4.7) : sert
     * le video_path avec Content-Disposition: attachment + un nom de fichier
     * lisible (≠ video() qui sert inline pour la lecture <video>). Garde par
     * signature (route dans le groupe `signed`, D-4.7.c).
     */
    public function download(Deliverable $deliverable): BinaryFileResponse|JsonResponse
    {
        if ($withdrawn = $this->withdrawn($deliverable)) {
            return $withdrawn;
        }

        $disk = Storage::disk((string) config('ugc.storage_disk', 'local'));
        $path = $deliverable->video_path;
        abort_unless($disk->exists($path), 404);

        // Extension forcée depuis l'allowlist vidéo : une ligne historique stockée
        // avec une extension client douteuse (.hta, .html…) n'est jamais exposée.
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (! in_array($ext, UploadedMedia::VIDEO_EXTENSIONS, true)) {
            $ext = 'mp4';
        }
        $filename = 'ugc-'.$deliverable->kind->value.'-'.substr($deliverable->uuid, 0, 8).'.'.$ext;

        return response()->download($disk->path($path), $filename); // Content-Disposition: attachment
    }

    /** 410 en JSON quel que soit l'en-tête Accept : un <video> ou un lien ouvert n'en envoie pas. */
    private function withdrawn(Deliverable $deliverable): ?JsonResponse
    {
        return $deliverable->withdrawn_at === null ? null : response()->json(
            ErrorCodes::VideoWithdrawn->envelope('Cette vidéo n\'est plus disponible.'),
            410,
        );
    }

    private function serve(string $path): BinaryFileResponse
    {
        $disk = Storage::disk((string) config('ugc.storage_disk', 'local'));
        abort_unless($disk->exists($path), 404);

        return response()->file($disk->path($path));
    }
}
