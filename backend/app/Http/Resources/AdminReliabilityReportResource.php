<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\PriceValueAnswer;
use App\Http\Resources\Concerns\DescribesUgcDealParties;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\ReliabilityReport;
use App\Services\Ugc\ReliabilityReportService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Signalement de fiabilité vu par l'admin (#317) : les parties, le deal, la valeur déclarée, la
 * preuve de prix et les photos de réception, puis le classement. Réservé au back-office.
 *
 * @mixin ReliabilityReport
 *
 * @property ReliabilityReport $resource
 */
class AdminReliabilityReportResource extends JsonResource
{
    use DescribesUgcDealParties;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $report = $this->resource;
        $deal = $report->owner;

        return [
            'id' => $report->uuid,
            'status' => $report->status->value,
            'status_label' => $report->status->label(),
            'reported_at' => $report->created_at?->toIso8601String(),
            'declared_value' => $report->declared_value,
            'actual_value' => $report->actual_value,
            // Un signalement n'existe que par un « Non » : c'est la réponse de la Face.
            'answer_label' => PriceValueAnswer::No->label(),
            'face' => $this->face($deal),
            'producer' => $this->producer($deal),
            'deal' => $deal === null ? null : $this->deal($deal),
            'price_proofs' => PriceProofResource::collection(
                ($deal instanceof Candidature ? $deal->mission?->priceProofs : $deal?->priceProofs) ?? []
            ),
            'reception_photos' => ProductPhotoResource::collection($report->shipment->receptionPhotos ?? []),
            'admin_note' => $report->admin_note,
            'decided_at' => $report->decided_at?->toIso8601String(),
            'decided_by_name' => $report->decidedBy?->name,
            // #318 : écarts prouvés du Producteur sur 12 mois (posé par le contrôleur), le complément
            // de commission, et de quoi l'annoncer avant d'enregistrer (A4).
            'gaps_in_window' => (int) ($report->getAttribute('gaps_in_window') ?? 0),
            'supplement' => $report->commissionSupplement === null ? null : [
                'id' => $report->commissionSupplement->uuid,
                'amount' => $report->commissionSupplement->amount,
                'status' => $report->commissionSupplement->status->value,
                'paid_at' => $report->commissionSupplement->paid_at?->toIso8601String(),
                'cancelled_at' => $report->commissionSupplement->cancelled_at?->toIso8601String(),
                'refunded_at' => $report->commissionSupplement->refunded_at?->toIso8601String(),
                'cancelled_by_admin' => $report->commissionSupplement->cancelledByAdmin(),
                'cancel_note' => $report->commissionSupplement->cancel_note,
                'can_cancel' => $report->commissionSupplement->canBeCancelled(),
            ],
            'supplement_applies' => app(ReliabilityReportService::class)->supplementApplies($report),
            'commission_rule' => [
                'rate' => (float) config('ugc.commission_rate'),
                'floor' => (int) config('ugc.commission_floor'),
                'supplement_min' => (int) config('ugc.commission_supplement_min'),
            ],
        ];
    }

    /**
     * `id` ouvre la fiche admin du booking, ou celle de la mission pour une place. `commission` :
     * celle du booking, ou celle de la mission (null pour une mission payante, payée par place).
     *
     * @return array<string, mixed>
     */
    private function deal(Booking|Candidature $deal): array
    {
        $isBooking = $deal instanceof Booking;
        $source = $isBooking ? $deal : $deal->mission;

        return [
            'kind' => $isBooking ? 'booking' : 'mission',
            'kind_label' => $isBooking ? 'Booking' : 'Mission',
            'id' => $source?->uuid,
            'product_name' => $source?->nom_produit,
            'commission' => $source?->commission_ugc,
        ];
    }
}
