<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Events\PrestationVisitConfirmed;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Mail\UgcPrestationVisitConfirmedMail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * E-mail au Producteur : la Face a confirmé son passage (#320), ses photos sont sur le deal.
 * Canal additif à la notification in-app. Non fatal.
 */
#[AsEventListener(event: PrestationVisitConfirmed::class)]
final class SendUgcPrestationVisitConfirmedEmail
{
    use ResolvesUgcOwnerRecipients;

    public function handle(PrestationVisitConfirmed $event): void
    {
        try {
            $shipment = $event->shipment;
            $owner = $this->ugcOwnerFrom($shipment);
            $email = $this->producerEmailFor($owner);

            if ($email === '') {
                return;
            }

            Mail::to($email)->queue(new UgcPrestationVisitConfirmedMail(
                producerName: $this->producerNameFor($owner),
                faceName: $this->faceNameFor($owner),
                prestationName: $this->productNameFor($owner),
                dealUrl: $this->producerDealUrlFor($owner),
                photosCount: $shipment->receptionPhotos()->count(),
                onSiteDays: (int) config('ugc.deliverable_days.prestation_on_site', 3),
            ));
        } catch (\Throwable $e) {
            Log::warning('UgcPrestationVisitConfirmedMail queue failed', [
                'shipment_id' => $event->shipment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
