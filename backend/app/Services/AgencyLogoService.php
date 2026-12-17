<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\GenerateAgencyLogoThumbnail;
use App\Models\Producer;
use App\Support\UploadedMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class AgencyLogoService
{
    private const STORAGE_PATH = 'logos/agencies';

    private const THUMBNAIL_PATH = 'logos/agencies/thumbnails';

    /**
     * Upload a logo for an Agency Producer ; la vignette est générée par un job de queue.
     *
     * @return array{logo: string, thumbnail: string|null}
     *
     * @throws InvalidArgumentException If producer is not an Agency
     */
    public function uploadLogo(Producer $producer, UploadedFile $logo): array
    {
        // Verify producer is Agency type
        if (! $producer->isAgency()) {
            throw new InvalidArgumentException('Only Agency producers can upload logos.');
        }

        // Original ré-encodé (EXIF supprimé), extension dérivée du contenu
        $filename = UploadedMedia::storeImage('public', self::STORAGE_PATH, $logo, 'logo');

        // L'ancien logo (et sa vignette) n'est supprimé qu'APRÈS le stockage réussi du nouveau.
        $this->deleteLogo($producer);

        // Aucun décodage dans la requête (memory_limit FPM) : la vignette est générée par
        // un job de queue ; la colonne reste null (URL de vignette null) en attendant.
        $producer->update([
            'agency_logo' => $filename,
            'agency_logo_thumbnail' => null,
        ]);

        dispatch(new GenerateAgencyLogoThumbnail($producer->id, $filename));

        return [
            'logo' => $filename,
            'thumbnail' => null,
        ];
    }

    /**
     * Le logo et sa vignette, chemins sur le disque « public ».
     *
     * @return list<string>
     */
    public static function files(Producer $producer): array
    {
        $files = [];

        if ($producer->agency_logo) {
            // Nom dérivé de la vignette (même uuid, .jpg) : supprimé même si la colonne est encore null.
            $files[] = self::THUMBNAIL_PATH.'/'.pathinfo((string) $producer->agency_logo, PATHINFO_FILENAME).'.jpg';
            $files[] = self::STORAGE_PATH.'/'.$producer->agency_logo;
        }

        if ($producer->agency_logo_thumbnail) {
            $files[] = self::THUMBNAIL_PATH.'/'.$producer->agency_logo_thumbnail;
        }

        return $files;
    }

    /**
     * Delete logo and thumbnail for a Producer.
     */
    public function deleteLogo(Producer $producer): bool
    {
        $deleted = false;
        $disk = Storage::disk('public');

        // Le modèle a pu être chargé avant que le job de vignette ne réclame sa colonne
        // (suppression de compte, ré-upload) : on relit pour ne pas orpheliner la vignette.
        if ($producer->exists) {
            $producer->refresh();
        }

        foreach (self::files($producer) as $path) {
            if ($disk->exists($path)) {
                $disk->delete($path);
                $deleted = true;
            }
        }

        // Clear the database fields
        if ($producer->agency_logo || $producer->agency_logo_thumbnail) {
            $producer->update([
                'agency_logo' => null,
                'agency_logo_thumbnail' => null,
            ]);
        }

        return $deleted;
    }
}
