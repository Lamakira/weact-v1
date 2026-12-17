<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Panne d'envoi d'e-mails : série de refus du serveur SMTP, confirmée à partir de
 * MailOutageTracker::THRESHOLD messages différents refusés d'affilée. Aucun destinataire, sujet ni corps n'est stocké.
 *
 * @property int $id
 * @property \Illuminate\Support\Carbon $started_at
 * @property \Illuminate\Support\Carbon|null $detected_at
 * @property \Illuminate\Support\Carbon|null $detected_notified_at
 * @property \Illuminate\Support\Carbon $last_failure_at
 * @property int $failure_count Tentatives d'envoi refusées (un même e-mail réessayé compte à chaque fois)
 * @property list<string>|null $refused_messages Empreintes des messages différents, THRESHOLD au plus
 * @property string|null $last_error
 * @property \Illuminate\Support\Carbon|null $last_reminded_at
 * @property \Illuminate\Support\Carbon|null $resolved_at
 * @property \Illuminate\Support\Carbon|null $restored_notified_at
 * @property int|null $open_key
 */
class MailOutage extends Model
{
    protected $fillable = [
        'started_at',
        'detected_at',
        'detected_notified_at',
        'last_failure_at',
        'failure_count',
        'refused_messages',
        'last_error',
        'last_reminded_at',
        'resolved_at',
        'restored_notified_at',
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
            'detected_notified_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'last_reminded_at' => 'datetime',
            'resolved_at' => 'datetime',
            'restored_notified_at' => 'datetime',
            'failure_count' => 'integer',
            'refused_messages' => 'array',
            'open_key' => 'integer',
        ];
    }
}
