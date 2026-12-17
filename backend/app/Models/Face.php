<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasAnonymization;
use App\Concerns\HasImageVariantUrls;
use App\Concerns\HasRatingAggregates;
use App\Concerns\HasRouteUuid;
use App\Enums\FaceCategory;
use App\Enums\FaceGender;
use App\Enums\FaceNiche;
use App\Enums\FaceSubscriptionStatus;
use App\Enums\FaceVideoType;
use App\Services\PresentationVideoService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * @property string $uuid
 * @property string|null $username
 * @property string|null $nom
 * @property string|null $prenom
 * @property string|null $nationalite
 * @property array<int, string>|null $langues
 * @property string|null $bio
 * @property string|null $ville
 * @property string|null $pays
 * @property string|null $whatsapp_number
 * @property int|null $taille
 * @property int|null $poids
 * @property string|null $taille_tshirt
 * @property string|null $taille_veste
 * @property int|null $taille_pantalon
 * @property int|null $pointure
 * @property int|null $tarif_horaire
 * @property int|null $tarif_journalier
 * @property bool $ugc_paid_only
 * @property bool $show_age
 * @property bool $is_exclusive
 * @property string|null $presentation_video
 * @property string|null $presentation_video_light
 * @property \App\Enums\FaceGender|null $sexe
 * @property \Carbon\CarbonInterface|null $date_naissance
 * @property bool $is_available
 * @property \Illuminate\Support\Carbon|null $last_page1_exposed_at
 * @property \Illuminate\Support\Carbon|null $anonymized_at
 * @property-read int|null $age
 * @property-read string $display_name
 * @property-read string|null $profile_photo_url
 * @property-read string|null $thumbnail_url
 * @property-read string|null $medium_url
 * @property-read string|null $grid_url
 * @property-read string|null $large_url
 * @property-read string|null $presentation_video_url
 * @property-read string|null $presentation_video_hd_url
 * @property-read string|null $presentation_video_thumbnail_url
 * @property-read string|null $formatted_location
 * @property-read string|null $formatted_tarif_horaire
 * @property-read string|null $formatted_tarif_journalier
 * @property-read string $availability_badge
 * @property-read string $availability_badge_color
 * @property-read array<int, array{key: string, label: string}> $profile_completion_missing
 * @property-read bool $profile_completion_is_complete
 * @property-read float|null $average_rating
 * @property-read int $ratings_count
 * @property-read int $profile_completion_percentage
 * @property-read User|null $user
 * @property-read \Illuminate\Database\Eloquent\Collection<int, FaceVideo> $videos
 * @property int|null $experiences_count
 * @property int|null $photos_count
 * @property-read \Illuminate\Support\Carbon|null $created_at
 * @property-read \Illuminate\Support\Carbon|null $updated_at
 */
