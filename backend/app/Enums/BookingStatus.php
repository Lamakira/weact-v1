<?php

declare(strict_types=1);

namespace App\Enums;

enum BookingStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Refused = 'refused';
    case Paid = 'paid';
    case InProgress = 'in_progress';
    case ConfirmedByFace = 'confirmed_by_face';
    case ConfirmedByProducer = 'confirmed_by_producer';
    case Completed = 'completed';
    case Expired = 'expired';
    case CancelledByProducer = 'cancelled_by_producer';
    case CancelledByFace = 'cancelled_by_face';
    case NoShow = 'no_show';
    case CommissionPaid = 'commission_paid';

    /**
     * Get the display name in French for this booking status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'En attente',
            self::Accepted => 'Acceptée',
            self::Refused => 'Refusée',
            self::Paid => 'Payée',
            self::InProgress => 'En cours',
            self::ConfirmedByFace => 'Confirmée par la Face',
            self::ConfirmedByProducer => 'Confirmée par le Producteur',
            self::Completed => 'Terminée',
            self::Expired => 'Expirée',
            self::CancelledByProducer => 'Annulée par le Producteur',
            self::CancelledByFace => 'Annulée par la Face',
            self::NoShow => 'Absence signalée',
            self::CommissionPaid => 'Commission payée',
        };
    }

    /**
     * Avant paiement : la messagerie du booking est encore fermée (commission_paid = UGC,
     * commission réglée mais chat toujours fermé).
     */
    public function isBeforePayment(): bool
    {
        return in_array($this, [self::Pending, self::Accepted, self::CommissionPaid], true);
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
     * Statuses in lifecycle order, used to sort lists (FIELD()). Must list EVERY case
     * (guarded by StatusLifecycleOrderTest).
     *
     * @return list<self>
     */
    public static function lifecycleOrder(): array
    {
        return [
            self::Pending,
            self::CommissionPaid,
            self::Accepted,
            self::Paid,
            self::InProgress,
            self::ConfirmedByFace,
            self::ConfirmedByProducer,
            self::Completed,
            self::Refused,
            self::Expired,
            self::CancelledByFace,
            self::CancelledByProducer,
            self::NoShow,
        ];
    }
}
