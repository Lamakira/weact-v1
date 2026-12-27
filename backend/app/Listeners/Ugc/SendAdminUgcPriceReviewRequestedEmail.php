<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Events\UgcPriceReviewRequested;
use App\Mail\AdminUgcPriceReviewRequestedMail;
use App\Models\Booking;
use App\Support\Money;
use App\Support\UgcPrestation;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * E-mail aux adresses d'alerte admin (ADMIN_ALERT_EMAILS) pour une demande UGC à vérifier, en file
 * d'attente. Même règle que SendAdminUgcDisputeOpenedEmail : un échec est journalisé en warning, adresse
 * par adresse, et n'annule rien.
 */
#[AsEventListener(event: UgcPriceReviewRequested::class)]
final class SendAdminUgcPriceReviewRequestedEmail
{
    public function handle(UgcPriceReviewRequested $event): void
    {
        /** @var list<string> $recipients */
        $recipients = config('alerts.critical.recipients', []);

        foreach ($recipients as $recipient) {
            try {
                Mail::to($recipient)->queue($this->mailFor($event));
            } catch (\Throwable $e) {
                Log::warning('AdminUgcPriceReviewRequestedMail queue failed', [
                    'owner' => $event->owner::class,
                    'owner_id' => $event->owner->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function mailFor(UgcPriceReviewRequested $event): AdminUgcPriceReviewRequestedMail
    {
        $owner = $event->owner;
        $isBooking = $owner instanceof Booking;
        $owner->loadMissing($isBooking ? 'producer.userable' : 'producer');

        return new AdminUgcPriceReviewRequestedMail(
            title: $isBooking ? (string) $owner->nom_produit : (string) $owner->titre,
            kindLabel: ($isBooking ? 'Booking UGC' : 'Mission UGC').(UgcPrestation::is($owner) ? ' prestation' : ''),
            producerName: (string) data_get($owner, $isBooking ? 'producer.userable.display_name' : 'producer.display_name') ?: 'Le Producteur',
            declaredValue: Money::format((int) $owner->valeur_produit),
            reviewUrl: rtrim((string) config('app.frontend_url'), '/')
                ."/admin/ugc/price-reviews?demande={$owner->uuid}&type=".($isBooking ? 'booking' : 'mission'),
        );
    }
}
