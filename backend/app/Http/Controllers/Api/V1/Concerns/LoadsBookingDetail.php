<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\Booking;
use App\Models\User;
use App\Support\DateChangePayload;

/**
 * Relations d'une réponse « un seul booking » : la fiche remplace son booking par la réponse d'une action,
 * elle doit donc y retrouver les mêmes données.
 */
trait LoadsBookingDetail
{
    /**
     * Relations d'une réponse « un seul booking » : parties + autorisation d'image quand la
     * fonctionnalité est active (jamais sur les listes, pas de requête en plus si désactivée).
     *
     * @return array<int|string, mixed>
     */
    private function detailRelations(): array
    {
        return [...Booking::partiesEagerLoad(), ...$this->imageContractRelations()];
    }

    /**
     * Charge un booking pour une réponse « un seul booking » : relations de détail + was_paid
     * (existence de l'escrow, un seul exists-check, jamais calculé sur les listes : pas de N+1).
     * Le booking n'est pas sauvegardé ensuite : l'attribut dynamique ne part jamais en base.
     */
    private function withDetail(Booking $booking): Booking
    {
        $booking->loadExists('escrowTransaction');

        return $booking->load($this->detailRelations());
    }

    /**
     * Tout ce que la fiche affiche : le détail, le tunnel UGC, les photos, les preuves de prix et la note
     * de la personne connectée.
     */
    private function withFullDetail(Booking $booking, User $viewer): Booking
    {
        $this->withDetail($booking)->load([
            'shipment.receptionPhotos',
            'ugcDisputes',
            'escrowTransaction',
            'deliverables',
            'productPhotos',
            'priceProofs',
            'raterBookingRating' => function ($query) use ($viewer) {
                $query
                    ->where('rater_id', $viewer->id)
                    ->with(['rater.userable', 'rated.userable']);
            },
        ]);

        return $booking->setAttribute('date_change', DateChangePayload::forBooking($booking, $viewer));
    }

    /**
     * @return list<string>
     */
    private function imageContractRelations(): array
    {
        return config('image_contracts.enabled') ? ['imageContract'] : [];
    }
}