class Face extends Model
{
    use HasAnonymization, HasFactory, HasImageVariantUrls, HasRatingAggregates, HasRouteUuid;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'nom',
        'prenom',
        'username',
        'sexe',
        'date_naissance',
        'nationalite',
        'langues',
        'profile_photo',
        'profile_photo_thumbnail',
        'profile_photo_medium',
        'profile_photo_grid',
        'profile_photo_large',
        'presentation_video',
        'presentation_video_light',
        'presentation_video_thumbnail',
        'bio',
        'ville',
        'pays',
        'whatsapp_number',
        'taille',
        'poids',
        'taille_tshirt',
        'taille_veste',
        'taille_pantalon',
        'pointure',
        'categories',
        'niches',
        'tarif_horaire',
        'tarif_journalier',
        'ugc_paid_only',
        'is_available',
        'is_exclusive',
        'show_age',
        'rating_penalty',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'sexe' => FaceGender::class,
        'date_naissance' => 'date',
        'langues' => 'array',
        'categories' => 'array',
        'niches' => 'array',
        'is_available' => 'boolean',
        'ugc_paid_only' => 'boolean',
        'is_exclusive' => 'boolean',
        'show_age' => 'boolean',
        'taille_pantalon' => 'integer',
        'pointure' => 'integer',
        'rating_penalty' => 'float',
        'last_page1_exposed_at' => 'datetime',
        'anonymized_at' => 'datetime',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'profile_photo_url',
        'thumbnail_url',
        'medium_url',
        'grid_url',
        'large_url',
        'display_name',
        'presentation_video_url',
        'presentation_video_hd_url',
        'presentation_video_thumbnail_url',
        'formatted_location',
        'formatted_tarif_horaire',
        'formatted_tarif_journalier',
        'availability_badge',
        'availability_badge_color',
        'profile_completion_percentage',
        'profile_completion_missing',
        'profile_completion_is_complete',
        'average_rating',
        'ratings_count',
    ];

    /**
     * Get the user associated with this Face.
     */
    public function user(): MorphOne
    {
        return $this->morphOne(User::class, 'userable');
    }

    /**
     * Jours que la Face a marqués indisponibles dans son calendrier.
     *
     * @return HasMany<FaceUnavailableDay, $this>
     */
    public function unavailableDays(): HasMany
    {
        return $this->hasMany(FaceUnavailableDay::class);
    }

    /**
     * Get the display name for this Face.
     * Returns "prenom nom" or username if neither are set.
     */
    protected function displayName(): Attribute
    {
        return Attribute::make(
            get: function (): string {
                $fullName = trim("{$this->prenom} {$this->nom}");

                return $fullName !== '' ? $fullName : ($this->username ?? 'Face');
            },
        );
    }

    /**
     * Initial of the last name with a trailing dot ("K."), null when no last name.
     * Public payloads never carry the full last name.
     */
    public function lastNameInitial(): ?string
    {
        $nom = trim((string) $this->nom);

        return $nom === '' ? null : mb_strtoupper(mb_substr($nom, 0, 1)).'.';
    }

    /**
     * Public display name: first name + initial of the last name ("Aïcha K.").
     */
    public function publicDisplayName(): string
    {
        $name = trim("{$this->prenom} {$this->lastNameInitial()}");

        return $name !== '' ? $name : ($this->username ?? 'Face');
    }

    /**
     * Whether the Face is known to be under 18. An unknown birth date is not a minor.
     */
    public function isMinor(): bool
    {
        return $this->age !== null && $this->age < 18;
    }

    /**
     * Age as shown to anyone other than the owner/admin: never for a minor,
     * otherwise only when the Face opted in via show_age.
     */
    public function publiclyVisibleAge(): ?int
    {
        return $this->show_age && ! $this->isMinor() ? $this->age : null;
    }

    /**
     * Get the age calculated from date_naissance.
     */
    protected function age(): Attribute
    {
        return Attribute::make(
            get: fn (): ?int => $this->date_naissance
                ? Carbon::parse($this->date_naissance)->age
                : null,
        );
    }

    /**
     * Profile-photo URLs — original + 150/800/400/1600 variants. The storage
     * layout and the fallback policy live in the shared HasImageVariantUrls
     * trait (driven by the ImageVariantGenerator catalog); these accessors only
     * name the appended attributes the Resources and frontend expect.
     */
    protected function profilePhotoUrl(): Attribute
    {
        return Attribute::make(get: fn (): ?string => $this->resolveOriginalImageUrl());
    }

    protected function thumbnailUrl(): Attribute
    {
        return Attribute::make(get: fn (): ?string => $this->resolveVariantUrl('thumbnail'));
    }

    protected function mediumUrl(): Attribute
    {
        return Attribute::make(get: fn (): ?string => $this->resolveVariantUrl('medium'));
    }

    protected function gridUrl(): Attribute
    {
        return Attribute::make(get: fn (): ?string => $this->resolveVariantUrl('grid'));
    }

    protected function largeUrl(): Attribute
    {
        return Attribute::make(get: fn (): ?string => $this->resolveVariantUrl('large'));
    }

    /**
     * Get the album photos for this Face.
     *
     * @return HasMany<FacePhoto, $this>
     */
    public function photos(): HasMany
    {
        return $this->hasMany(FacePhoto::class)->orderBy('position');
    }

    /**
     * Get the portfolio videos (acting + UGC) for this Face.
     *
     * @return HasMany<FaceVideo, $this>
     */
    public function videos(): HasMany
    {
        return $this->hasMany(FaceVideo::class)->orderBy('type')->orderBy('position');
    }

    /**
     * Get all subscriptions (current + historical) attached to this Face.
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(FaceSubscription::class);
    }

    /**
     * The currently active, unexpired subscription (if any).
     *
     * Useful for eager-loading the single relevant row that drives entitlements:
     *   Face::with('activeSubscription')->find($id)
     * `FaceEntitlementService` can read this preloaded relation when available,
     * but should fall back to its own query when the relation has not been loaded.
     *
     * Resolution policy when multiple active subscription rows overlap:
     * longest `expires_at` wins; ties are broken by highest `id` (most recently
     * inserted row).
     *
     * @return HasOne<FaceSubscription, $this>
     */
    public function activeSubscription(): HasOne
    {
        return $this->hasOne(FaceSubscription::class)
            ->ofMany(
                [
                    'expires_at' => 'max',
                    'id' => 'max',
                ],
                fn ($query) => $query
                    ->where('status', FaceSubscriptionStatus::Active)
                    ->where('expires_at', '>', now())
            );
    }

    /**
     * Suspension UGC en cours. À lire par FaceEntitlementService::isUgcSuspended ; la relation
     * sert à la précharger dans une liste.
     *
     * @return HasOne<UgcSuspension, $this>
     */
    public function activeUgcSuspension(): HasOne
    {
        return $this->hasOne(UgcSuspension::class)->whereNull('reactivated_at');
    }

    /**
     * Unique shared symbol for the public-eligibility gate (active User
     * account) — same pattern as Mission::scopeWhereProducerActive.
     *
     * The public controller (index/show) AND the nightly listing rebuild
     * (faces:rebuild-listing-ranks) MUST share this definition: if they
     * drift, the rebuild spends WRR quota slots on Faces the controller
     * filters out, silently under-filling page 1. Always extend this scope,
     * never re-inline the whereHas.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePubliclyListable(Builder $query): Builder
    {
        return $query->whereHas('user', fn ($q) => $q->where('is_active', true));
    }

    /**
     * Faces carrying the Exclusivité Élite flag (effective or not: the Élite
     * live check is FaceExclusivityService's job).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeExclusive(Builder $query): Builder
    {
        return $query->where('is_exclusive', true);
    }

    /**
     * Get the professional experiences for this Face.
     */
    public function experiences(): HasMany
    {
        return $this->hasMany(Experience::class);
    }

    /**
     * Get the candidatures submitted by this Face.
     */
    public function candidatures(): HasMany
    {
        return $this->hasMany(Candidature::class);
    }

    /**
     * URL servie par défaut : la version légère 720p si elle existe, sinon l'original.
     */
    protected function presentationVideoUrl(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->presentation_video_light
                ? asset('storage/'.PresentationVideoService::STORAGE_PATH.'/'.$this->presentation_video_light)
                : ($this->presentation_video
                    ? asset('storage/'.PresentationVideoService::STORAGE_PATH.'/'.$this->presentation_video)
                    : null),
        );
    }

    /**
     * URL de l'original (« HD »), seulement quand une version légère existe.
     */
    protected function presentationVideoHdUrl(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->presentation_video_light && $this->presentation_video
                ? asset('storage/'.PresentationVideoService::STORAGE_PATH.'/'.$this->presentation_video)
                : null,
        );
    }

    /**
     * Get the full URL for the presentation video thumbnail.
     */
    protected function presentationVideoThumbnailUrl(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->presentation_video_thumbnail
                ? asset('storage/'.PresentationVideoService::STORAGE_PATH.'/thumbnails/'.$this->presentation_video_thumbnail)
                : null,
        );
    }

    /**
     * Get the formatted location string (Ville, Pays).
     */
    protected function formattedLocation(): Attribute
    {
        return Attribute::make(
            get: function (): ?string {
                $parts = array_filter([
                    $this->ville,
                    $this->pays,
                ]);

                return count($parts) > 0 ? implode(', ', $parts) : null;
            },
        );
    }

    /**
     * Get the formatted half-day rate (e.g., "75 000 F CFA / demi-journée").
     */
    protected function formattedTarifHoraire(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->tarif_horaire !== null
                ? \App\Support\Money::perPeriod($this->tarif_horaire, 'demi-journée')
                : null,
        );
    }

    /**
     * Get the formatted daily rate (e.g., "250 000 F CFA / jour").
     */
    protected function formattedTarifJournalier(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->tarif_journalier !== null
                ? \App\Support\Money::perPeriod($this->tarif_journalier, 'jour')
                : null,
        );
    }

    /**
     * Get the availability badge text ("Disponible" or "Indisponible").
     */
    protected function availabilityBadge(): Attribute
    {
        return Attribute::make(
            get: fn (): string => $this->is_available ? 'Disponible' : 'Indisponible',
        );
    }

    /**
     * Get the availability badge color ("green" or "grey").
     */
    protected function availabilityBadgeColor(): Attribute
    {
        return Attribute::make(
            get: fn (): string => $this->is_available ? 'green' : 'grey',
        );
    }

    /**
     * Pre-load the acting-video flag read by the profile-completion accessors
     * (listings: no per-row exists query).
     *
     * @param  Builder<static>  $query
     */
    public function scopeWithActingVideoFlag(Builder $query): void
    {
        $query->withExists([
            'videos as has_acting_video' => fn ($q) => $q->where('type', FaceVideoType::Acting),
        ]);
    }

    /**
     * Whether this Face has at least one acting portfolio video. Eager-load
     * aware: reads the pre-loaded flag or the loaded `videos` relation when
     * present, else one query.
     */
    private function hasActingVideo(): bool
    {
        if (array_key_exists('has_acting_video', $this->attributes)) {
            return (bool) $this->attributes['has_acting_video'];
        }

        if ($this->relationLoaded('videos')) {
            return $this->videos->contains(
                fn (FaceVideo $video): bool => $video->type === FaceVideoType::Acting
            );
        }

        return $this->videos()->where('type', FaceVideoType::Acting)->exists();
    }

    /**
     * Get the profile completion percentage (0-100).
     *
     * Required fields (11 total):
     * - profile_photo
     * - sexe
     * - nationalite
     * - presentation_video
     * - acting_video
     * - bio
     * - ville
     * - categorie
     * - tarif_horaire OR tarif_journalier (at least one)
     * - langues
     * - whatsapp_number
     *
     * `sexe`, `nationalite` and `whatsapp_number` are no longer asked at signup, so
     * the completion meter is what brings them in. `pays` is deliberately excluded:
     * it has a database default, so it would always count as complete — whereas
     * `nationalite` is a nullable column with no default.
     */
    protected function profileCompletionPercentage(): Attribute
    {
        return Attribute::make(
            get: function (): int {
                $completed = 0;
                $total = 11;

                if ($this->profile_photo) {
                    $completed++;
                }
                if ($this->sexe) {
                    $completed++;
                }
                if ($this->nationalite) {
                    $completed++;
                }
                if ($this->presentation_video) {
                    $completed++;
                }
                if ($this->hasActingVideo()) {
                    $completed++;
                }
                if ($this->bio) {
                    $completed++;
                }
                if ($this->ville) {
                    $completed++;
                }
                if (! empty($this->categories)) {
                    $completed++;
                }
                if ($this->tarif_horaire !== null || $this->tarif_journalier !== null) {
                    $completed++;
                }
                if (! empty($this->langues)) {
                    $completed++;
                }
                if ($this->whatsapp_number) {
                    $completed++;
                }

                return (int) round(($completed / $total) * 100);
            },
        );
    }

    protected function profileCompletionMissing(): Attribute
    {
        return Attribute::make(
            get: function (): array {
                $missing = [];

                if (! $this->profile_photo) {
                    $missing[] = ['key' => 'profile_photo', 'label' => 'Ajoutez une photo de profil'];
                }
                if (! $this->sexe) {
                    $missing[] = ['key' => 'sexe', 'label' => 'Indiquez votre sexe'];
                }
                if (! $this->nationalite) {
                    $missing[] = ['key' => 'nationalite', 'label' => 'Indiquez votre nationalité'];
                }
                if (! $this->presentation_video) {
                    $missing[] = ['key' => 'presentation_video', 'label' => 'Ajoutez une vidéo de présentation'];
                }
                if (! $this->hasActingVideo()) {
                    $missing[] = ['key' => 'acting_video', 'label' => "Ajoutez une vidéo d'acting"];
                }
                if (! $this->bio) {
                    $missing[] = ['key' => 'bio', 'label' => 'Ajoutez une bio'];
                }
                if (! $this->ville) {
                    $missing[] = ['key' => 'ville', 'label' => 'Ajoutez votre ville'];
                }
                if (empty($this->categories)) {
                    $missing[] = ['key' => 'categories', 'label' => 'Sélectionnez votre catégorie'];
                }
                if ($this->tarif_horaire === null && $this->tarif_journalier === null) {
                    $missing[] = ['key' => 'tarifs', 'label' => 'Ajoutez vos tarifs'];
                }
                if (empty($this->langues)) {
                    $missing[] = ['key' => 'langues', 'label' => 'Ajoutez vos langues parlées'];
                }
                if (! $this->whatsapp_number) {
                    $missing[] = ['key' => 'whatsapp_number', 'label' => 'Ajoutez votre numéro WhatsApp'];
                }

                return $missing;
            },
        );
    }

    /**
     * Check if the profile is complete (100%).
     */
    protected function profileCompletionIsComplete(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => $this->profile_completion_percentage === 100,
        );
    }

    /**
     * Resolve stored category string values to {value, label} pairs.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function categoriesWithLabels(): array
    {
        $categories = $this->categories ?? [];

        return array_values(array_filter(array_map(function (string $value): ?array {
            $enum = FaceCategory::tryFrom($value);

            return $enum ? ['value' => $enum->value, 'label' => $enum->label($this->sexe)] : null;
        }, $categories)));
    }

    /**
     * Resolve stored niche string values to {value, label} pairs.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function nichesWithLabels(): array
    {
        $niches = $this->niches ?? [];

        return array_values(array_filter(array_map(function (string $value): ?array {
            $enum = FaceNiche::tryFrom($value);

            return $enum ? ['value' => $enum->value, 'label' => $enum->label()] : null;
        }, $niches)));
    }

    /**
     * Get the ratings received by this Face.
     */
    public function ratingsReceived(): MorphMany
    {
        return $this->morphMany(Rating::class, 'rated');
    }

    /**
     * Get the booking ratings received by this Face.
     */
    public function bookingRatingsReceived(): HasManyThrough
    {
        return $this->hasManyThrough(
            BookingRating::class,
            User::class,
            'userable_id',
            'rated_id',
            'id',
            'id',
        )->where('users.userable_type', self::class);
    }

    /**
     * Get the average rating score for this Face.
     *
     * Reads the aggregates pre-loaded by withRatingAggregates() when present.
     */
    protected function averageRating(): Attribute
    {
        return Attribute::make(
            get: function (): ?float {
                $totals = $this->ratingTotals();

                if ($totals['count'] === 0) {
                    return null;
                }

                $avg = $totals['sum'] / $totals['count'];
                $penalized = $avg - (float) ($this->rating_penalty ?? 0.0);

                return max(1.0, $penalized);
            },
        );
    }

    /**
     * Get the total count of ratings received by this Face.
     */
    protected function ratingsCount(): Attribute
    {
        return Attribute::make(
            get: fn (): int => $this->ratingTotals()['count'],
        );
    }
}
