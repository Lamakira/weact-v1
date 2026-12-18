<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\PriceProofKind;
use App\Models\Booking;
use App\Models\Mission;
use App\Models\PriceProof;
use App\Support\UploadedMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stockage des preuves de prix (#315), calque ProductPhotoService::attach : appelé DANS la
 * transaction de création du booking ou de la mission. Les fichiers sont écrits sur le disque
 * UGC privé puis les lignes créées ; sur exception, les fichiers déjà écrits sont supprimés
 * (la base revient en arrière, pas le disque) et l'exception remonte pour annuler la création.
 *
 * Photo : nettoyée de ses métadonnées par UploadedMedia::storeImage. PDF : contenu vérifié
 * (en-tête `%PDF-`), stocké sous un nom UUID ; le nom d'origine n'est gardé que pour l'affichage.
 */
class PriceProofService
{
    private const IMAGE_MIMES = ['jpg' => 'image/jpeg', 'png' => 'image/png'];

    /**
     * @param  list<UploadedFile>  $files
     * @param  list<string>  $links
     */
    public function attach(Booking|Mission $owner, array $files, array $links): void
    {
        $disk = PriceProof::disk();
        $stored = [];

        try {
            foreach ($files as $file) {
                [$path, $mime] = $this->store($disk, $file);
                $stored[] = $path;

                $owner->priceProofs()->create([
                    'kind' => PriceProofKind::File,
                    'path' => $path,
                    'mime_type' => $mime,
                    'original_name' => Str::limit($file->getClientOriginalName(), 250, ''),
                ]);
            }

            foreach ($links as $link) {
                $owner->priceProofs()->create([
                    'kind' => PriceProofKind::Link,
                    'url' => trim($link),
                ]);
            }
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk($disk)->delete($path);
            }

            throw $e;
        }
    }

    /** Efface fichiers et lignes des preuves d'un owner (avant la suppression d'une mission). */
    public function detachAll(Booking|Mission $owner): void
    {
        foreach ($owner->priceProofs()->get() as $proof) {
            $this->deleteFile($proof);
            $proof->delete();
        }
    }

    public function deleteFile(PriceProof $proof): void
    {
        if ($proof->path !== null) {
            Storage::disk(PriceProof::disk())->delete($proof->path);
        }
    }

    /**
     * @return array{0: string, 1: string} chemin stocké et type MIME servi
     */
    private function store(string $disk, UploadedFile $file): array
    {
        if ($this->isPdf($file)) {
            $path = PriceProof::DIRECTORY.'/'.Str::uuid()->toString().'.pdf';
            $stream = fopen((string) $file->getRealPath(), 'rb');
            if ($stream === false) {
                throw new \RuntimeException('Cannot read uploaded PDF.');
            }

            try {
                $written = Storage::disk($disk)->put($path, $stream);
            } finally {
                fclose($stream);
            }

            if ($written === false) {
                throw new \RuntimeException("Failed to store price proof [{$path}] on disk [{$disk}].");
            }

            return [$path, 'application/pdf'];
        }

        $filename = UploadedMedia::storeImage($disk, PriceProof::DIRECTORY, $file, 'price_proof_files');
        $extension = pathinfo($filename, PATHINFO_EXTENSION);

        return [PriceProof::DIRECTORY.'/'.$filename, self::IMAGE_MIMES[$extension] ?? 'image/jpeg'];
    }

    /** PDF reconnu à son contenu, jamais à son nom ni au type annoncé par le navigateur. */
    private function isPdf(UploadedFile $file): bool
    {
        $source = $file->getRealPath();
        if ($source === false) {
            throw ValidationException::withMessages(['price_proof_files' => ['Format de fichier non supporté.']]);
        }

        $head = (string) file_get_contents($source, false, null, 0, 5);

        return $head === '%PDF-';
    }
}
