<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateAdminProducerRequest;
use App\Http\Resources\ProducerResource;
use App\Models\Producer;
use App\Models\User;
use App\Services\Account\OpenPaymentCheck;
use App\Services\Ugc\UgcDisputeErasure;
use App\Services\Ugc\UgcMediaCleanupService;
use App\Support\AccountDeletionGuard;
use App\Support\LockedEscrowGuard;
use App\Support\Sql;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProducerController extends Controller
{
    /**
     * List all producers with pagination, search, and filters.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Producer::with('user')->withCount('missions')->withRatingAggregates()->orderBy('created_at', 'desc');

        // Search by first_name, last_name, agency_name, or user email
        if ($request->filled('search') && is_string($request->query('search'))) {
            $search = Sql::escapeLike($request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('agency_name', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('email', 'like', "%{$search}%");
                    });
            });
        }

        // Filter by type
        if ($request->filled('type') && is_string($request->query('type'))) {
            $query->where('type', $request->query('type'));
        }

        $producers = $query->paginate(15);

        return response()->json([
            'data' => ProducerResource::collection($producers),
            'meta' => [
                'current_page' => $producers->currentPage(),
                'last_page' => $producers->lastPage(),
                'per_page' => $producers->perPage(),
                'total' => $producers->total(),
            ],
        ]);
    }

    /**
     * Show a single producer with full detail.
     */
    public function show(Producer $producer): JsonResponse
    {
        return response()->json([
            'data' => new ProducerResource($this->loadDetailRelations($producer)),
            'message' => 'Profil Producteur récupéré avec succès',
        ]);
    }

    /**
     * Update a producer's admin-editable fields.
     */
    public function update(UpdateAdminProducerRequest $request, Producer $producer): JsonResponse
    {
        $validated = $request->validated();

        $producer->update($validated);

        return response()->json([
            'data' => new ProducerResource($this->loadDetailRelations($producer->refresh())),
            'message' => 'Profil Producteur mis à jour avec succès',
        ]);
    }

    /**
     * Toggle activation status for a producer's user account.
     */
    public function toggleActive(Producer $producer): JsonResponse
    {
        /** @var User|null $user */
        $user = $producer->user;

        if (! $user) {
            return response()->json([
                'error' => [
                    'code' => 'no_user_account',
                    'message' => 'Aucun compte utilisateur associé à ce profil.',
                ],
            ], 422);
        }

        $newStatus = ! $user->is_active;
        $user->is_active = $newStatus;
        $user->save();

        // Revoke all tokens when deactivating
        if (! $newStatus) {
            $user->tokens()->delete();
            $user->pushSubscriptions()->delete();
        }

        return response()->json([
            'data' => new ProducerResource($this->loadDetailRelations($producer->refresh())),
            'message' => $newStatus ? 'Compte activé avec succès' : 'Compte désactivé avec succès',
        ]);
    }

    /**
     * Delete a producer and its associated user account.
     */
    public function destroy(Producer $producer): JsonResponse
    {
        // Garde escrow (lecture pure, en amont) : refuser tant que des fonds sont
        // réellement bloqués en séquestre — candidature de l'une de ses missions OU
        // booking hybride. Rendre l'invariant explicite : un escrow resté `Locked` à
        // tort sur un statut terminal passerait au travers des gardes ci-dessous et
        // l'argent disparaîtrait à la cascade. Aucun mouvement d'argent ici.
        if (LockedEscrowGuard::forProducer($producer)) {
            return response()->json([
                'error' => [
                    'code' => 'locked_escrow',
                    'message' => 'Impossible de supprimer ce producteur : des fonds sont encore bloqués en séquestre. Dénouez le(s) deal(s) concerné(s) avant suppression.',
                ],
            ], 422);
        }

        // Même garde que la suppression self-service (source unique) : solde,
        // retrait en cours, séquestre/paiement en vol, commission UGC non clôturée.
        // S'y ajoute un litige UGC ouvert, dont les preuves partiraient avec le profil.
        $user = $producer->user;
        $blockers = $user !== null ? AccountDeletionGuard::adminBlockers($user) : [];
        $openPayment = $user !== null && $blockers === [] ? app(OpenPaymentCheck::class)->blocker($user) : null;
        if ($openPayment !== null) {
            $blockers = [$openPayment];
        }
        if ($blockers !== []) {
            return response()->json([
                'error' => [
                    'code' => 'ACCOUNT_DELETION_BLOCKED',
                    'message' => implode(' ', $blockers),
                ],
            ], 409);
        }

        // Check for active missions (Published)
        $activeMissions = $producer->missions()
            ->where('status', MissionStatus::Published)
            ->exists();

        if ($activeMissions) {
            return response()->json([
                'error' => [
                    'code' => 'active_missions',
                    'message' => 'Impossible de supprimer ce producteur. Des missions actives existent.',
                ],
            ], 422);
        }

        // Check for active candidatures across all producer's missions
        $missionIds = $producer->missions()->pluck('id');
        $activeCandidatures = $missionIds->isNotEmpty() && DB::table('candidatures')
            ->whereIn('mission_id', $missionIds)
            ->whereIn('status', [
                CandidatureStatus::Pending->value,
                CandidatureStatus::Accepted->value,
                CandidatureStatus::Confirmed->value,
                CandidatureStatus::InProgress->value,
            ])
            ->exists();

        if ($activeCandidatures) {
            return response()->json([
                'error' => [
                    'code' => 'active_candidatures',
                    'message' => 'Impossible de supprimer ce producteur. Des candidatures en cours existent.',
                ],
            ], 422);
        }

        $deleteUgcFiles = DB::transaction(function () use ($producer): \Closure {
            // Médias UGC (bookings du Producteur + product_photos publiques de
            // mission + tout le sous-arbre candidatures) : rows AVANT la cascade,
            // fichiers après le commit. Chemin admin qui contourne deleteMission — les tables enfants
            // morph n'ont pas de FK (orphelinage disque public + DB sinon).
            $deleteUgcFiles = app(UgcMediaCleanupService::class)->purgeForProducerUserDeferringFiles($producer->user);

            /** @var User|null $user */
            $user = $producer->user;

            if ($user !== null) {
                UgcDisputeErasure::messagesWrittenBy($user);
                $user->tokens()->delete();
                $user->pushSubscriptions()->delete();
                $user->delete();
            }

            $producer->delete();

            return $deleteUgcFiles;
        });

        $deleteUgcFiles();

        return response()->json([
            'message' => 'Profil Producteur supprimé avec succès',
        ]);
    }

    private function loadDetailRelations(Producer $producer): Producer
    {
        $producer->load(['user', 'missions' => fn ($q) => $q->latest()->limit(50), 'ratingsReceived']);
        $producer->loadCount('missions');

        return $producer;
    }
}
