<?php

declare(strict_types=1);

namespace App\Http\Requests\Ugc;

use App\Models\PriceProof;
use App\Support\ImageMetadataStripper;
use App\Support\PriceProofs;
use App\Support\UploadedMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

/**
 * Preuve de prix (#315), partagée par la création d'un booking UGC et la publication d'une
 * mission UGC, et par elles seules : jamais dans MissionValidationRules (UpdateMissionRequest
 * resterait sinon ouvert à l'envoi, leçon ugc-1-3).
 *
 * Fichier : photo JPG ou PNG (règle des photos produit : 8 Mo) ou PDF (10 Mo). Lien : adresse
 * https:// complète. Au plus 5 preuves, fichiers et liens réunis. Toutes facultatives.
 */
trait PriceProofRules
{
    private const PRICE_PROOF_IMAGE_MAX_KB = 8 * 1024;

    private const PRICE_PROOF_PDF_MAX_KB = 10 * 1024;

    private const PRICE_PROOF_TYPE_MESSAGE = 'Chaque preuve de prix doit être une photo (JPG ou PNG) ou un PDF.';

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function priceProofRules(): array
    {
        return [
            'price_proof_files' => ['nullable', 'array', 'max:'.PriceProof::MAX_PER_OWNER],
            'price_proof_files.*' => [
                'bail',
                'file',
                'mimes:jpg,jpeg,png,pdf',
                'max:'.self::PRICE_PROOF_PDF_MAX_KB,
                // Le type se juge aux octets du fichier, jamais à son nom : PDF (`%PDF-`) ou JPEG/PNG.
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $path = $value instanceof UploadedFile ? $value->getRealPath() : false;
                    if ($path === false) {
                        return;
                    }

                    $isPdf = (string) file_get_contents($path, false, null, 0, 5) === '%PDF-';
                    $isImage = ImageMetadataStripper::format($path) !== null;

                    if (! $isPdf && ! $isImage) {
                        $fail(self::PRICE_PROOF_TYPE_MESSAGE);
                    } elseif ($isImage && $value->getSize() > self::PRICE_PROOF_IMAGE_MAX_KB * 1024) {
                        $fail('Chaque photo de preuve ne doit pas dépasser 8 Mo.');
                    }
                },
                UploadedMedia::maxDimensions(),
            ],
            'price_proof_links' => ['nullable', 'array', 'max:'.PriceProof::MAX_PER_OWNER],
            'price_proof_links.*' => ['required', 'string', 'max:2048', 'url:https'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function priceProofMessages(): array
    {
        return [
            'price_proof_files.array' => 'Les preuves de prix doivent être une liste de fichiers.',
            'price_proof_files.max' => 'Vous pouvez joindre au plus :max preuves de prix.',
            'price_proof_files.*.file' => 'Chaque preuve de prix doit être un fichier.',
            'price_proof_files.*.mimes' => self::PRICE_PROOF_TYPE_MESSAGE,
            'price_proof_files.*.max' => 'Chaque PDF ne doit pas dépasser 10 Mo.',
            'price_proof_links.array' => 'Les liens de preuve doivent être une liste.',
            'price_proof_links.max' => 'Vous pouvez joindre au plus :max preuves de prix.',
            'price_proof_links.*.required' => 'Le lien de preuve est vide.',
            'price_proof_links.*.string' => 'Le lien de preuve doit être une adresse web.',
            'price_proof_links.*.max' => 'Le lien de preuve est trop long.',
            'price_proof_links.*.url' => 'Chaque lien doit être une adresse complète qui commence par https://.',
        ];
    }

    /** Preuves jointes à la requête, validées, telles que les services les reçoivent. */
    public function priceProofs(): PriceProofs
    {
        return PriceProofs::fromValidated($this->validated());
    }

    /** Plafond commun aux fichiers et aux liens, posé sur la clé `price_proofs`. */
    protected function validatePriceProofCount(Validator $validator): void
    {
        $files = $this->input('price_proof_files');
        $uploads = $this->file('price_proof_files');
        $links = $this->input('price_proof_links');

        $count = (is_array($uploads) ? count($uploads) : (is_array($files) ? count($files) : 0))
            + (is_array($links) ? count($links) : 0);

        if ($count > PriceProof::MAX_PER_OWNER) {
            $validator->errors()->add(
                'price_proofs',
                'Vous pouvez joindre au plus '.PriceProof::MAX_PER_OWNER.' preuves de prix, fichiers et liens réunis.',
            );
        }
    }
}
