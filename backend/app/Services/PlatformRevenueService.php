<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\CommissionSupplementStatus;
use App\Enums\EscrowStatus;
use App\Enums\FinancialEventType;
use App\Enums\MissionPaymentStatus;
use App\Enums\MissionType;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\CommissionSupplement;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\MissionPayment;
use App\Models\MissionPaymentCandidature;
use App\Models\UgcSuspension;
use App\Models\WalletTransaction;
use App\ValueObjects\BookingPricing;

/**
 * Revenus de WeAct : ce que le Producteur a payé, moins ce qui lui a été rendu, moins ce qui
 * revient à la Face, plus les compléments de commission payés (#318). Lecture seule.
 */
class PlatformRevenueService
{
    public function fromBookings(): int
    {
        $completed = (int) Booking::where('status', BookingStatus::Completed)
            ->selectRaw('SUM(montant_total_producteur - montant_face_recoit) as total')
            ->value('total');

        return $completed + $this->keptOnUnfinishedBookings() + $this->paidSupplements();
    }

    /**
     * Compléments de commission payés après une sous-déclaration prouvée (#318). Seul un booking UGC
     * produit seul en doit (ReliabilityReportService::supplementApplies) : jamais une place de mission.
     */
    private function paidSupplements(): int
    {
        return (int) CommissionSupplement::query()
            ->where('status', CommissionSupplementStatus::Paid)
            ->whereHas('reliabilityReport', fn ($report) => $report->where('owner_type', (new Booking)->getMorphClass()))
            ->sum('amount');
    }

    /**
     * Booking arrêté avant la fin (litige, suspension, annulation, absence) : payé moins tout ce que
     * les portefeuilles ont reçu pour lui. Les crédits disent ce qui a vraiment été rendu ou versé,
     * quelle que soit la règle du moment (90 %, 100 %, part de la Face). Rien tant que l'argent est
     * encore bloqué.
     */
    private function keptOnUnfinishedBookings(): int
    {
        $settled = Booking::query()
            ->where('status', '!=', BookingStatus::Completed)
            ->where(fn ($booking) => $booking
                ->whereHas('escrowTransaction', fn ($escrow) => $escrow->whereIn('status', [
                    EscrowStatus::Released->value,
                    EscrowStatus::Refunded->value,
                ]))
                // UGC produit seul : pas de séquestre, la commission est acquise quand le deal est
                // suspendu ou clos par litige, et le reste si la Face reprend en retard.
                ->orWhere(fn ($productOnly) => $productOnly
                    ->whereDoesntHave('escrowTransaction')
                    ->whereNotNull('commission_paid_at')
                    ->whereHas('shipment', fn ($shipment) => $shipment
                        ->whereIn('tunnel_status', [UgcTunnelStatus::Suspended->value, UgcTunnelStatus::ClosedByDispute->value])
                        ->orWhereIn('shipments.id', UgcSuspension::query()->whereNotNull('shipment_id')->select('shipment_id')))));

        $paid = (int) (clone $settled)->sum('montant_total_producteur');
        $credited = (int) WalletTransaction::query()
            ->where('type', 'credit')
            ->whereIn('booking_id', $settled->select('id'))
            ->sum('amount');

        return $paid - $credited;
    }

    public function fromMissions(): int
    {
        return $this->fromCashMissions() + $this->fromUgcMissions();
    }

    /**
     * Les missions UGC n'ont pas de MissionPayment. Produit seul : la commission de publication, sauf
     * si elle est rendue ou à rendre à la main. Payante : pour chaque place payée, le montant réglé moins ce qui est
     * réservé ou versé à la Face, ou rendu au Producteur.
     */
    private function fromUgcMissions(): int
    {
        $publicationCommissions = (int) Mission::query()
            ->where('type_mission', MissionType::Ugc->value)
            ->whereNotNull('commission_paid_at')
            ->whereNull('commission_refund_requested_at')
            ->whereNull('commission_refunded_at')
            ->sum('commission_ugc');

        // Ce qui a été rendu : le total de la place s'il est noté (#330), sinon le montant du journal (un
        // paiement arrivé trop tard est rendu en entier), sinon la part de la Face. Une seule jointure :
        // le remboursement du reste a son propre événement, le joindre compterait la place deux fois.
        $refundKey = FinancialEvent::missionPlaceKeyPrefix(FinancialEventType::Refund);
        $paidPlaces = MissionPaymentCandidature::query()
            ->join('candidatures', 'candidatures.id', '=', 'mission_payment_candidatures.candidature_id')
            ->join('missions', 'missions.id', '=', 'candidatures.mission_id')
            ->leftJoin('financial_events as refunds', fn ($join) => $join
                ->whereRaw('refunds.idempotency_key = CONCAT(?, mission_payment_candidatures.id)', [$refundKey]))
            ->whereNull('mission_payment_candidatures.mission_payment_id')
            ->whereIn('mission_payment_candidatures.escrow_status', [
                EscrowStatus::Locked->value,
                EscrowStatus::Released->value,
                EscrowStatus::Refunded->value,
            ])
            ->groupBy('missions.montant_remuneration')
            ->selectRaw('missions.montant_remuneration as remuneration, COUNT(*) as places')
            ->selectRaw('SUM(COALESCE(mission_payment_candidatures.refunded_total, refunds.amount, mission_payment_candidatures.montant_face_recoit)) as not_kept')
            ->toBase()
            ->get();

        // Le taux Face n'entre pas dans le total payé par le Producteur.
        return $publicationCommissions + (int) $paidPlaces->sum(fn (object $group): int => (int) $group->places
            * (new BookingPricing((int) $group->remuneration, 0.0))->totalProducerPays - (int) $group->not_kept);
    }

    private function fromCashMissions(): int
    {
        $commissions = (int) MissionPayment::where('status', MissionPaymentStatus::Paid)
            ->selectRaw('SUM(commission_producteur + commission_faces_total) as total')
            ->value('total');

        // Lot B3 (D1) : une place expirée est remboursée au Producteur sur budget_par_face, commission
        // Face comprise : cette commission n'est pas un revenu WeAct.
        $commissions -= (int) MissionPaymentCandidature::query()
            ->join('mission_payments', 'mission_payments.id', '=', 'mission_payment_candidatures.mission_payment_id')
            ->join('candidatures', 'candidatures.id', '=', 'mission_payment_candidatures.candidature_id')
            ->where('mission_payments.status', MissionPaymentStatus::Paid->value)
            ->where('mission_payment_candidatures.escrow_status', EscrowStatus::Refunded->value)
            ->where('candidatures.status', CandidatureStatus::Expired->value)
            ->selectRaw('SUM(mission_payments.budget_par_face - mission_payment_candidatures.montant_face_recoit) as total')
            ->value('total');

        // Lot B4 : une place transférée à une remplaçante garde l'argent de la place ; seule la
        // commission Face change (palier de la nouvelle Face) : revenu += net ancien − net nouveau.
        $commissions += (int) MissionPaymentCandidature::query()
            ->from('mission_payment_candidatures as replacement')
            ->join('mission_payment_candidatures as replaced', 'replaced.id', '=', 'replacement.replacement_of_entry_id')
            ->join('mission_payments', 'mission_payments.id', '=', 'replacement.mission_payment_id')
            ->where('mission_payments.status', MissionPaymentStatus::Paid->value)
            ->selectRaw('SUM(CAST(replaced.montant_face_recoit AS SIGNED) - CAST(replacement.montant_face_recoit AS SIGNED)) as total')
            ->value('total');

        return $commissions;
    }
}
