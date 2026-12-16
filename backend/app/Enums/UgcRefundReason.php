<?php

declare(strict_types=1);

namespace App\Enums;

enum UgcRefundReason: string
{
    case Refused = 'refused';
    case AcceptanceWindowExpired = 'acceptance_window_expired';
    case MissionDeadlineExpired = 'mission_deadline_expired';
    case CommissionPaidAfterExpiry = 'commission_paid_after_expiry';
    case DisputeForProducer = 'dispute_for_producer';
    case FaceAccountDeleted = 'face_account_deleted';

    public function label(): string
    {
        return match ($this) {
            self::Refused => 'Deal refusé par la Face',
            self::AcceptanceWindowExpired => "Fenêtre d'acceptation expirée",
            self::MissionDeadlineExpired => 'Mission terminée sans participant',
            self::CommissionPaidAfterExpiry => "Commission réglée après l'expiration de la demande",
            self::DisputeForProducer => 'Litige UGC tranché en faveur du Producteur',
            self::FaceAccountDeleted => 'Commission réglée après la suppression du compte de la Face',
        };
    }
}
