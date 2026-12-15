<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasRouteUuid;
use App\Enums\AdminRole;
use App\Notifications\AdminResetPasswordNotification;
use Illuminate\Auth\Passwords\CanResetPassword;
use Illuminate\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use NotificationChannels\WebPush\HasPushSubscriptions;

/**
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $email
 * @property AdminRole $role
 * @property string|null $two_factor_secret
 * @property array<int, string>|null $two_factor_recovery_codes
 * @property \Illuminate\Support\Carbon|null $two_factor_confirmed_at
 * @property int|null $two_factor_last_used_timestep
 */
class Admin extends Authenticatable implements CanResetPasswordContract
{
    use CanResetPassword, HasApiTokens, HasFactory, HasPushSubscriptions, HasRouteUuid, Notifiable;

    /**
     * Sanctum ability carried ONLY by tokens issued after a successful second
     * factor (login step 2, or enrolment confirmation). The `admin.2fa`
     * middleware requires this exact ability: legacy `*` tokens do not count.
     */
    public const ABILITY_TWO_FACTOR = '2fa';

    /**
     * Ability of the limited token handed to an admin who has no confirmed 2FA yet:
     * good for enrolment and logout only.
     */
    public const ABILITY_ENROLMENT = 'enrol';

    /** Durée de vie (heures) de tout token Admin, bien plus courte que les 30 jours des tokens User. */
    public const TOKEN_TTL_HOURS = 12;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'role' => AdminRole::class,
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /**
     * Les abonnements push sont polymorphes (pas de clé étrangère) : on les supprime avec l'admin.
     */
    protected static function booted(): void
    {
        static::deleting(function (Admin $admin): void {
            $admin->pushSubscriptions()->delete();
        });
    }

    /**
     * Whether TOTP two-factor authentication is enrolled AND confirmed.
     */
    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === AdminRole::SuperAdmin;
    }

    public function isEditor(): bool
    {
        return $this->role === AdminRole::Editor;
    }

    /**
     * Send the password reset notification using the admin-specific notification.
     */
    public function sendPasswordResetNotification($token): void
    {
        // Sent after the response (not queued): see User::sendPasswordResetNotification().
        dispatch(fn () => $this->notify(new AdminResetPasswordNotification($token)))->afterResponse();
    }

    /**
     * Get the articles authored by this admin.
     */
    public function articles(): HasMany
    {
        return $this->hasMany(Article::class);
    }
}
