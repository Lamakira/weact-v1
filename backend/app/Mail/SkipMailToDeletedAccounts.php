<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\User;
use Illuminate\Mail\Events\MessageSending;

/**
 * Annule un e-mail dont tous les destinataires sont des comptes supprimés : plus personne ne lit
 * leur adresse neutralisée. Aucun e-mail de l'app ne mêle plusieurs destinataires.
 *
 * Règle unique, appliquée juste avant le transport : un expéditeur n'a pas à y penser.
 * Mail::fake() n'émet pas MessageSending, un test doit lire le transport `array`.
 */
final class SkipMailToDeletedAccounts
{
    /** `false` annule l'envoi sans erreur ; `null` le laisse partir. */
    public function handle(MessageSending $event): ?bool
    {
        $recipients = [...$event->message->getTo(), ...$event->message->getCc(), ...$event->message->getBcc()];

        foreach ($recipients as $recipient) {
            if (! User::isAnonymizedEmail($recipient->getAddress())) {
                return null;
            }
        }

        return $recipients === [] ? null : false;
    }
}
