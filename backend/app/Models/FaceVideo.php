<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasRouteUuid;
use App\Enums\FaceVideoType;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $uuid
 * @property int $face_id
 * @property \App\Enums\FaceVideoType $type
 * @property string $filename
 * @property string|null $light_filename
 * @property string|null $thumbnail
 * @property int $position
 * @property-read string|null $video_url
 * @property-read string|null $video_hd_url
 * @property-read string|null $thumbnail_url
 * @property-read \App\Models\Face|null $face
 */
class FaceVideo extends Model
{
    use HasFactory;
    use HasRouteUuid;

    protected $fillable = [
        'face_id',
        'type',
        'filename',
        'light_filename',
        'thumbnail',
        'position',
    ];

    protected $casts = [
        'type' => FaceVideoType::class,
    ];

    protected $appends = [
        'video_url',
        'video_hd_url',
        'thumbnail_url',
    ];

    public function face(): BelongsTo
    {
        return $this->belongsTo(Face::class);
    }

    /**
     * URL servie par défaut : la version légère 720p si elle existe, sinon l'original.
     */
    protected function videoUrl(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->light_filename
                ? $this->storageUrl($this->light_filename)
                : ($this->filename ? $this->storageUrl($this->filename) : null),
        );
    }

    /**
     * URL de l'original (« HD »), seulement quand une version légère existe.
     */
    protected function videoHdUrl(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->light_filename && $this->filename
                ? $this->storageUrl($this->filename)
                : null,
        );
    }

    protected function thumbnailUrl(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->thumbnail
                ? asset('storage/'.$this->storageDirectory().'/thumbnails/'.$this->thumbnail)
                : null,
        );
    }

    /**
     * Dossier de stockage (disque `public`) de l'original, de la version légère et des miniatures.
     */
    public function storageDirectory(): string
    {
        return 'videos/faces/'.$this->type->value;
    }

    /**
     * L'original, sa version légère et sa miniature, chemins sur le disque « public ».
     *
     * @return list<string>
     */
    public function files(): array
    {
        return array_values(array_filter([
            $this->filename ? $this->storageDirectory().'/'.$this->filename : null,
            $this->light_filename ? $this->storageDirectory().'/'.$this->light_filename : null,
            $this->thumbnail ? $this->storageDirectory().'/thumbnails/'.$this->thumbnail : null,
        ]));
    }

    private function storageUrl(string $filename): string
    {
        return asset('storage/'.$this->storageDirectory().'/'.$filename);
    }
}
