<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Panne d'envoi d'e-mails : série de refus du serveur SMTP, confirmée à partir de
 * MailOutageTracker::THRESHOLD refus consécutifs. Aucun destinataire, sujet ni corps n'est stocké.
 *
 * @property int $id
 * @property \Illuminate\Support\Carbon $started_at
 * @property \Illuminate\Support\Carbon|null $detected_at
 * @property \Illuminate\Support\Carbon $last_failure_at
 * @property int $failure_count
 * @property string|null $last_error
 * @property \Illuminate\Support\Carbon|null $last_reminded_at
 * @property \Illuminate\Support\Carbon|null $resolved_at
 * @property int|null $open_key
 */
class MailOutage extends Model
{
    protected $fillable = [
        'started_at',
        'detected_at',
        'last_failure_at',
        'failure_count',
        'last_error',
        'last_reminded_at',
        'resolved_at',
        'open_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'detected_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'last_reminded_at' => 'datetime',
            'resolved_at' => 'datetime',
            'failure_count' => 'integer',
            'open_key' => 'integer',
        ];
    }
}
