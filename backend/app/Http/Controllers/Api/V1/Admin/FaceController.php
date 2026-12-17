<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\CandidatureStatus;
use App\Exceptions\AccountDeletionRefusedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateAdminFaceRequest;
use App\Http\Resources\FaceResource;
use App\Models\Face;
use App\Models\User;
use App\Services\Account\AccountErasure;
use App\Services\Account\OpenPaymentCheck;
use App\Services\Account\SmallBalanceWaiver;
use App\Services\FaceExclusivityService;
use App\Support\AccountDeletionGuard;
use App\Support\AdminAccountWrite;
use App\Support\LockedEscrowGuard;
use App\Support\Sql;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FaceController extends Controller
{
    /**
     * List all faces with pagination, search, and filters. Deleted accounts are left out.
     */
    public function index(Request $request, FaceExclusivityService $exclusivity): JsonResponse
    {
        $query = Face::with(['user', 'activeSubscription', 'activeUgcSuspension'])->withoutDeletedAccounts()->withRatingAggregates()->withActingVideoFlag()->orderBy('created_at', 'desc');

        // Search by nom, prenom, username, or user email
        if ($request->filled('search') && is_string($request->query('search'))) {
            $search = Sql::escapeLike($request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->where('nom', 'like', "%{$search}%")
                    ->orWhere('prenom', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('email', 'like', "%{$search}%");
                    });
            });
        }

        // Filter by category
        if ($request->filled('category') && is_string($request->query('category'))) {
            $query->whereJsonContains('categories', $request->query('category'));
        }

        // Filter by availability
        if ($request->has('is_available')) {
            $query->where('is_available', filter_var($request->query('is_available'), FILTER_VALIDATE_BOOLEAN));
        }

        $faces = $query->paginate(15);

        // One count for the whole page instead of one per row.
        $exclusiveSlotsTaken = $exclusivity->slotsTaken();
        $resources = FaceResource::collection($faces);
        $resources->collection->each(
            fn (FaceResource $resource) => $resource->withExclusiveSlotsTaken($exclusiveSlotsTaken)
        );

        return response()->json([
            'data' => $resources,
            'meta' => [
                'current_page' => $faces->currentPage(),
                'last_page' => $faces->lastPage(),
                'per_page' => $faces->perPage(),
                'total' => $faces->total(),
            ],
        ]);
    }

    /**
     * Show a single face with full detail.
     */
    public function show(Face $face): JsonResponse
    {
        return response()->json([
            'data' => new FaceResource($this->loadDetailRelations($face)),
            'message' => 'Profil Face récupéré avec succès',
        ]);
    }

    /**
     * Update a face's admin-editable fields.
     */
    public function update(UpdateAdminFaceRequest $request, Face $face, FaceExclusivityService $exclusivity): JsonResponse
    {
        $exclusivity->applyAdminUpdate($face, $request->validated());

        return response()->json([
            'data' => new FaceResource($this->loadDetailRelations($face->refresh())),
            'message' => 'Profil Face mis à jour avec succès',
        ]);
    }

    /**
     * Toggle activation status for a face's user account.
     */
    public function toggleActive(Face $face): JsonResponse
    {
        $newStatus = AdminAccountWrite::run($face, function () use ($face): ?bool {
            /** @var User|null $user */
            $user = $face->user()->first();

            if (! $user) {
                return null;
            }

            $newStatus = ! $user->is_active;
            $user->is_active = $newStatus;
            $user->save();

            // Revoke all tokens when deactivating
            if (! $newStatus) {
                $user->tokens()->delete();
                $user->pushSubscriptions()->delete();
            }

            return $newStatus;
        });

        if ($newStatus === null) {
            return response()->json([
                'error' => [
                    'code' => 'no_user_account',
                    'message' => 'Aucun compte utilisateur associé à ce profil.',
                ],
            ], 422);
        }

        return response()->json([
            'data' => new FaceResource($this->loadDetailRelations($face->refresh())),
            'message' => $newStatus ? 'Compte activé avec succès' : 'Compte désactivé avec succès',
        ]);
    }

    /**
     * Supprime le compte d'une Face : identité effacée, paiements gardés (AccountErasure). Un compte
     * déjà supprimé ne change pas et rend la même réponse ; un fichier resté est effacé à ce moment.
     */
    public function destroy(Face $face, AccountErasure $erasure, OpenPaymentCheck $openPayments): JsonResponse
    {
        if (! User::isDeletedProfile(Face::class, $face->id)) {
            $user = $face->user;
            $this->refuseWhileMoneyIsAtStake($face, $user);

            $openPayment = $user !== null ? $openPayments->blocker($user) : null;
            AccountDeletionRefusedException::throwIfBlocked($openPayment !== null ? [$openPayment] : []);

            $this->refuseWhileCandidaturesAreActive($face);
        }

        $failures = $erasure->erase($face, function (?User $locked) use ($face): void {
            $this->refuseWhileMoneyIsAtStake($face, $locked);
            $this->refuseWhileCandidaturesAreActive($face);
            SmallBalanceWaiver::refuseForAdmin($locked);
        });

        return response()->json([
            'message' => 'Compte supprimé',
            'warning' => $failures === [] ? null : AccountErasure::FILES_LEFT_WARNING,
        ]);
    }

    /**
     * @throws AccountDeletionRefusedException
     */
    private function refuseWhileMoneyIsAtStake(Face $face, ?User $user): void
    {
        // Garde escrow (lecture pure) : refuser tant que des fonds sont réellement
        // bloqués en séquestre (candidature OU booking hybride). Rendre l'invariant
        // explicite — un escrow resté `Locked` à tort sur un statut terminal passerait
        // au travers de la garde candidatures-actives. Aucun mouvement d'argent ici.
        if (LockedEscrowGuard::forFace($face)) {
            throw new AccountDeletionRefusedException(
                'Impossible de supprimer ce profil : des fonds sont encore bloqués en séquestre. Dénouez le(s) deal(s) concerné(s) avant suppression.',
                'locked_escrow',
                422,
            );
        }

        // Même garde que la suppression self-service (source unique) : solde,
        // retrait en cours, séquestre/paiement en vol, commission UGC non clôturée.
        // S'y ajoute un litige UGC ouvert, que l'admin tranche d'abord.
        AccountDeletionRefusedException::throwIfBlocked($user !== null ? AccountDeletionGuard::adminBlockers($user) : []);
    }

    /**
     * @throws AccountDeletionRefusedException
     */
    private function refuseWhileCandidaturesAreActive(Face $face): void
    {
        $activeCandidatures = $face->candidatures()
            ->whereIn('status', [
                CandidatureStatus::Pending,
                CandidatureStatus::Accepted,
                CandidatureStatus::Confirmed,
                CandidatureStatus::InProgress,
            ])
            ->exists();

        if ($activeCandidatures) {
            throw new AccountDeletionRefusedException(
                'Impossible de supprimer ce profil. Des candidatures actives existent.',
                'active_candidatures',
                422,
            );
        }
    }

    private function loadDetailRelations(Face $face): Face
    {
        $face->load(['user', 'photos', 'videos', 'experiences', 'ratingsReceived', 'activeSubscription', 'activeUgcSuspension']);
        $face->loadCount(['candidatures', 'photos', 'experiences']);

        return $face;
    }
}
