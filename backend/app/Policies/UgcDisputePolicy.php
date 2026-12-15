<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Producer;
use App\Models\UgcDispute;
use App\Models\User;

class UgcDisputePolicy
{
    /**
     * Seul le Producteur du deal conteste la réception.
     * Rappel FK : bookings.producer_id = users.id ; missions.producer_id = producers.id.
     */
    public function contest(User $user, Booking|Candidature $deal): bool
    {
        if ($deal instanceof Booking) {
            return $user->id === $deal->producer_id;
        }

        $deal->loadMissing('mission');

        return $user->userable_type === Producer::class
            && $deal->mission !== null
            && $user->userable_id === $deal->mission->producer_id;
    }

    public function withdraw(User $user, UgcDispute $dispute): bool
    {
        return $dispute->canBeWithdrawnBy($user);
    }
}
