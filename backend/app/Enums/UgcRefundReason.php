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
    case FaceSuspendedWithoutResume = 'face_suspended_without_resume';
    case FaceAccountDeletedDuringDeal = 'face_account_deleted_during_deal';

    public function label(): string
    {
        return match ($this) {
            self::Refused => 'Deal refusé par la Face',
            self::AcceptanceWindowExpired => "Fenêtre d'acceptation expirée",
            self::MissionDeadlineExpired => 'Mission terminée sans participant',
            self::CommissionPaidAfterExpiry => "Commission réglée après l'expiration de la demande",
            self::DisputeForProducer => 'Litige UGC tranché en faveur du Producteur',
            self::FaceAccountDeleted => 'Commission réglée après la suppression du compte de la Face',
            self::FaceSuspendedWithoutResume => 'Face suspendue sans reprise',
            self::FaceAccountDeletedDuringDeal => 'Compte de la Face supprimé, deal en cours',
        };
    }

    /**
     * Booking clos parce que la Face est partie sans finir son deal (décision 1 du PO, 2026-12-17) :
     * rien n'est retiré au Producteur, contrat d'image compris.
     */
    public function closesDealOfGoneFace(): bool
    {
        return $this === self::FaceSuspendedWithoutResume || $this === self::FaceAccountDeletedDuringDeal;
    }
}
