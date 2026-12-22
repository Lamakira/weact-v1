<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\PriceReviewExpiryReason;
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

    public const TYPE_EXPIRED = 'ugc_price_review_expired';

    /**
     * @return array{recipient: User, type: string, subject: string, text: string, reason: string, url: string, cta: string}|null
     */
    public static function forProducer(Booking|Mission $owner): ?array
    {
        $recipient = self::recipient($owner);

        if ($recipient === null) {
            return null;
        }

        $title = self::title($owner);
        $url = self::url($owner);

        return match ($owner->price_review_status) {
            PriceReviewStatus::Approved => [
                'recipient' => $recipient,
                'type' => self::TYPE_APPROVED,
                'subject' => 'Votre demande UGC est validée',
                'text' => self::approvedText($owner, $title),
                'reason' => '',
                'url' => $url,
                'cta' => match (true) {
                    $owner instanceof Booking => 'Régler '.$owner->ugcDueLabel(),
                    $owner->type_compensation?->value === 'product' => 'Régler la commission',
                    default => 'Voir la mission',
                },
            ],
            PriceReviewStatus::Refused => [
                'recipient' => $recipient,
                'type' => self::TYPE_REFUSED,
                'subject' => 'Votre demande UGC est refusée',
                'text' => "Un administrateur a refusé votre demande «\u{00A0}{$title}\u{00A0}». Corrigez la valeur ou ajoutez une preuve de prix, puis renvoyez la demande ".self::resendDelay($owner).'. Passé ce délai, elle expire.',
                'reason' => (string) $owner->price_review_note,
                'url' => $url,
                'cta' => 'Corriger la demande',
            ],
            default => null,
        };
    }

    /**
     * Demande retenue arrivée à échéance : booking expiré, mission clôturée.
     *
     * @return array{recipient: User, type: string, subject: string, text: string, reason: string, url: string, cta: string}|null
     */
    public static function expired(Booking|Mission $owner, PriceReviewExpiryReason $reason): ?array
    {
        $recipient = self::recipient($owner);

        if ($recipient === null) {
            return null;
        }

        $title = self::title($owner);
        $why = match ($reason) {
            PriceReviewExpiryReason::PeriodOver => 'la période de validité de la prestation est terminée',
            PriceReviewExpiryReason::DeadlinePassed => 'sa date limite de candidature est passée',
            PriceReviewExpiryReason::NotCorrected => "elle a été refusée et vous ne l'avez pas renvoyée sous ".PriceReviewService::correctionDays()."\u{00A0}jours",
        };
        $isBooking = $owner instanceof Booking;

        return [
            'recipient' => $recipient,
            'type' => self::TYPE_EXPIRED,
            'subject' => $isBooking ? 'Votre demande UGC a expiré' : 'Votre mission UGC est clôturée',
            'text' => ($isBooking
                ? "Votre demande «\u{00A0}{$title}\u{00A0}» a expiré"
                : "Votre mission «\u{00A0}{$title}\u{00A0}» est clôturée sans avoir été publiée")
                ."\u{00A0}: {$why}. Vous n'avez rien payé.",
            'reason' => '',
            'url' => self::url($owner),
            'cta' => $isBooking ? 'Voir la demande' : 'Voir la mission',
        ];
    }

    /** Délai de renvoi d'une demande refusée, avec le dernier jour de la demande elle-même si elle en a un. */
    private static function resendDelay(Booking|Mission $owner): string
    {
        $end = match (true) {
            $owner instanceof Mission => $owner->date_limite_candidature === null
                ? null
                : $owner->date_limite_candidature->format('d/m/Y').', sa date limite de candidature',
            $owner->isPrestation() && $owner->validity_ends_on !== null => $owner->validity_ends_on->format('d/m/Y').', fin de sa période de validité',
            default => null,
        };

        return 'sous '.PriceReviewService::correctionDays()."\u{00A0}jours".($end === null ? '' : ", et au plus tard le {$end}");
    }

    private static function recipient(Booking|Mission $owner): ?User
    {
        $recipient = $owner instanceof Booking
            ? User::query()->find($owner->producer_id)
            : $owner->loadMissing('producer.user')->producer?->user;

        return $recipient instanceof User ? $recipient : null;
    }

    private static function title(Booking|Mission $owner): string
    {
        return $owner instanceof Booking ? (string) $owner->nom_produit : (string) $owner->titre;
    }

    private static function url(Booking|Mission $owner): string
    {
        return $owner instanceof Booking ? "/producer/bookings/{$owner->uuid}" : "/producer/missions/{$owner->uuid}";
    }

    private static function approvedText(Booking|Mission $owner, string $title): string
    {
        $hours = Booking::UGC_COMMISSION_PAYMENT_WINDOW_HOURS;

        if ($owner instanceof Booking) {
            return "Un administrateur a validé votre demande «\u{00A0}{$title}\u{00A0}». Réglez {$owner->ugcDueLabel()} sous {$hours}\u{00A0}h pour lancer la demande.";
        }

        return $owner->type_compensation?->value === 'product'
            ? "Un administrateur a validé votre mission «\u{00A0}{$title}\u{00A0}». Réglez la commission pour la publier."
            : "Un administrateur a validé votre mission «\u{00A0}{$title}\u{00A0}». Elle est publiée.";
    }
}
