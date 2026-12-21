<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\PriceProofKind;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Preuve de prix (#315). `url` est l'adresse à ouvrir : URL signée à durée courte pour un
 * fichier (disque privé), le lien lui-même sinon. Cette resource n'est sérialisée que dans
 * des réponses réservées au Producteur, à la Face du deal et à l'admin.
 *
 * @mixin \App\Models\PriceProof
 */
class PriceProofResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'kind' => $this->kind->value,
            'name' => $this->kind === PriceProofKind::File ? $this->original_name : $this->url,
            'mime_type' => $this->mime_type,
            'url' => $this->openUrl(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
