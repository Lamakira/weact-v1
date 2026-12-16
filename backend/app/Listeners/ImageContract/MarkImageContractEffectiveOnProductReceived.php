<?php

declare(strict_types=1);

namespace App\Listeners\ImageContract;

use App\Events\ProductReceived;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\ImageContract;
use Illuminate\Support\Facades\Log;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Prise d'effet d'un deal UGC « produit seul » à la réception du produit (règle et écriture :
 * ImageContract::markEffectiveOnReception). Idempotent, non-fatal.
 */
#[AsEventListener(event: ProductReceived::class)]
final class MarkImageContractEffectiveOnProductReceived
{
    public function handle(ProductReceived $event): void
    {
        try {
            $owner = $event->shipment->owner;

            if ($owner instanceof Booking || $owner instanceof Candidature) {
                ImageContract::markEffectiveOnReception($owner);
            }
        } catch (\Throwable $e) {
            Log::warning('Image contract effectiveness failed (product received)', [
                'shipment_id' => $event->shipment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
