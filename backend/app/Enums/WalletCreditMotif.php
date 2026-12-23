<?php

declare(strict_types=1);

namespace App\Enums;

enum WalletCreditMotif: string
{
    case BookingCancellationRefund = 'booking_cancellation_refund';
    case BookingNoShowRefund = 'booking_no_show_refund';
    case BookingLatePaymentRefund = 'booking_late_payment_refund';
    case BookingLatePaymentAfterCancellation = 'booking_late_payment_after_cancellation';
    case UgcCommissionRefund = 'ugc_commission_refund';
    case UgcSettlementRefund = 'ugc_settlement_refund';
    case UgcSuspensionRefund = 'ugc_suspension_refund';
    case UgcCommissionPaidAfterExpiry = 'ugc_commission_paid_after_expiry';
    case UgcDisputeRefund = 'ugc_dispute_refund';
    case UgcBookingClosedRefund = 'ugc_booking_closed_refund';
    case CommissionSupplementRefund = 'commission_supplement_refund';
    /** Place d'une mission prestation (#330), rendue en entier, part de WeAct comprise. */
    case UgcFaceDidNotCome = 'ugc_face_did_not_come';
    case UgcFaceRenounced = 'ugc_face_renounced';

    public function label(): string
    {
        return match ($this) {
            self::BookingCancellationRefund => "Remboursement suite à l'annulation du booking",
            self::BookingNoShowRefund => "Remboursement suite à l'absence signalée de la Face",
            self::BookingLatePaymentRefund => "Remboursement d'un paiement reçu après l'expiration du booking",
            self::BookingLatePaymentAfterCancellation => "Paiement reçu après l'annulation du booking : le montant a été crédité sur votre wallet WeAct.",
            self::UgcCommissionRefund => 'Remboursement de la commission — deal UGC non abouti',
            self::UgcSettlementRefund => 'Remboursement du règlement UGC — deal non abouti',
            self::UgcSuspensionRefund => 'Remboursement : vidéo UGC non livrée dans les délais',
            self::UgcCommissionPaidAfterExpiry => "Paiement reçu après l'expiration de votre demande : le montant a été crédité sur votre wallet WeAct.",
            self::UgcDisputeRefund => 'Remboursement suite à un litige UGC',
            self::UgcBookingClosedRefund => 'Remboursement : booking UGC clos sans les vidéos',
            self::CommissionSupplementRefund => 'Remboursement du complément de commission : commission du deal rendue',
            self::UgcFaceDidNotCome => "Remboursement sur votre portefeuille WeAct\u{00A0}: la Face n'est pas venue",
            self::UgcFaceRenounced => "Remboursement sur votre portefeuille WeAct\u{00A0}: la Face a renoncé à sa place",
        };
    }
}
