<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Deliverable;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Vidéo et miniature d'un livrable UGC pour la fiche admin d'un litige. Même garde que les photos
 * produit et de réception de cette fiche : la signature, car un <video src> ne porte pas api.token.
 * L'URL n'est émise que dans AdminUgcDisputeResource (réponse du back-office).
 *
 * Ne lit pas `withdrawn_at` : une vidéo retirée au Producteur par un litige reste la preuve de
 * l'admin (#313, user story 74).
 */
class AdminDeliverableMediaController extends Controller
{
    public function video(Deliverable $deliverable): BinaryFileResponse
    {
        return $this->serve($deliverable->video_path);
    }

    public function thumbnail(Deliverable $deliverable): BinaryFileResponse
    {
        abort_if($deliverable->thumbnail_path === null, 404);

        return $this->serve($deliverable->thumbnail_path);
    }

    private function serve(string $path): BinaryFileResponse
    {
        $disk = Storage::disk((string) config('ugc.storage_disk', 'local'));
        abort_unless($disk->exists($path), 404);

        return response()->file($disk->path($path));
    }
}
