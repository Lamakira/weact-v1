<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\CandidatureStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateAdminFaceRequest;
use App\Http\Resources\FaceResource;
use App\Models\Face;
use App\Services\Account\OpenPaymentCheck;
use App\Services\FaceExclusivityService;
use App\Services\PresentationVideoService;
use App\Services\Ugc\UgcDisputeErasure;
use App\Services\Ugc\UgcMediaCleanupService;
use App\Support\AccountDeletionGuard;
use App\Support\LockedEscrowGuard;
use App\Support\Sql;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class FaceController extends Controller
{
    /**
     * List all faces with pagination, search, and filters.
     */
    public function index(Request $request, FaceExclusivityService $exclusivity): JsonResponse
    {
        $query = Face::with(['user', 'activeSubscription'])->withRatingAggregates()->withActingVideoFlag()->orderBy('created_at', 'desc');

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
        $user = $face->user;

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
            'data' => new FaceResource($this->loadDetailRelations($face->refresh())),
            'message' => $newStatus ? 'Compte activé avec succès' : 'Compte désactivé avec succès',
        ]);
    }

    /**
     * Delete a face and its associated user account.
     */
    public function destroy(Face $face): JsonResponse
    {
        // Garde escrow (lecture pure, en amont) : refuser tant que des fonds sont
        // réellement bloqués en séquestre (candidature OU booking hybride). Rendre
        // l'invariant explicite — un escrow resté `Locked` à tort sur un statut
        // terminal passerait au travers de la garde candidatures-actives ci-dessous
        // et l'argent disparaîtrait à la cascade. Aucun mouvement d'argent ici.
        if (LockedEscrowGuard::forFace($face)) {
            return response()->json([
                'error' => [
                    'code' => 'locked_escrow',
                    'message' => 'Impossible de supprimer ce profil : des fonds sont encore bloqués en séquestre. Dénouez le(s) deal(s) concerné(s) avant suppression.',
                ],
            ], 422);
        }

        // Même garde que la suppression self-service (source unique) : solde,
        // retrait en cours, séquestre/paiement en vol, commission UGC non clôturée.
        // S'y ajoute un litige UGC ouvert, dont les preuves partiraient avec le profil.
        $user = $face->user;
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

        // Check for active candidatures
        $activeCandidatures = $face->candidatures()
            ->whereIn('status', [
                CandidatureStatus::Pending,
                CandidatureStatus::Accepted,
                CandidatureStatus::Confirmed,
                CandidatureStatus::InProgress,
            ])
            ->exists();

        if ($activeCandidatures) {
            return response()->json([
                'error' => [
                    'code' => 'active_candidatures',
                    'message' => 'Impossible de supprimer ce profil. Des candidatures actives existent.',
                ],
            ], 422);
        }

        [$videoPaths, $deleteUgcFiles] = DB::transaction(function () use ($face): array {
            // Fichiers vidéo (portfolio + présentation) : noms relus sous verrou, car
            // GenerateLightVideo a pu réclamer une version légère depuis le chargement
            // du modèle (même verrou que le job). Effacés du disque après le commit.
            $paths = [];
            $videos = $face->videos()->lockForUpdate()->get();
            foreach ($videos as $video) {
                $directory = $video->storageDirectory();
                $paths[] = $directory.'/'.$video->filename;
                if ($video->light_filename) {
                    $paths[] = $directory.'/'.$video->light_filename;
                }
                if ($video->thumbnail) {
                    $paths[] = $directory.'/thumbnails/'.$video->thumbnail;
                }
            }

            $current = Face::query()->whereKey($face->getKey())->lockForUpdate()->firstOrFail();
            if ($current->presentation_video) {
                $paths[] = PresentationVideoService::STORAGE_PATH.'/'.$current->presentation_video;
            }
            if ($current->presentation_video_light) {
                $paths[] = PresentationVideoService::STORAGE_PATH.'/'.$current->presentation_video_light;
            }
            if ($current->presentation_video_thumbnail) {
                $paths[] = PresentationVideoService::STORAGE_PATH.'/thumbnails/'.$current->presentation_video_thumbnail;
            }

            // Médias UGC (bookings de la Face + shipments/livrables/photos de
            // réception des candidatures) : rows AVANT la cascade — les tables enfants
            // morph n'ont pas de FK (orphelinage disque + DB sinon). Fichiers après le commit.
            $deleteUgcFiles = app(UgcMediaCleanupService::class)->purgeForFaceUserDeferringFiles($face->user);

            // Les messages de litige de la Face partent AVANT la suppression du compte : après,
            // opened_by_user_id est null et plus rien ne les relie à elle.
            if ($face->user !== null) {
                UgcDisputeErasure::messagesWrittenBy($face->user);
            }

            // Delete associated user first
            $face->user?->tokens()->delete();
            $face->user?->pushSubscriptions()->delete();
            $face->user?->delete();
            $face->delete();

            return [$paths, $deleteUgcFiles];
        });

        Storage::disk('public')->delete($videoPaths);
        $deleteUgcFiles();

        return response()->json([
            'message' => 'Profil Face supprimé avec succès',
        ]);
    }

    private function loadDetailRelations(Face $face): Face
    {
        $face->load(['user', 'photos', 'videos', 'experiences', 'ratingsReceived', 'activeSubscription']);
        $face->loadCount(['candidatures', 'photos', 'experiences']);

        return $face;
    }
}
