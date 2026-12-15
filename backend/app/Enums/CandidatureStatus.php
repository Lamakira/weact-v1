<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Status workflow for candidatures.
 *
 * Status transitions:
 * - pending → accepted (Producer accepts) or rejected (Producer rejects) or cancelled (Face withdraws)
 * - accepted → confirmed (Face confirms participation) - unlocks chat
 * - confirmed → in_progress (Mission starts)
 * - in_progress → completed (Mission finishes) - enables ratings
 * - accepted → expired (cash mission: the Face did not confirm within the deadline; place freed and refunded)
 */
enum CandidatureStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Confirmed = 'confirmed';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    /**
     * Get the display name in French for this candidature status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'En attente',
            self::Accepted => 'Acceptée',
            self::Confirmed => 'Confirmée',
            self::InProgress => 'En cours',
            self::Completed => 'Terminée',
            self::Rejected => 'Refusée',
            self::Cancelled => 'Annulée',
            self::Expired => 'Expirée',
        };
    }

    /**
     * Get all enum values as an array of strings.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Filtre « En cours » des listes : place prise, mission pas encore terminée.
     *
     * @return list<self>
     */
    public static function active(): array
    {
        return [self::Accepted, self::Confirmed, self::InProgress];
    }

    /**
     * Candidatures qui occupent une place de la mission, travail terminé compris.
     *
     * @return list<self>
     */
    public static function engaged(): array
    {
        return [...self::active(), self::Completed];
    }

    /**
     * Check if this status allows chat access between Face and Producer.
     *
     * Chat is unlocked after Producer accepts the candidature (Story 7.2).
     */
    public function allowsChatAccess(): bool
    {
        return in_array($this, [
            self::Accepted,
            self::Confirmed,
            self::InProgress,
            self::Completed,
        ], true);
    }

    /**
     * Check if this status allows rating after mission completion.
     *
     * Ratings are only possible after candidature is completed (Story 8.x).
     */
    public function allowsRatings(): bool
    {
        return $this === self::Completed;
    }
}
