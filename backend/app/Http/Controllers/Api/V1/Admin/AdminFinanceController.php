<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\BookingStatus;
use App\Enums\EscrowStatus;
use App\Enums\FinancialEventType;
use App\Enums\MissionPaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\EscrowTransaction;
use App\Models\Face;
use App\Models\FinancialEvent;
use App\Models\MissionPayment;
use App\Models\MissionPaymentCandidature;
use App\Models\Producer;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WithdrawalRequest;
use App\Services\FedapayService;
use App\Services\PlatformRevenueService;
use Illuminate\Http\JsonResponse;

class AdminFinanceController extends Controller
{
    /**
     * Return a financial overview of the platform.
     *
     * Three sections:
     * - retirable    : total face wallet balances (can be withdrawn now)
     * - faces        : wallet balances + all locked escrow (booking + mission)
     * - platform     : what WeAct keeps on bookings and missions (PlatformRevenueService)
     *
     * Plus volume and count metrics.
     */
    public function overview(FedapayService $fedapayService, PlatformRevenueService $platformRevenue): JsonResponse
    {
        $fedapayBalance = $fedapayService->getBalanceSummary();

        // ── What users can withdraw right now ────────────────────────────────
        $walletBalance = (int) User::where('userable_type', Face::class)->sum('balance');
        $producerWalletBalance = (int) User::where('userable_type', Producer::class)->sum('balance');
        $totalWalletBalance = $walletBalance + $producerWalletBalance;

        // ── Escrow still in flight ───────────────────────────────────────────
        $bookingEscrowLocked = (int) EscrowTransaction::where('status', 'locked')->sum('amount');
        $missionEscrowLocked = (int) MissionPaymentCandidature::where('escrow_status', EscrowStatus::Locked)
            // Lot B4 : une place libérée (Face expirée) reste l'argent du Producer, pas celui des Faces.
            ->whereNull('freed_at')
            ->sum('montant_face_recoit');
        $totalEscrow = $bookingEscrowLocked + $missionEscrowLocked;

        // ── Platform revenue (commissions) ───────────────────────────────────
        $bookingCommissions = $platformRevenue->fromBookings();
        $missionCommissions = $platformRevenue->fromMissions();
        $totalPlatformRevenue = $bookingCommissions + $missionCommissions;

        // ── Volume transacted ────────────────────────────────────────────────
        $bookingVolume = (int) Booking::where('status', BookingStatus::Completed)->sum('montant_total_producteur');
        $missionVolume = (int) MissionPayment::where('status', MissionPaymentStatus::Paid)->sum('montant_total_producteur');

        // ── Withdrawals ──────────────────────────────────────────────────────
        $totalWithdrawals = (int) WalletTransaction::query()->completedWithdrawals()
            ->sum('amount');

        $withdrawalsCount = WalletTransaction::query()->completedWithdrawals()
            ->count();

        $waived = FinancialEvent::query()->where('type', FinancialEventType::BalanceWaived);

        return response()->json([
            'data' => [
                'retirable' => [
                    'amount' => $totalWalletBalance,
                    'face_balance' => $walletBalance,
                    'producer_balance' => $producerWalletBalance,
                    'label' => 'Soldes wallets (Faces + Producers)',
                ],
                'faces' => [
                    'amount' => $walletBalance + $totalEscrow,
                    'wallet_balance' => $walletBalance,
                    'escrow_booking' => $bookingEscrowLocked,
                    'escrow_mission' => $missionEscrowLocked,
                    'label' => 'Total appartenant aux Faces',
                ],
                'platform' => [
                    'amount' => $totalPlatformRevenue,
                    'from_bookings' => $bookingCommissions,
                    'from_missions' => $missionCommissions,
                    'label' => 'Revenus plateforme (commissions)',
                ],
                'volume' => [
                    'bookings' => $bookingVolume,
                    'missions' => $missionVolume,
                    'total' => $bookingVolume + $missionVolume,
                ],
                'withdrawals' => [
                    'total_amount' => $totalWithdrawals,
                    'count' => $withdrawalsCount,
                ],
                // Soldes de moins que le minimum de retrait, abandonnés à la suppression du compte.
                'waived_balances' => [
                    'total_amount' => (int) (clone $waived)->sum('amount'),
                    'count' => (clone $waived)->count(),
                ],
                'withdrawal_requests' => [
                    'pending_count' => WithdrawalRequest::where('status', 'pending')->count(),
                    'pending_amount' => (int) WithdrawalRequest::where('status', 'pending')->sum('amount'),
                ],
                'fedapay_balance' => $fedapayBalance,
            ],
            'message' => 'Financial overview retrieved successfully',
        ]);
    }

    /**
     * Return the 20 most recent completed withdrawals.
     */
    public function recentWithdrawals(): JsonResponse
    {
        $withdrawals = WalletTransaction::query()->completedWithdrawals()
            ->with('user:id,email,userable_type,userable_id')
            ->latest()
            ->take(20)
            ->get()
            ->map(fn ($tx) => [
                'id' => $tx->id,
                'amount' => $tx->amount,
                'description' => $tx->description,
                'reference' => $tx->reference,
                'created_at' => $tx->created_at->toIso8601String(),
                'user_email' => data_get($tx, 'user.email'),
            ]);

        return response()->json([
            'data' => $withdrawals,
            'message' => 'Recent withdrawals retrieved successfully',
        ]);
    }
}
