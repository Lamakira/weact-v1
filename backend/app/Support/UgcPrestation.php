<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\PrestationLocation;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\Mission;
use App\Models\Shipment;

/**
 * « Ce deal est-il une prestation ? » (#332, contrat D2). La seule fonction qui répond : textes, délais,
 * libellés et droits la lisent, aucun appelant ne teste `Booking` à la main.
 *
 * La nature et la période d'un booking sont sur le booking ; celles d'une place de mission sont sur sa
 * mission. Un envoi ou un livrable répond d'après le deal qui le porte.
 *
 * Coût : lit `owner` puis `mission`, une fois, gardés dans les relations. Une liste les charge d'avance
 * (`morphWith([Candidature::class => ['mission']])`, ou shareDealWithFollowUp() quand on part du deal).
 */
final class UgcPrestation
{
    public static function is(Booking|Candidature|Mission|Shipment|Deliverable|null $subject): bool
    {
        return self::terms($subject)?->isPrestation() ?? false;
    }

    /**
     * Le modèle qui porte la nature, la période de validité et l'adresse. Null si le deal a disparu.
     */
    public static function terms(Booking|Candidature|Mission|Shipment|Deliverable|null $subject): Booking|Mission|null
    {
        return match (true) {
            $subject instanceof Shipment, $subject instanceof Deliverable => self::termsOfDeal($subject->owner),
            default => self::termsOfDeal($subject),
        };
    }

    /**
     * Prestation à domicile : c'est le Producteur qui se déplace. Aucun texte ne dit alors que la Face devait
     * venir, ni que ses photos viennent de « chez » le Producteur.
     */
    public static function isAtFaceHome(Booking|Candidature|Mission|Shipment|Deliverable|null $subject): bool
    {
        $terms = self::terms($subject);

        return $terms?->isPrestation() === true && $terms->prestation_location === PrestationLocation::AtFaceHome;
    }

    /**
     * Donne le deal déjà chargé à son envoi et à ses livrables déjà chargés : leurs libellés et leurs délais
     * ne relisent rien. Pour une place, charger aussi `mission`.
     */
    public static function shareDealWithFollowUp(Booking|Candidature $deal): void
    {
        if ($deal->relationLoaded('shipment')) {
            $deal->shipment?->setRelation('owner', $deal);
        }
        if ($deal->relationLoaded('deliverables')) {
            $deal->deliverables->each(fn (Deliverable $deliverable) => $deliverable->setRelation('owner', $deal));
        }
    }

    private static function termsOfDeal(mixed $deal): Booking|Mission|null
    {
        return match (true) {
            $deal instanceof Booking, $deal instanceof Mission => $deal,
            $deal instanceof Candidature => $deal->mission,
            default => null,
        };
    }
}
