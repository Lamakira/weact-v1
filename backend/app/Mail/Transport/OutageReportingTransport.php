<?php

declare(strict_types=1);

namespace App\Mail\Transport;

use App\Services\Mail\MailOutageTracker;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

/**
 * Décore le transport réel : signale chaque succès et chaque refus au MailOutageTracker,
 * puis laisse le résultat intact (même SentMessage, même exception relancée).
 */
final class OutageReportingTransport implements TransportInterface
{
    public function __construct(
        private readonly TransportInterface $inner,
        private readonly MailOutageTracker $tracker,
    ) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        try {
            $sent = $this->inner->send($message, $envelope);
        } catch (TransportExceptionInterface $e) {
            $this->tracker->recordFailure($e, array_map(fn (Address $address) => $address->getAddress(), $envelope?->getRecipients() ?? []));

            throw $e;
        }

        $this->tracker->recordSuccess();

        return $sent;
    }

    public function __toString(): string
    {
        return (string) $this->inner;
    }
}
