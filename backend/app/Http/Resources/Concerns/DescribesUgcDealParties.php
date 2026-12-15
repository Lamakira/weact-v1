<?php

declare(strict_types=1);

namespace App\Http\Resources\Concerns;

use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Producer;

/**
 * Les deux parties d'un deal UGC pour l'admin : `id` ouvre leur fiche, null si le compte ou le
 * deal a disparu.
 */
trait DescribesUgcDealParties
{
    /**
     * @return array{id: string|null, display_name: string}
     */
    private function face(Booking|Candidature|null $deal): array
    {
        /** @var Face|null $face */
        $face = $deal instanceof Booking ? $deal->face?->userable : $deal?->face;

        return ['id' => $face?->uuid, 'display_name' => $face?->display_name ?: 'Face'];
    }

    /**
     * @return array{id: string|null, display_name: string}
     */
    private function producer(Booking|Candidature|null $deal): array
    {
        /** @var Producer|null $producer */
        $producer = $deal instanceof Booking ? $deal->producer?->userable : $deal?->mission?->producer;

        return ['id' => $producer?->uuid, 'display_name' => $producer?->display_name ?: 'Producteur'];
    }
}
