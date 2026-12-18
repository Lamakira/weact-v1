<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ErrorCodes;
use App\Enums\ReliabilityReportStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DecideReliabilityReportRequest;
use App\Http\Resources\AdminReliabilityReportResource;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\ReliabilityReport;
use App\Services\Ugc\ReliabilityReportService;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;

/**
 * Signalements de fiabilité (#317) : liste et classement. Accès superadmin et admin (groupe
 * admin.role). Aucune sanction ici : avertissement, blocage et complément sont le ticket #318.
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

        return response()->json([
            'data' => AdminReliabilityReportResource::collection($open->concat($decided))->resolve(),
            'meta' => ['open' => $open->count()],
        ]);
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
        );
        $report = $result['report']->load($this->detailRelations());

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

    /**
     * @return array<int|string, mixed>
     */
    private function detailRelations(): array
    {
        return [
            'decidedBy',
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
