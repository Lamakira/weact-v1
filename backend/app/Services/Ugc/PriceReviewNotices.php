<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\PriceReviewStatus;
use App\Models\Booking;
use App\Models\Mission;
use App\Models\User;

/**
 * Textes envoyés au Producteur après la vérification de prix d'une demande sans preuve (#316), dans
 * l'app et par e-mail. Aucun nom de l'autre partie : la Face n'a pas encore reçu la demande.
 */
final class PriceReviewNotices
{
    public const TYPE_APPROVED = 'ugc_price_review_approved';

    public const TYPE_REFUSED = 'ugc_price_review_refused';

    /**
     * @return array{recipient: User, type: string, subject: string, text: string, reason: string, url: string, cta: string}|null
     */
    public static function forProducer(Booking|Mission $owner): ?array
    {
        $recipient = $owner instanceof Booking
            ? User::query()->find($owner->producer_id)
            : $owner->loadMissing('producer.user')->producer?->user;

        if (! $recipient instanceof User) {
            return null;
        }

        $title = $owner instanceof Booking ? (string) $owner->nom_produit : (string) $owner->titre;
        $url = $owner instanceof Booking ? "/producer/bookings/{$owner->uuid}" : "/producer/missions/{$owner->uuid}";

        return match ($owner->price_review_status) {
            PriceReviewStatus::Approved => [
                'recipient' => $recipient,
                'type' => self::TYPE_APPROVED,
                'subject' => 'Votre demande UGC est validée',
                'text' => self::approvedText($owner, $title),
                'reason' => '',
                'url' => $url,
                'cta' => $owner instanceof Booking || $owner->type_compensation?->value === 'product' ? 'Régler la commission' : 'Voir la mission',
            ],
            PriceReviewStatus::Refused => [
                'recipient' => $recipient,
                'type' => self::TYPE_REFUSED,
                'subject' => 'Votre demande UGC est refusée',
                'text' => "Un administrateur a refusé votre demande «\u{00A0}{$title}\u{00A0}». Corrigez la valeur ou ajoutez une preuve de prix, puis renvoyez la demande.",
                'reason' => (string) $owner->price_review_note,
                'url' => $url,
                'cta' => 'Corriger la demande',
            ],
            default => null,
        };
    }

    private static function approvedText(Booking|Mission $owner, string $title): string
    {
        $hours = Booking::UGC_COMMISSION_PAYMENT_WINDOW_HOURS;

        if ($owner instanceof Booking) {
            return "Un administrateur a validé votre demande «\u{00A0}{$title}\u{00A0}». Réglez la commission sous {$hours}\u{00A0}h pour qu'elle parte vers la Face.";
        }

        return $owner->type_compensation?->value === 'product'
            ? "Un administrateur a validé votre mission «\u{00A0}{$title}\u{00A0}». Réglez la commission pour la publier."
            : "Un administrateur a validé votre mission «\u{00A0}{$title}\u{00A0}». Elle est publiée.";
    }
}
