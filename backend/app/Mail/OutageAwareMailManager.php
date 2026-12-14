<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Transport\OutageReportingTransport;
use App\Services\Mail\MailOutageTracker;
use Illuminate\Mail\MailManager;

/**
 * MailManager qui enveloppe chaque transport réel dans OutageReportingTransport.
 * Failover et roundrobin construisent leurs transports internes par cette même méthode :
 * seuls les transports feuilles sont enveloppés (jamais deux fois).
 */
class OutageAwareMailManager extends MailManager
{
    private const UNWRAPPED = ['array', 'log', 'failover', 'roundrobin'];

    public function createSymfonyTransport(array $config)
    {
        $transport = parent::createSymfonyTransport($config);

        if (in_array($config['transport'] ?? null, self::UNWRAPPED, true)) {
            return $transport;
        }

        return new OutageReportingTransport($transport, $this->app->make(MailOutageTracker::class));
    }
}
