<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Shipment;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Passage confirmé par la Face, sur un booking (#320) ou une place de mission (#336), le pendant de ProductReceived pour
 * un produit. Dispatché POST-COMMIT par UgcShipmentService::confirmVisit, uniquement sur transition
 * effective. Le Producteur est prévenu, avec les photos ; il ne voit jamais la réponse de valeur.
 */
class PrestationVisitConfirmed
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly Shipment $shipment,
    ) {}
}
