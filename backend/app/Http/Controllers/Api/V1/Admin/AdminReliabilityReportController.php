<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\CommissionSupplementStatus;
use App\Enums\ErrorCodes;
use App\Enums\ReliabilityReportStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CancelCommissionSupplementRequest;
use App\Http\Requests\Admin\DecideReliabilityReportRequest;
use App\Http\Resources\AdminReliabilityReportResource;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\ReliabilityReport;
use App\Services\Ugc\ReliabilityReportService;
use App\Services\Ugc\UgcCreationGate;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

/**
 * Signalements de fiabilité (#317) : liste et classement. Accès superadmin et admin (groupe
 * admin.role). Le classement d'un écart prouvé porte la valeur réelle ; le complément de commission
 * et les avis au Producteur sont faits par ReliabilityReportService (#318).
 */
class AdminReliabilityReportController extends Controller
{
    /** Signalements classés affichés sous les ouverts : les plus récents, sans pagination. */
    private const DECIDED_SHOWN = 50;

    public function __construct(
        private readonly ReliabilityReportService $reports,
    ) {}

    /**
     * Les ouverts d'abord, du plus ancien au plus récent ; puis les derniers classés, du plus
     * récent au plus ancien.
     */
    public function index(): JsonResponse
    {
        $open = ReliabilityReport::query()
            ->open()
            ->with($this->detailRelations())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $decided = ReliabilityReport::query()
            ->where('status', '!=', ReliabilityReportStatus::Open)
            ->with($this->detailRelations())
            ->orderByDesc('decided_at')
            ->orderByDesc('id')
            ->limit(self::DECIDED_SHOWN)
            ->get();

        $reports = $this->withGapCounts($open->concat($decided));

        return response()->json([
            'data' => AdminReliabilityReportResource::collection($reports)->resolve(),
            'meta' => ['open' => $open->count()],
        ]);
    }

    /** Compteur du menu : appelé à chaque chargement du back-office, sans charger les signalements. */
    public function count(): JsonResponse
    {
        return response()->json(['data' => ['open' => ReliabilityReport::query()->open()->count()]]);
    }

    public function decide(DecideReliabilityReportRequest $request, ReliabilityReport $reliabilityReport): JsonResponse
    {
        /** @var Admin $admin */
        $admin = $request->user();

        $result = $this->reports->decide(
            $reliabilityReport,
            ReliabilityReportStatus::from($request->string('status')->toString()),
            $admin,
            $request->filled('note') ? $request->string('note')->toString() : null,
            $request->filled('actual_value') ? $request->integer('actual_value') : null,
        );
        $report = $this->withGapCounts(collect([$result['report']->load($this->detailRelations())]))->first();

        if ($result['outcome'] === 'already_decided') {
            return response()->json(
                ErrorCodes::Conflict->envelope(
                    sprintf(
                        'Ce signalement est déjà classé « %s » par %s. Votre décision n\'a pas été enregistrée.',
                        $report->status->label(),
                        $report->decidedBy->name ?? 'un autre administrateur',
                    ),
                    ['report' => (new AdminReliabilityReportResource($report))->resolve($request)],
                ),
                409
            );
        }

        return response()->json([
            'data' => new AdminReliabilityReportResource($report),
            'message' => 'Signalement classé.',
        ]);
    }

    /** L'admin annule le complément encore dû ; l'écart prouvé reste compté. */
    public function cancelSupplement(CancelCommissionSupplementRequest $request, ReliabilityReport $reliabilityReport): JsonResponse
    {
        /** @var Admin $admin */
        $admin = $request->user();

        $result = $this->reports->cancelSupplement($reliabilityReport, $admin, $request->string('note')->toString());
        $report = $this->withGapCounts(collect([$result['report']->load($this->detailRelations())]))->first();

        if ($result['outcome'] === 'unavailable') {
            return response()->json(
                ErrorCodes::Conflict->envelope(
                    match ($report->commissionSupplement?->status) {
                        CommissionSupplementStatus::Paid => 'Ce complément est déjà payé. Il n\'a pas été annulé.',
                        CommissionSupplementStatus::Cancelled => 'Ce complément est déjà annulé. Votre note n\'a pas été enregistrée.',
                        CommissionSupplementStatus::Refunded => 'Ce complément a été rendu au Producteur avec la commission du deal. Il n\'a pas été annulé.',
                        default => 'Ce signalement n\'a pas de complément de commission à annuler.',
                    },
                    ['report' => (new AdminReliabilityReportResource($report))->resolve($request)],
                ),
                409
            );
        }

        return response()->json([
            'data' => new AdminReliabilityReportResource($report),
            'message' => 'Complément annulé.',
        ]);
    }

    /**
     * Écarts prouvés de chaque Producteur sur la fenêtre des sanctions (colonne « Écarts sur 12
     * mois »), en une requête pour toute la liste.
     *
     * @param  Collection<int, ReliabilityReport>  $reports
     * @return Collection<int, ReliabilityReport>
     */
    private function withGapCounts(Collection $reports): Collection
    {
        $counts = UgcCreationGate::countedGapsQuery()
            ->whereIn('producer_user_id', $reports->pluck('producer_user_id')->unique()->values())
            ->groupBy('producer_user_id')
            ->selectRaw('producer_user_id, COUNT(*) as gaps')
            ->pluck('gaps', 'producer_user_id');

        return $reports->each(fn (ReliabilityReport $report) => $report->setAttribute('gaps_in_window', (int) ($counts[$report->producer_user_id] ?? 0)));
    }

    /**
     * @return array<int|string, mixed>
     */
    private function detailRelations(): array
    {
        return [
            'decidedBy',
            'commissionSupplement',
            'shipment.receptionPhotos',
            'owner' => function (MorphTo $owner): void {
                $owner->morphWith([
                    Booking::class => ['face.userable', 'producer.userable', 'priceProofs'],
                    Candidature::class => ['face', 'mission.producer', 'mission.priceProofs'],
                ]);
            },
        ];
    }
}
