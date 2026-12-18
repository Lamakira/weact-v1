<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Producer;

use App\Enums\ReliabilityReportStatus;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\CommissionSupplement;
use App\Models\Producer;
use App\Models\ReliabilityReport;
use App\Models\User;
use App\Services\Ugc\CommissionSupplementPaymentService;
use App\Services\Ugc\UgcCreationGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sanctions de fiabilité vues par le Producteur (#318, maquette P6) : l'avertissement après un
 * premier écart prouvé, le blocage des nouveaux UGC et les compléments de commission à payer, avec
 * leur paiement FedaPay. Ne dit jamais quelle Face a répondu « Non ».
 */
class UgcReliabilityController extends Controller
{
    public function __construct(
        private readonly UgcCreationGate $gate,
        private readonly CommissionSupplementPaymentService $payments,
    ) {}

    /**
     * GET /api/v1/producer/ugc/reliability
     */
    public function show(Request $request): JsonResponse
    {
        $user = $this->producer($request);
        $gaps = $this->gate->countedGaps($user->id);
        $blockedUntil = $this->gate->blockedUntil($user->id);

        $latest = $gaps->isEmpty() || $blockedUntil !== null ? null : ReliabilityReport::query()
            ->with('owner')
            ->where('producer_user_id', $user->id)
            ->where('status', ReliabilityReportStatus::Proven)
            ->orderByDesc('decided_at')
            ->orderByDesc('id')
            ->first();

        $supplements = CommissionSupplement::query()
            ->pending()
            ->with('reliabilityReport.owner')
            ->where('producer_user_id', $user->id)
            ->orderBy('created_at')
            ->get();

        return response()->json([
            'data' => [
                'can_create' => $this->gate->refusal($user->id) === null,
                'refusal' => $this->gate->refusal($user->id),
                'gaps_in_window' => $gaps->count(),
                'warning' => $latest === null ? null : [
                    'product_name' => $this->productName($latest),
                    'declared_value' => $latest->declared_value,
                    'actual_value' => $latest->actual_value,
                    'counts_until' => $latest->decided_at?->toImmutable()->addMonths(UgcCreationGate::WINDOW_MONTHS)->toIso8601String(),
                ],
                'blocked_until' => $blockedUntil?->toIso8601String(),
                'supplements' => $supplements->map(fn (CommissionSupplement $supplement): array => $this->supplement($supplement))->values(),
            ],
        ]);
    }

    /**
     * POST /api/v1/producer/ugc/commission-supplements/{commissionSupplement}/pay
     */
    public function pay(Request $request, CommissionSupplement $commissionSupplement): JsonResponse
    {
        $user = $this->producer($request);
        abort_if($commissionSupplement->producer_user_id !== $user->id, 404);

        $result = $this->payments->initiate($commissionSupplement, $user);

        return response()->json([
            'data' => $this->supplement($result['supplement']->load('reliabilityReport.owner')),
            'checkout_url' => $result['checkout_url'],
            'message' => 'Paiement du complément initié',
        ]);
    }

    /**
     * Secours du webhook, interrogé au retour de FedaPay.
     *
     * GET /api/v1/producer/ugc/commission-supplements/{commissionSupplement}/status
     */
    public function status(Request $request, CommissionSupplement $commissionSupplement): JsonResponse
    {
        $user = $this->producer($request);
        abort_if($commissionSupplement->producer_user_id !== $user->id, 404);

        $supplement = $this->payments->checkAndProcess($commissionSupplement);

        return response()->json([
            'data' => $this->supplement($supplement->load('reliabilityReport.owner')),
            'payment_status' => $this->payments->lastPaymentStatus(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function supplement(CommissionSupplement $supplement): array
    {
        $report = $supplement->reliabilityReport;
        // Commission rendue depuis (deal clos) : elle n'est jamais présentée comme payée.
        $paid = $report->owner instanceof Booking && $report->owner->commission_refunded_at === null
            ? (int) $report->owner->commission_ugc
            : null;

        return [
            'id' => $supplement->uuid,
            'amount' => $supplement->amount,
            'status' => $supplement->status->value,
            'paid_at' => $supplement->paid_at?->toIso8601String(),
            'product_name' => $this->productName($report),
            'declared_value' => $report->declared_value,
            'actual_value' => $report->actual_value,
            'commission_paid' => $paid,
            'commission_due' => $paid === null ? null : $paid + $supplement->amount,
        ];
    }

    private function productName(ReliabilityReport $report): ?string
    {
        $deal = $report->owner;

        return $deal instanceof Candidature ? $deal->mission?->nom_produit : ($deal instanceof Booking ? $deal->nom_produit : null);
    }

    private function producer(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_if($user->userable_type !== Producer::class, 403, 'Cette action n\'est pas autorisée');

        return $user;
    }
}
