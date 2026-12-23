<?php

declare(strict_types=1);

namespace App\Events;

use App\Enums\UgcSuspensionReason;
use App\Models\Shipment;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Une Face vient d'être suspendue (suspension douce) sur dépassement de chrono
 * UGC sans livrable validé (épic 5, story 5.1). Dispatché par
 * UgcSuspensionService::suspendForOverdueShipment UNIQUEMENT après le commit de
 * la transaction (un rollback tardif ne doit pas avoir notifié).
 *
 * `faceNewlySuspended` distingue la 1ʳᵉ suspension de la Face (notif Face à
 * envoyer) d'un 2ᵉ deal mort de la même Face déjà suspendue (Producteur notifié,
 * Face non re-notifiée).
 *
 * `moneyReturned` : la suspension vient de rendre un séquestre au Producteur. Null quand l'appelant ne le
 * sait pas : les listeners lisent alors l'état du séquestre. Un deal repris qui rate de nouveau son délai
 * n'a plus rien à rendre (séquestre déjà rendu) : false, et aucun avis n'annonce un crédit.
 *
 * `returnedAmount` : montant crédité au Producteur par la clôture d'une place de mission sans passage (#338),
 * 0 sans mouvement d'argent. Les autres cas ne le renseignent pas.
 *
 * NON ShouldBroadcast : le temps réel passe par la CRÉATION de la Notification
 * (NotificationObserver → infra realtime, D-4.5.f). Aucun nouvel event broadcast.
 */
class FaceUgcSuspended
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly Shipment $shipment,
        public readonly UgcSuspensionReason $reason,
        public readonly bool $faceNewlySuspended,
        public readonly ?bool $moneyReturned = null,
        public readonly int $returnedAmount = 0,
    ) {}
}
