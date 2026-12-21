<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use App\Exceptions\AccountDeletionRefusedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateAdminProducerRequest;
use App\Http\Resources\ProducerResource;
use App\Models\Producer;
use App\Models\User;
use App\Services\Account\AccountErasure;
use App\Services\Account\OpenPaymentCheck;
use App\Services\Account\SmallBalanceWaiver;
use App\Support\AccountDeletionGuard;
use App\Support\AdminAccountWrite;
use App\Support\LockedEscrowGuard;
use App\Support\Sql;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProducerController extends Controller
{
    /**
     * List all producers with pagination, search, and filters. Deleted accounts are left out.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Producer::with('user')->withoutDeletedAccounts()->withCount('missions')->withRatingAggregates()->orderBy('created_at', 'desc');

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

        AdminAccountWrite::run($producer, fn (): bool => Producer::query()->findOrFail($producer->id)->update($validated));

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
        $newStatus = AdminAccountWrite::run($producer, function () use ($producer): ?bool {
            /** @var User|null $user */
            $user = $producer->user()->first();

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
            'data' => new ProducerResource($this->loadDetailRelations($producer->refresh())),
            'message' => $newStatus ? 'Compte activé avec succès' : 'Compte désactivé avec succès',
        ]);
    }

    /**
     * Supprime le compte d'un Producteur : identité effacée, paiements gardés (AccountErasure). Un
     * compte déjà supprimé ne change pas et rend la même réponse ; un fichier resté est effacé à ce moment.
     */
    public function destroy(Producer $producer, AccountErasure $erasure, OpenPaymentCheck $openPayments): JsonResponse
    {
        if (! User::isDeletedProfile(Producer::class, $producer->id)) {
            $user = $producer->user;
            $this->refuseWhileMoneyIsAtStake($producer, $user);

            $openPayment = $user !== null ? $openPayments->blocker($user) : null;
            AccountDeletionRefusedException::throwIfBlocked($openPayment !== null ? [$openPayment] : []);

            $this->refuseWhileMissionsAreActive($producer);
        }

        $failures = $erasure->erase($producer, function (?User $locked) use ($producer): void {
            $this->refuseWhileMoneyIsAtStake($producer, $locked);
            $this->refuseWhileMissionsAreActive($producer);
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
    private function refuseWhileMoneyIsAtStake(Producer $producer, ?User $user): void
    {
        // Garde escrow (lecture pure) : refuser tant que des fonds sont réellement
        // bloqués en séquestre — candidature de l'une de ses missions OU booking
        // hybride. Rendre l'invariant explicite : un escrow resté `Locked` à tort sur
        // un statut terminal passerait au travers des gardes d'activité. Aucun
        // mouvement d'argent ici.
        if (LockedEscrowGuard::forProducer($producer)) {
            throw new AccountDeletionRefusedException(
                'Impossible de supprimer ce producteur : des fonds sont encore bloqués en séquestre. Dénouez le(s) deal(s) concerné(s) avant suppression.',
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
     * Missions publiées, puis candidatures en cours sur l'ensemble de ses missions.
     *
     * @throws AccountDeletionRefusedException
     */
    private function refuseWhileMissionsAreActive(Producer $producer): void
    {
        if ($producer->missions()->where('status', MissionStatus::Published)->exists()) {
            throw new AccountDeletionRefusedException(
                'Impossible de supprimer ce producteur. Des missions actives existent.',
                'active_missions',
                422,
            );
        }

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
            throw new AccountDeletionRefusedException(
                'Impossible de supprimer ce producteur. Des candidatures en cours existent.',
                'active_candidatures',
                422,
            );
        }
    }

    private function loadDetailRelations(Producer $producer): Producer
    {
        $producer->load(['user', 'missions' => fn ($q) => $q->latest()->limit(50), 'ratingsReceived']);
        $producer->loadCount('missions');

        return $producer;
    }
}
