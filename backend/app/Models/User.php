<?php

declare(strict_types=1);

namespace App\Models;

use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\HasApiTokens;
use NotificationChannels\WebPush\HasPushSubscriptions;

/**
 * @property int $id
 * @property string $email
 * @property string|null $password
 * @property int $balance
 * @property string|null $consent_ip
 * @property string|null $google_id
 * @property \Illuminate\Support\Carbon|null $google_linked_at
 * @property \Illuminate\Support\Carbon|null $whatsapp_opt_in_at
 * @property string|null $whatsapp_opt_in_number
 * @property \Illuminate\Support\Carbon|null $whatsapp_invite_dismissed_at
 * @property bool $is_active
 * @property string|null $userable_type
 * @property int|null $userable_id
 * @property \Illuminate\Support\Carbon|null $consent_given_at
 * @property string|null $consent_version
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Face|Producer|null $userable
 */
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, HasPushSubscriptions, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * Deliberately WITHOUT `google_id`: User::create/update is called with
     * request-derived arrays in UserDataController and EmailChangeController, and
     * keeping the identity column out of mass assignment removes a whole class of
     * "attach an arbitrary Google identity" bug. Assign it explicitly.
     *
     * @var list<string>
     */
    protected $fillable = [
        'email',
        'pending_email',
        'password',
        'userable_type',
        'userable_id',
        'is_active',
        'consent_given_at',
        'consent_ip',
        'consent_version',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'consent_given_at' => 'datetime',
            'google_linked_at' => 'datetime',
            'whatsapp_opt_in_at' => 'datetime',
            'whatsapp_invite_dismissed_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public const ANONYMIZED_EMAIL_DOMAIN = '@anonymized.weact.bj';

    /** Adresse posée par la suppression du compte (AccountErasure) : plus personne ne la lit. */
    public static function anonymizedEmailFor(int $userId): string
    {
        return "deleted_{$userId}".self::ANONYMIZED_EMAIL_DOMAIN;
    }

    /**
     * Forme d'une adresse de compte supprimé, quand l'id du compte n'est pas connu (e-mail déjà en
     * file). Avec le compte sous la main, demander hasAnonymizedEmail : elle vérifie l'id.
     */
    public static function isAnonymizedEmail(string $email): bool
    {
        return preg_match('/\Adeleted_\d+'.preg_quote(self::ANONYMIZED_EMAIL_DOMAIN, '/').'\z/', $email) === 1;
    }

    /** Ce compte est-il supprimé ? Seule son adresse à lui compte, pas n'importe quelle adresse du domaine. */
    public function hasAnonymizedEmail(): bool
    {
        return $this->email === self::anonymizedEmailFor($this->id);
    }

    /**
     * Même règle que hasAnonymizedEmail, en SQL.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDeletedAccounts(Builder $query): void
    {
        $query->whereRaw("users.email = CONCAT('deleted_', users.id, ?)", [self::ANONYMIZED_EMAIL_DOMAIN]);
    }

    /** @param  Builder<self>  $query */
    public function scopeWithoutDeletedAccounts(Builder $query): void
    {
        $query->whereRaw("users.email != CONCAT('deleted_', users.id, ?)", [self::ANONYMIZED_EMAIL_DOMAIN]);
    }

    /**
     * Le compte a-t-il été supprimé, par son propriétaire ou par l'admin ? À ne pas confondre avec `is_active` :
     * un compte désactivé par l'admin peut revenir. Ligne absente : faux.
     *
     * $lock : dans un règlement d'argent, attend une suppression en cours (elle verrouille la même
     * ligne) au lieu de lire le compte d'avant.
     */
    public static function isDeletedAccount(?int $userId, bool $lock = false): bool
    {
        return $userId !== null
            && self::query()->whereKey($userId)->when($lock, fn ($q) => $q->lockForUpdate())->value('email') === self::anonymizedEmailFor($userId);
    }

    /**
     * Même question à partir du profil (faces.id ou producers.id). Même règle que
     * HasAnonymization::scopeWithoutDeletedAccounts, à modifier ensemble.
     *
     * @param  class-string<Face>|class-string<Producer>  $type
     */
    public static function isDeletedProfile(string $type, ?int $profileId, bool $lock = false): bool
    {
        if ($profileId === null) {
            return false;
        }

        $user = self::query()
            ->where('userable_type', $type)
            ->where('userable_id', $profileId)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first(['id', 'email']);

        if ($user?->hasAnonymizedEmail() === true) {
            return true;
        }

        // Sans compte utilisateur, la ligne du profil est la seule que la suppression verrouille.
        return $type::query()
            ->whereKey($profileId)
            ->when($lock && $user === null, fn ($q) => $q->lockForUpdate())
            ->value('anonymized_at') !== null;
    }

    /**
     * Get the owning userable model (Face or Producer).
     */
    public function userable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Get all messages sent by this user.
     */
    public function sentMessages(): MorphMany
    {
        return $this->morphMany(Message::class, 'sender');
    }

    /**
     * Send the password reset notification.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        // Sent after the response (not queued): keeps the response time independent of
        // whether the account exists, without writing the plaintext reset token to `jobs`.
        dispatch(fn () => $this->notify(new ResetPasswordNotification($token)))->afterResponse();
    }

    /**
     * Get all bookings where this user is the Face.
     */
    public function bookingsAsFace(): HasMany
    {
        return $this->hasMany(Booking::class, 'face_id');
    }

    /**
     * Get all bookings where this user is the Producer.
     */
    public function bookingsAsProducer(): HasMany
    {
        return $this->hasMany(Booking::class, 'producer_id');
    }

    /**
     * Get all wallet transactions for this user.
     */
    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }

    /**
     * Get all ratings given by this user.
     */
    public function ratingsGiven(): HasMany
    {
        return $this->hasMany(Rating::class, 'rater_id');
    }

    /**
     * Check if the user's email is verified.
     */
    public function isEmailVerified(): bool
    {
        return $this->hasVerifiedEmail();
    }

    /**
     * Send the email verification notification.
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification);
    }

    /**
     * First-send flows (registration): the verification mail goes out after the response
     * — registration does not wait for SMTP — and is never queued, so the signed link is
     * not written to `jobs`. A mail failure must neither reach terminate() nor fail the
     * signup. The resend endpoint keeps the synchronous method above so a failure is
     * surfaced and the user can retry.
     */
    public function sendEmailVerificationNotificationAfterResponse(): void
    {
        dispatch(function (): void {
            try {
                $this->notify(new VerifyEmailNotification);
            } catch (\Throwable $e) {
                Log::warning('Failed to send verification email: '.$e->getMessage(), [
                    'user_id' => $this->getKey(),
                ]);
            }
        })->afterResponse();
    }
}
