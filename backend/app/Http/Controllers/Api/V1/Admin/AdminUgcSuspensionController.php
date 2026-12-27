<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ErrorCodes;
use App\Enums\UgcSuspensionAppealStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminUgcSuspensionResource;
use App\Models\Candidature;
use App\Models\UgcSuspension;
use App\Services\Ugc\UgcSuspensionService;
use App\Support\AdminAccountWrite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Revue admin des appels de suspension douce UGC + réactivation (story 5.3).
 * index : file des suspensions actives dont l'appel est Pending. reactivate :
 * lève la suspension (accepte l'appel si Pending, sinon réactivation directe).
 * rejectAppeal : rejette l'appel (reste suspendu). Calque
 * AdminAttendanceDisputeController (paginate + meta). Binding {ugcSuspension} par
 * uuid (UgcSuspension use HasRouteUuid).
 */
class AdminUgcSuspensionController extends Controller
{
    public function __construct(
        private readonly UgcSuspensionService $service,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $suspensions = UgcSuspension::query()
            ->whereNull('reactivated_at')
            ->where('appeal_status', UgcSuspensionAppealStatus::Pending)
            ->whereHas('face', fn (Builder $face) => $face->scopes('withoutDeletedAccounts'))
            ->with(['face', 'shipment.owner' => function ($morphTo): void {
                $morphTo->morphWith([Candidature::class => ['mission']]);
            }])
            ->orderBy('updated_at')
            ->orderBy('id')
            ->paginate(20);

        return response()->json([
            'data' => AdminUgcSuspensionResource::collection($suspensions->items()),
            'meta' => [
                'current_page' => $suspensions->currentPage(),
                'last_page' => $suspensions->lastPage(),
                'per_page' => $suspensions->perPage(),
                'total' => $suspensions->total(),
            ],
            'message' => 'Appels de suspension UGC récupérés avec succès',
        ]);
    }

    public function reactivate(Request $request, UgcSuspension $ugcSuspension): JsonResponse
    {
        if ($ugcSuspension->reactivated_at !== null) {
            return response()->json(
                ErrorCodes::InvalidStatus->envelope('Cette suspension a déjà été réactivée.'),
                422
            );
        }

        AdminAccountWrite::run($ugcSuspension->face, fn () => $this->service->reactivate($ugcSuspension));
        $ugcSuspension->refresh()->loadMissing(['face', 'shipment.owner']);

        // OWASP A09 (L-9): attribute the sensitive admin action (non-repudiation / audit trail).
        Log::info('admin.ugc_suspension.reactivated', [
            'admin_id' => $request->user()?->id,
            'suspension_id' => $ugcSuspension->id,
            'face_id' => $ugcSuspension->face_id,
        ]);

        return response()->json([
            'data' => new AdminUgcSuspensionResource($ugcSuspension),
            'message' => 'Compte Face réactivé.',
        ]);
    }

    public function rejectAppeal(Request $request, UgcSuspension $ugcSuspension): JsonResponse
    {
        $outcome = AdminAccountWrite::run($ugcSuspension->face, fn (): string => $this->service->rejectAppeal($ugcSuspension));

        if ($outcome === 'rejected') {
            // OWASP A09 (L-9): attribute the sensitive admin action.
            Log::info('admin.ugc_suspension.appeal_rejected', [
                'admin_id' => $request->user()?->id,
                'suspension_id' => $ugcSuspension->id,
                'face_id' => $ugcSuspension->face_id,
            ]);
        }

        return match ($outcome) {
            'rejected' => response()->json([
                'data' => new AdminUgcSuspensionResource(
                    $ugcSuspension->refresh()->loadMissing(['face', 'shipment.owner'])
                ),
                'message' => 'Appel rejeté — la Face reste suspendue.',
            ]),
            'no_pending_appeal' => response()->json(
                ErrorCodes::InvalidStatus->envelope('Aucun appel en attente sur cette suspension.'),
                422
            ),
            default => response()->json( // 'no_active_suspension'
                ErrorCodes::InvalidStatus->envelope('Cette suspension a déjà été réactivée.'),
                422
            ),
        };
    }
}
