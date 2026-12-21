<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Events\UgcDisputeOpened;
use App\Jobs\SendAdminWebPush;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use Illuminate\Support\Facades\Log;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Push aux admins abonnés (superadmin et admin, jamais l'éditeur : voir WebPushService::sendToAdmins).
 * Nomme le type et les deux parties, jamais le motif ni le message. Un échec est journalisé
 * en warning et n'annule ni le litige ni l'e-mail.
 */
#[AsEventListener(event: UgcDisputeOpened::class)]
final class SendAdminUgcDisputeOpenedPush
{
    use ResolvesUgcOwnerRecipients;

    private const TTL = 86400;

    public function handle(UgcDisputeOpened $event): void
    {
        try {
            $dispute = $event->dispute;
            $deal = $dispute->owner;

            SendAdminWebPush::dispatch([
                'title' => "Litige UGC\u{00A0}: ".$dispute->type->label(),
                'body' => $this->producerSubjectFor($deal).' et '.($this->faceNameFor($deal) ?: 'la Face'),
                'url' => '/admin/ugc/disputes?litige='.$dispute->uuid,
                // Un tag par litige : un second litige ne remplace pas la notification du premier.
                'tag' => 'ugc-dispute:'.$dispute->uuid,
                'ttl' => self::TTL,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Admin UGC dispute push dispatch failed', [
                'ugc_dispute_id' => $event->dispute->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
