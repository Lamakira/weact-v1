<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\PriceProofKind;
use App\Http\Controllers\Controller;
use App\Models\PriceProof;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Fichier d'une preuve de prix (#315), servi depuis le disque UGC privé par URL signée, calque
 * ProductPhotoMediaController : la signature est la garde (un lien ouvert dans un nouvel onglet
 * ne porte pas le header api.token). Les URL ne sont émises que par PriceProofResource, dans des
 * réponses réservées au Producteur, à l'admin et à la Face du deal une fois la conversation
 * ouverte. Sans signature : 403.
 *
 * Le type servi est celui stocké à l'envoi (détecté dans le contenu), avec `nosniff`.
 */
class PriceProofMediaController extends Controller
{
    public function show(PriceProof $priceProof): BinaryFileResponse
    {
        abort_if($priceProof->kind !== PriceProofKind::File || $priceProof->path === null, 404);

        $disk = Storage::disk(PriceProof::disk());
        abort_unless($disk->exists($priceProof->path), 404);

        $name = str_replace(['/', '\\'], '', $priceProof->original_name ?: basename($priceProof->path));
        // Nom de repli : ASCII imprimable, jamais vide (un nom fait d'un seul émoji n'en laisse rien).
        $fallback = trim((string) preg_replace('/[^\x20-\x7E]|[%\/\\\\]/', '', Str::ascii($name))) ?: 'preuve';

        return response()->file($disk->path($priceProof->path), [
            'Content-Type' => $priceProof->mime_type ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_INLINE,
                $name !== '' ? $name : $fallback,
                $fallback,
            ),
        ]);
    }
}
