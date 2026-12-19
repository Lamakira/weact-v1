<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Booking;
use App\Models\Mission;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatched (post-commit) when a UGC commission refund is settled via wallet
 * credit (commission_refunded_at posé + crédit wallet Producteur — story 2.6).
 * `$credited` : montant crédité par ce règlement quand il diffère du total du deal (booking dont le
 * séquestre était déjà rendu) ; null = le règlement complet.
 * `$announcedByDispute` : la décision ou le retrait d'un litige a clos le booking et son avis dit déjà ce
 * montant au Producteur ; les avis de remboursement se taisent, l'e-mail à l'admin part quand même.
 */
class UgcCommissionRefunded
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Booking|Mission $owner,
        public readonly ?int $credited = null,
        public readonly bool $announcedByDispute = false,
    ) {}
}
