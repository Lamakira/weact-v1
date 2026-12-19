<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\DisputeResolutionOutcome;
use App\Enums\ErrorCodes;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IndexUgcDisputeHistoryRequest;
use App\Http\Requests\Admin\ResolveUgcDisputeRequest;
use App\Http\Resources\AdminUgcDisputeHistoryResource;
use App\Http\Resources\AdminUgcDisputeResource;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\UgcDispute;
use App\Services\Ugc\UgcDisputeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Litiges UGC à trancher. Accès superadmin et admin (groupe admin.role).
 */
class AdminUgcDisputeController extends Controller
{
    public function __construct(
        private readonly UgcDisputeService $disputes,
    ) {}

    /**
     * Litiges ouverts, du plus ancien au plus récent, avec leur détail complet. Pas de
     * pagination : la file est courte et la page passe d'un litige à l'autre sans requête.
     */
    public function index(): AnonymousResourceCollection
    {
        $disputes = $this->openDisputes()
            ->with($this->detailRelations())
            ->orderBy('opened_at')
            ->orderBy('id')
            ->get();

        return AdminUgcDisputeResource::collection($disputes);
    }

    /**
     * Historique : litiges tranchés ou retirés, du plus récent au plus ancien (date de la décision
     * ou du retrait). Un litige dont le deal a disparu y reste : c'est la trace d'une décision et
     * d'un montant. Ressource légère : ni message du signalement, ni choix possibles, ni preuves.
     */
    public function history(IndexUgcDisputeHistoryRequest $request): JsonResponse
    {
        $page = UgcDispute::query()
            ->whereIn('status', [UgcDisputeStatus::Resolved, UgcDisputeStatus::Withdrawn])
            ->with($this->historyRelations())
            ->orderByRaw('COALESCE(resolved_at, withdrawn_at) DESC')
            ->orderByDesc('id')
            ->paginate(20);

        return response()->json([
            'data' => AdminUgcDisputeHistoryResource::collection($page->items())->resolve($request),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'message' => 'Historique récupéré avec succès',
        ]);
    }

    /** Compteur du menu : appelé à chaque chargement du back-office, sans charger les litiges. */
    public function count(): JsonResponse
    {
        return response()->json(['data' => ['open' => $this->openDisputes()->count()]]);
    }

    public function resolve(ResolveUgcDisputeRequest $request, UgcDispute $ugcDispute): JsonResponse
    {
        /** @var Admin $admin */
        $admin = $request->user();

        $result = $this->disputes->resolve(
            $ugcDispute,
            DisputeResolutionOutcome::from($request->string('outcome')->toString()),
            $admin,
            $request->string('notes')->toString(),
            $request->integer('expected_refund'),
        );
        $dispute = $result['dispute']->load($this->detailRelations());

        return match ($result['outcome']) {
            'resolved' => response()->json([
                'data' => new AdminUgcDisputeResource($dispute),
                'message' => 'Décision enregistrée.',
            ]),
            'already_closed' => response()->json(
                ErrorCodes::Conflict->envelope($this->alreadyClosedMessage($dispute, $admin), [
                    'dispute' => (new AdminUgcDisputeResource($dispute))->resolve($request),
                ]),
                409
            ),
            // Le litige reste ouvert : la page affiche la nouvelle conséquence, à confirmer de nouveau.
            'amount_changed' => response()->json(
                ErrorCodes::Conflict->envelope(
                    'Le montant à rendre a changé depuis l\'affichage de ce litige. Relisez ce qui va se passer, puis confirmez de nouveau.',
                    ['dispute' => (new AdminUgcDisputeResource($dispute))->resolve($request)],
                ),
                409
            ),
            'blocked' => response()->json(
                ErrorCodes::InvalidStatus->envelope($result['reason'] ?? 'Cette décision est impossible pour ce litige.'),
                422
            ),
            default => response()->json(
                ErrorCodes::InvalidStatus->envelope('Cette décision n\'est pas disponible pour ce litige.'),
                422
            ),
        };
    }

    /**
     * Le litige survit à la suppression de son deal, mais il n'y a alors plus rien à trancher.
     *
     * @return Builder<UgcDispute>
     */
    private function openDisputes(): Builder
    {
        return UgcDispute::query()
            ->open()
            ->whereHasMorph('owner', [Booking::class, Candidature::class]);
    }

    /**
     * @return array<int|string, mixed>
     */
    private function detailRelations(): array
    {
        return [
            'resolvedBy',
            'damagePhotos',
            'owner' => function (MorphTo $owner): void {
                $owner->morphWith([
                    Booking::class => [
                        'face.userable' => fn (MorphTo $face) => $face->morphWith([Face::class => ['activeUgcSuspension']]),
                        'producer.userable',
                        'productPhotos',
                        'priceProofs',
                        'shipment.receptionPhotos',
                        'escrowTransaction',
                        'deliverables',
                    ],
                    Candidature::class => [
                        'face.activeUgcSuspension',
                        'mission' => fn (BelongsTo $mission) => $mission->scopes('withFreePlaceFacts')->with(['producer', 'productPhotos', 'priceProofs']),
                        'shipment.receptionPhotos',
                        'paymentEntry',
                        'deliverables',
                    ],
                ]);
            },
        ];
    }

    /**
     * Parties seulement : l'historique n'affiche ni preuves, ni séquestre.
     *
     * @return array<int|string, mixed>
     */
    private function historyRelations(): array
    {
        return [
            'resolvedBy',
            'owner' => function (MorphTo $owner): void {
                $owner->morphWith([
                    Booking::class => ['face.userable', 'producer.userable'],
                    Candidature::class => ['face', 'mission.producer'],
                ]);
            },
        ];
    }

    private function alreadyClosedMessage(UgcDispute $dispute, Admin $admin): string
    {
        if ($dispute->status === UgcDisputeStatus::Withdrawn) {
            return $dispute->type === UgcDisputeType::ProductNotReceived
                ? "La Face a confirmé la réception du produit\u{00A0}: ce litige est fermé. Votre décision n'a pas été enregistrée."
                : 'Ce litige a été retiré. Votre décision n\'a pas été enregistrée.';
        }

        if ($dispute->resolved_by_admin_id === $admin->id) {
            return 'Vous avez déjà tranché ce litige.';
        }

        return sprintf(
            'Ce litige vient d\'être tranché par %s. Votre décision n\'a pas été enregistrée.',
            $dispute->resolvedBy->name ?? 'un autre administrateur',
        );
    }
}
