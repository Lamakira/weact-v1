<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasRouteUuid;
use App\Enums\PriceProofKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\URL;

/**
 * Preuve de prix d'un UGC (#315) : photo ou PDF (carte, devis, facture) sur le disque UGC
 * privé, ou lien https:// public. Owner polymorphe : Booking | Mission.
 *
 * Même règle d'accès que les photos produit d'un booking : le fichier n'est servi que par URL
 * signée (PriceProofMediaController), et ces URL ne sont sérialisées que dans des réponses
 * déjà réservées au Producteur, à la Face du deal et à l'admin.
 *
 * @property int $id
 * @property string $uuid
 * @property string $owner_type
 * @property int $owner_id
 * @property PriceProofKind $kind
 * @property string|null $path
 * @property string|null $mime_type
 * @property string|null $original_name
 * @property string|null $url
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Booking|Mission|null $owner
 */
class PriceProof extends Model
{
    use HasRouteUuid;

    /** Au plus 5 preuves (fichiers et liens réunis) par booking ou mission. */
    public const MAX_PER_OWNER = 5;

    /** Dossier des fichiers sur le disque UGC privé. */
    public const DIRECTORY = 'ugc/price-proofs';

    /**
     * Clés morph hors fillable : posées par $owner->priceProofs()->create().
     *
     * @var list<string>
     */
    protected $fillable = [
        'kind',
        'path',
        'mime_type',
        'original_name',
        'url',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => PriceProofKind::class,
        ];
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public static function disk(): string
    {
        return (string) config('ugc.storage_disk', 'local');
    }

    /** Adresse à ouvrir : URL signée à durée courte pour un fichier, le lien lui-même sinon. */
    public function openUrl(): ?string
    {
        if ($this->kind === PriceProofKind::Link) {
            return $this->url;
        }

        return URL::temporarySignedRoute(
            'price-proofs.show',
            now()->addMinutes((int) config('ugc.product_photo_url_ttl_minutes', 30)),
            ['priceProof' => $this->uuid],
        );
    }
}
