<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AttendanceStatus;
use App\Enums\CandidatureStatus;
use App\Enums\CompensationType;
use App\Enums\EscrowStatus;
use App\Enums\MissionPaymentStatus;
use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Enums\PrestationLocation;
use App\Enums\PriceReviewStatus;
use App\Enums\UgcNature;
use App\Exceptions\SignatureCodeException;
use App\Models\Candidature;
use App\Models\Mission;
use App\Models\MissionPaymentCandidature;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\Shipment;
use App\Models\User;
use App\Services\DateChange\DateChangeNotifier;
use App\Services\ImageContract\ImageContractService;
use App\Services\Ugc\PriceProofService;
use App\Services\Ugc\PriceReviewService;
use App\Services\Ugc\UgcCommissionService;
use App\Services\Ugc\UgcCreationGate;
use App\Services\Ugc\UgcMediaCleanupService;
use App\Support\PriceProofs;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class MissionService
{
    public function __construct(
        private readonly MissionPaymentService $missionPaymentService,
        private readonly UgcCommissionService $ugcCommissionService,
        private readonly ProductPhotoService $productPhotoService,
        private readonly PriceProofService $priceProofService,
        private readonly UgcMediaCleanupService $ugcMediaCleanupService,
        private readonly ImageContractService $imageContractService,
        private readonly DateChangeNotifier $dateChangeNotifier,
        private readonly FedapayCheckoutReader $checkouts,
    ) {}

    /**
     * Create a new published mission for a Producer.
     *
     * UGC missions diverge: they are created in `pending_payment` (publish-gate)
     * with a server-recalculated commission, while standard missions are still
     * published directly.
     *
     * Autorisation d'image (drapeau actif) : le Producteur signe UNE fois, ici. Le code se vérifie
     * DANS la transaction, AVANT de créer quoi que ce soit : un code faux ne laisse ni mission, ni
     * conditions, ni événement, ni fichier. L'échec est levé APRÈS le commit : lever dans la
     * transaction annulerait l'incrément du compteur de tentatives.
     *
     * @param  array<string, mixed>  $data
     * @return Mission The newly created mission
     *
     * @throws ValidationException
     * @throws SignatureCodeException
     */
    public function createMission(Producer $producer, array $data, ?User $signer = null, ?string $userAgent = null, ?PriceProofs $priceProofs = null): Mission
    {
        // Preuves de prix (#315) : celles de la requête ; à défaut, lues dans les données validées.
        $priceProofs ??= PriceProofs::fromValidated($data);
        $withContract = $this->imageContractService->enabled();
        if ($withContract && ($signer === null || ! is_array($data['image_terms'] ?? null) || ! is_array($data['signature'] ?? null))) {
            throw ValidationException::withMessages([
                'signature' => ['Les conditions d\'utilisation de l\'image et la signature sont requises.'],
            ]);
        }

        $failure = null;

        $mission = DB::transaction(function () use ($producer, $data, $signer, $userAgent, $withContract, $priceProofs, &$failure): ?Mission {
            $challenge = null;
            if ($withContract) {
                $verified = $this->imageContractService->verifyMissionPublishCode($signer, (string) ($data['signature']['code'] ?? ''));
                if ($verified instanceof SignatureCodeException) {
                    $failure = $verified;

                    return null;
                }
                $challenge = $verified;
            }

            $mission = ($data['type_mission'] ?? null) === MissionType::Ugc->value
                ? $this->createUgcMission($producer, $data, $priceProofs)
                : $this->createStandardMission($producer, $data);

            if ($challenge !== null) {
                $this->imageContractService->createMissionTerms(
                    $mission,
                    $data['image_terms'],
                    $challenge,
                    trim((string) $data['signature']['name']),
                    $userAgent,
                );
            }

            return $mission;
        });

        if ($failure !== null) {
            throw $failure;
        }

        app(PriceReviewService::class)->announceIfHeld($mission);

        return $mission;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createStandardMission(Producer $producer, array $data): Mission
    {
        /** @var Mission $mission */
        $mission = $producer->missions()->create([
            'titre' => $data['titre'],
            'description' => $data['description'],
            'date_tournage' => $data['date_tournage'],
            'profil_recherche' => $data['profil_recherche'],
            'budget' => $data['budget'],
            'date_limite_candidature' => $data['date_limite_candidature'],
            'nombre_faces_voulu' => $data['nombre_faces_voulu'] ?? 1,
            'type_mission' => $data['type_mission'],
            'type_mission_autre' => $data['type_mission_autre'] ?? null,
            'genre_voulu' => $data['genre_voulu'],
            'lieu' => $data['lieu'],
            'duree' => $data['duree'],
            'status' => MissionStatus::Published,
        ]);

        return $mission;
    }

    /**
     * Create a UGC mission (appel à projets).
     *
     * Produit-seul : créée en `pending_payment` (publish-gate) avec une commission
     * recalculée serveur depuis la valeur produit seule (jamais le cash). Hybride
     * (ugc-8-4, D-8.4.c) : publiée DIRECTEMENT (`published`) SANS paiement et
     * `commission_ugc = null` — la commission WeAct porte uniquement sur le cash,
     * prélevée par-Face à l'acceptation (escrow par-Candidature), pas sur la valeur
     * produit. Le nombre de vidéos est forcé à 2 pour le produit-seul et la cash
     * `budget` est dérivée de `montant_remuneration` (0 pour le produit-seul) —
     * D-1.3.b / D-1.3.d.
     *
     * @param  array<string, mixed>  $data
     */
    private function createUgcMission(Producer $producer, array $data, PriceProofs $priceProofs): Mission
    {
        app(UgcCreationGate::class)->assertCanCreate($producer); // #318 : sanctions de fiabilité
        $compensation = $data['type_compensation'];
        $valeurProduit = (int) $data['valeur_produit'];

        $isHybrid = $compensation === CompensationType::Hybrid->value;
        $nombreVideos = $isHybrid ? (int) $data['nombre_videos'] : (int) config('ugc.product_only_video_count', 2);
        $montantRemuneration = $isHybrid ? (int) $data['montant_remuneration'] : 0;

        // ugc-8-4 (D-8.4.c) : hybride publié SANS paiement (commission sur cash, par-Face
        // à l'acceptation) ; produit-seul = gate commission produit (PendingPayment), inchangé.
        $commission = $isHybrid ? null : $this->ugcCommissionService->compute($valeurProduit);

        // Photos produit (spec photos produit) : création + stockage originaux + rows
        // en transaction — sur throw, ProductPhotoService nettoie les fichiers écrits
        // et la mission est rollbackée. Jobs de variantes afterCommit.
        // Une prestation n'en a pas.
        $isPrestation = ($data['ugc_nature'] ?? null) === UgcNature::Prestation->value;
        /** @var list<\Illuminate\Http\UploadedFile> $productPhotos */
        $productPhotos = $isPrestation ? [] : ($data['product_photos'] ?? []);

        // Sans aucune preuve, l'admin vérifie la valeur avant la publication (#316, C9). Un hybride, publié
        // d'habitude dès sa création, reste en brouillon : aucune Face ne voit un brouillon.
        $priceReview = $priceProofs->isEmpty() ? PriceReviewStatus::Pending : null;
        $status = match (true) {
            ! $isHybrid => MissionStatus::PendingPayment,
            $priceReview !== null => MissionStatus::Draft,
            default => MissionStatus::Published,
        };

        return DB::transaction(function () use (
            $producer,
            $data,
            $compensation,
            $valeurProduit,
            $nombreVideos,
            $isHybrid,
            $montantRemuneration,
            $status,
            $commission,
            $productPhotos,
            $priceProofs,
            $priceReview,
            $isPrestation,
        ): Mission {
            /** @var Mission $mission */
            $mission = $producer->missions()->create([
                'titre' => $data['titre'],
                'description' => $data['description'],
                'date_tournage' => null, // dotation UGC : pas de tournage (invariant serveur, même si input forgé)
                'profil_recherche' => $data['profil_recherche'],
                'budget' => $montantRemuneration,                     // D-1.3.b : dérivé (0 si produit seul)
                'date_limite_candidature' => $data['date_limite_candidature'],
                'nombre_faces_voulu' => $data['nombre_faces_voulu'] ?? 1,
                'type_mission' => MissionType::Ugc->value,
                'type_mission_autre' => null,
                'genre_voulu' => $data['genre_voulu'],
                // Pas de lieu de tournage pour un produit (invariant serveur) ; pour une prestation, la ville et
                // le quartier, publics.
                'lieu' => $isPrestation ? $data['lieu'] : null,
                'duree' => null, // dotation UGC : pas de durée de tournage (invariant serveur)
                'status' => $status,                                  // D-8.4.c : hybride = Published (Draft si vérifié, #316), produit-seul = PendingPayment
                'type_compensation' => $compensation,
                'nom_produit' => $data['nom_produit'],
                'valeur_produit' => $valeurProduit,
                'nombre_videos' => $nombreVideos,
                'montant_remuneration' => $isHybrid ? $montantRemuneration : null,
                'commission_ugc' => $commission,                      // D-8.4.c : null pour l'hybride
                'price_proof_required' => true,                       // C1 : toute nouvelle mission UGC
                'price_review_status' => $priceReview,
                ...($isPrestation ? $this->prestationTerms($data) : []),
            ]);

            // Photos d'une mission = disque PUBLIC (vitrine visible des candidates,
            // URLs asset directes) — décision PO 2026-07-06.
            $this->productPhotoService->attach($mission, $productPhotos, 'public');

            // Preuves de prix : disque UGC PRIVÉ (URL signées), contrairement aux photos produit.
            // Preuves de prix (#315), stockées dans la même transaction.
            $this->priceProofService->attach($mission, $priceProofs);

            return $mission;
        });
    }

    /**
     * Nature et champs d'une mission prestation (#333). L'adresse exacte n'existe que sur place.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function prestationTerms(array $data): array
    {
        return [
            'ugc_nature' => UgcNature::Prestation,
            'prestation_description' => $data['prestation_description'],
            'prestation_location' => $data['prestation_location'],
            'prestation_address' => $data['prestation_location'] === PrestationLocation::OnSite->value ? $data['prestation_address'] : null,
            'validity_starts_on' => $data['validity_starts_on'],
            'validity_ends_on' => $data['validity_ends_on'],
        ];
    }

    /**
     * Update an existing mission with validated data.
     *
     * @param  array<string, mixed>  $data
     * @return Mission The updated mission (fresh from database)
     */
    public function updateMission(Mission $mission, array $data): Mission
    {
        $shootingDateChanged = array_key_exists('date_tournage', $data)
            && $mission->date_tournage?->format('Y-m-d') !== $data['date_tournage'];

        $previousDay = $mission->date_tournage?->toDateString();

        $payload = [
            'titre' => $data['titre'],
            'description' => $data['description'],
            'date_tournage' => $data['date_tournage'],
            'profil_recherche' => $data['profil_recherche'],
            'budget' => $data['budget'],
            'date_limite_candidature' => $data['date_limite_candidature'],
            'nombre_faces_voulu' => $data['nombre_faces_voulu'] ?? 1,
            'type_mission' => $data['type_mission'],
            'type_mission_autre' => $data['type_mission_autre'] ?? null,
            'genre_voulu' => $data['genre_voulu'],
            'lieu' => $data['lieu'],
            'duree' => $data['duree'],
        ];

        if ($shootingDateChanged) {
            $payload['shooting_reminder_sent_at'] = null;
        }

        $mission->update($payload);

        /** @var Mission $freshMission */
        $freshMission = $mission->fresh();

        // Mission publiée dont la date de tournage change (une ancienne date existait) : les candidatures
        // en attente ou acceptées sont prévenues, sans réponse attendue ni quota.
        if ($previousDay !== null
            && array_key_exists('date_tournage', $data)
            && $freshMission->date_tournage?->toDateString() !== $previousDay) {
            $this->dateChangeNotifier->notifyMissionDateChanged(
                $freshMission,
                Candidature::query()
                    ->where('mission_id', $freshMission->id)
                    ->whereIn('status', [CandidatureStatus::Pending->value, CandidatureStatus::Accepted->value])
                    ->get(),
            );
        }

        return $freshMission;
    }

    /**
     * Delete a mission from the database.
     * Auto-cancels active candidatures and notifies affected faces before deleting.
     * This is a hard delete (no soft deletes per PRD).
     */
    public function deleteMission(Mission $mission): void
    {
        /** @var \Closure|null $deleteMediaFiles */
        $deleteMediaFiles = null;

        // Lus hors transaction : la première requête de la transaction doit être un verrou, pour
        // que les lectures qui suivent soient fraîches.
        $candidatureIds = $mission->candidatures()->pluck('id');

        $deadPayments = $this->deadPlacePayments($mission);

        DB::transaction(function () use ($mission, $candidatureIds, $deadPayments, &$deleteMediaFiles): void {
            // Envois verrouillés avant la mission (ordre du tunnel UGC) : aucun produit ne part, aucun
            // litige ne s'ouvre ou ne se tranche pendant la suppression.
            Shipment::query()
                ->where('owner_type', Candidature::class)
                ->whereIn('owner_id', $candidatureIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);

            // Lock the mission row and re-check under lock: a concurrent complete / attendance
            // validation must never race a delete of a mission holding cash escrow.
            /** @var Mission $locked */
            $locked = Mission::query()->lockForUpdate()->findOrFail($mission->id);

            $placePayments = MissionPaymentCandidature::query()
                ->whereNull('mission_payment_id')
                ->whereIn('candidature_id', $locked->candidatures()->pluck('id'))
                ->lockForUpdate()
                ->get();

            $blocker = $locked->deletionBlocker();
            if ($blocker !== null) {
                throw ValidationException::withMessages(['mission' => [$blocker]]);
            }

            // Plus aucune place réglée ici. Un paiement ouvert depuis la lecture chez FedaPay n'a pas été
            // vérifié : refus. Les autres se détachent, un paiement tardif revient au Producteur.
            foreach ($placePayments as $entry) {
                if (($deadPayments[$entry->id] ?? null) !== (string) $entry->fedapay_transaction_id) {
                    throw ValidationException::withMessages(['mission' => [Mission::PAYMENT_OPEN_MESSAGE]]);
                }
                $this->missionPaymentService->markUgcMissionCandidatureFailed($entry, 'mission_deleted');
            }

            $this->cancelActiveCandidatesOnDelete($mission);
            // Médias UGC : rows AVANT le hard-delete — les tables enfants morph (product_photos,
            // shipments, deliverables) n'ont pas de FK cascade. Couvre les product_photos de la
            // mission ET, pour chaque candidature, son shipment (+ photos de réception) et ses
            // livrables. Les FICHIERS ne sont supprimés qu'après le commit : un rollback / retry
            // de la transaction ne doit jamais perdre de média.
            $deleteMediaFiles = $this->ugcMediaCleanupService->purgeForMissionDeferringFiles($mission);

            // Une row de paiement `failed` sans escrow n'est pas bloquante : on la retire avec la mission.
            $locked->payment()->where('status', MissionPaymentStatus::Failed->value)->delete();
            $mission->delete();
        }, 3);

        if ($deleteMediaFiles !== null) {
            $deleteMediaFiles();
        }
    }

    /**
     * Paiements de place ouverts qui ne retiennent plus la mission (refusés, annulés, expirés ou
     * abandonnés), lus chez FedaPay : à appeler hors de toute transaction de base. Une entry sans
     * transaction n'a jamais ouvert de paiement.
     *
     * @return array<int, string> id de l'entry => transaction vérifiée
     *
     * @throws ValidationException si un paiement peut encore aboutir, ou si FedaPay ne répond pas
     */
    private function deadPlacePayments(Mission $mission): array
    {
        $dead = [];
        $open = MissionPaymentCandidature::query()
            ->whereNull('mission_payment_id')
            ->where('escrow_status', EscrowStatus::Pending->value)
            ->whereIn('candidature_id', $mission->candidatures()->select('id'))
            ->get();

        foreach ($open as $entry) {
            $state = $entry->fedapay_transaction_id === null
                ? FedapayCheckoutReader::DEAD
                : $this->checkouts->read((int) $entry->fedapay_transaction_id, $entry->created_at);

            if (! in_array($state, [FedapayCheckoutReader::DEAD, FedapayCheckoutReader::ABANDONED], true)) {
                throw ValidationException::withMessages(['mission' => [$state === FedapayCheckoutReader::UNREACHABLE
                    ? FedapayCheckoutReader::UNREACHABLE_MESSAGE
                    : Mission::PAYMENT_OPEN_MESSAGE]]);
            }

            $dead[$entry->id] = (string) $entry->fedapay_transaction_id;
        }

        return $dead;
    }

    /**
     * Cancel all active candidatures and notify faces when a mission is deleted.
     */
    private function cancelActiveCandidatesOnDelete(Mission $mission): void
    {
        $activeCandidatures = $mission->candidatures()
            ->whereNotIn('status', [
                CandidatureStatus::Rejected->value,
                CandidatureStatus::Cancelled->value,
                CandidatureStatus::Expired->value,
            ])
            ->with('face')
            ->get();

        DB::transaction(function () use ($mission, $activeCandidatures): void {
            foreach ($activeCandidatures as $candidature) {
                /** @var Candidature $candidature */
                $candidature->update(['status' => CandidatureStatus::Cancelled]);

                $faceId = $candidature->face_id;
                $userId = $faceId
                    ? User::where('userable_type', \App\Models\Face::class)
                        ->where('userable_id', $faceId)
                        ->value('id')
                    : null;

                if (! $userId) {
                    continue;
                }

                try {
                    Notification::create([
                        'user_id' => $userId,
                        'type' => 'mission_deleted_candidature_cancelled',
                        'data' => [
                            'message' => "La mission \"{$mission->titre}\" a été supprimée par le producteur. Votre candidature a été annulée.",
                            'mission_id' => $mission->id,
                            'candidature_id' => $candidature->id,
                            'url' => '/face/candidatures',
                        ],
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('MissionDeleted candidature notification failed', [
                        'mission_id' => $mission->id,
                        'candidature_id' => $candidature->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        });
    }

    /**
     * Close a mission to stop accepting new candidatures.
     * Only published missions can be closed.
     *
     * @param  bool  $byProducer  clôture décidée par le Producteur : une place libérée ne rouvre pas
     *                            la mission. Faux pour toute clôture du système.
     * @return Mission The closed mission (fresh from database)
     */
    public function closeMission(Mission $mission, bool $byProducer = false): Mission
    {
        DB::transaction(function () use ($mission, $byProducer): void {
            // Sous verrou : un close ne doit jamais convertir une mission en attente de validation
            // des présences (ou portant un escrow cash) en Closed — cela contournerait la fenêtre
            // de contestation 72 h au moment du complete.
            /** @var Mission $locked */
            $locked = Mission::query()->lockForUpdate()->findOrFail($mission->id);

            if (in_array($locked->status, [MissionStatus::PendingAttendanceValidation, MissionStatus::PendingPayment], true)
                || $locked->hasCashEscrow()
                || $locked->payment()->where('status', MissionPaymentStatus::Pending->value)->exists()) {
                throw ValidationException::withMessages([
                    'status' => ['Cette mission ne peut pas être clôturée manuellement : des présences ou un paiement sont en cours.'],
                ]);
            }

            $locked->update([
                'status' => MissionStatus::Closed,
                ...($byProducer ? ['closed_by_producer_at' => now()] : []),
            ]);
        }, 3);

        /** @var Mission $freshMission */
        $freshMission = $mission->fresh();
        $this->notifyPendingCandidatesOnClose($freshMission);

        return $freshMission;
    }

    /**
     * Clôture par le système une mission UGC dont la date limite est passée et dont toutes les places
     * engagées ont fini en litige ou ont été abandonnées, ou dont aucune Face n'est venue (prestation) : jamais
     * « terminée », aucun argent ne bouge. Règle relue sous verrou. Retourne vrai si la mission vient d'être clôturée.
     */
    public function closeUgcMissionEndedInDispute(Mission $mission): bool
    {
        $closed = DB::transaction(function () use ($mission): ?Mission {
            Mission::query()->lockForUpdate()->findOrFail($mission->id);
            $locked = Mission::query()->ugcEndedInDispute()->lockForUpdate()->find($mission->id);
            $locked?->update(['status' => MissionStatus::Closed]);

            return $locked;
        }, 3);

        if ($closed === null) {
            return false;
        }

        $this->notifyPendingCandidatesOnClose($closed, "La mission « {$closed->titre} » est clôturée.");

        return true;
    }

    /**
     * Notify faces with pending candidatures when a mission is closed.
     */
    private function notifyPendingCandidatesOnClose(Mission $mission, ?string $message = null): void
    {
        $pendingCandidatures = $mission->candidatures()
            ->where('status', CandidatureStatus::Pending->value)
            ->with('face.user')
            ->get();

        foreach ($pendingCandidatures as $candidature) {
            /** @var Candidature $candidature */
            $userId = data_get($candidature, 'face.user.id');

            if (! $userId) {
                continue;
            }

            try {
                Notification::create([
                    'user_id' => $userId,
                    'type' => 'mission_closed_pending_candidature',
                    'data' => [
                        'message' => $message ?? "La mission « {$mission->titre} » a été clôturée par le Producteur.",
                        'mission_id' => $mission->id,
                        'candidature_id' => $candidature->id,
                        'url' => "/face/missions/{$mission->uuid}", // /face/candidatures/{uuid} n'existe pas côté SPA
                    ],
                ]);
            } catch (\Throwable $e) {
                Log::warning('MissionClosed pending candidature notification failed', [
                    'mission_id' => $mission->id,
                    'candidature_id' => $candidature->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Reopen a closed mission to accept candidatures again.
     * Only closed missions can be reopened. Règle relue sous verrou : le cron peut clôturer et rendre
     * la commission entre la requête et l'écriture.
     *
     * @return Mission The reopened mission (fresh from database)
     *
     * @throws ValidationException si la mission ne peut plus être rouverte
     */
    public function reopenMission(Mission $mission): Mission
    {
        DB::transaction(function () use ($mission): void {
            /** @var Mission $locked */
            $locked = Mission::query()->lockForUpdate()->findOrFail($mission->id);

            if (! $locked->canReopen()) {
                throw ValidationException::withMessages(['status' => [match (true) {
                    $locked->commissionGivenBack() => Mission::COMMISSION_GIVEN_BACK_MESSAGE,
                    $locked->prestationDeadlineIsTooLate() => Mission::prestationDeadlineTooLateMessage('elle ne peut pas être rouverte.'),
                    default => 'Cette mission ne peut pas être réouverte dans son état actuel.',
                }]]);
            }

            $locked->update(['status' => MissionStatus::Published]);
        }, 3);

        /** @var Mission $freshMission */
        $freshMission = $mission->fresh();

        return $freshMission;
    }

    /**
     * Ajoute des places à une mission UGC publiée ou pleine (gratuit). Rouvre une mission fermée.
     * Verrou sur la ligne mission : sérialisé avec l'acceptation d'une candidature.
     *
     * @throws ValidationException si la mission n'accepte pas d'ajout de places
     */
    public function addPlaces(Mission $mission, int $places): Mission
    {
        if ($mission->type_mission === MissionType::Ugc) {
            app(UgcCreationGate::class)->assertCanCreate($mission->producer); // #318 : de nouvelles places = de nouveaux UGC
        }

        return DB::transaction(function () use ($mission, $places): Mission {
            /** @var Mission $locked */
            $locked = Mission::query()->lockForUpdate()->findOrFail($mission->id);

            if (! $locked->canAddPlaces()) {
                throw ValidationException::withMessages([
                    'mission' => [$locked->prestationDeadlineIsTooLate()
                        ? Mission::prestationDeadlineTooLateMessage('elle ne peut pas recevoir de nouvelles places.')
                        : "Impossible d'ajouter des places à cette mission."],
                ]);
            }

            $locked->update([
                'nombre_faces_voulu' => $locked->nombre_faces_voulu + $places,
                'status' => MissionStatus::Published,
            ]);

            Log::info('Places added to UGC mission', [
                'mission_id' => $locked->id,
                'places' => $places,
                'nombre_faces_voulu' => $locked->nombre_faces_voulu,
            ]);

            return $locked;
        });
    }

    /**
     * Mark a mission as completed.
     * Only closed missions (with paid payment) can be completed.
     * Releases escrowed funds to selected faces.
     * Once completed, the mission cannot be modified (FINAL state).
     *
     * @return Mission The completed mission (fresh from database)
     */
    public function completeMission(Mission $mission): Mission
    {
        if ($mission->type_mission === MissionType::Ugc) {
            $completed = $this->completeUgcMission($mission, throwWhenBlocked: true);

            /** @var Mission $completed */
            return $completed;
        }

        return DB::transaction(function () use ($mission): Mission {
            // Serialise with a concurrent delete / attendance action and re-read the state
            // under lock: the same entry can never be paid twice through different keys.
            /** @var Mission $mission */
            $mission = Mission::query()->lockForUpdate()->findOrFail($mission->id);

            if (! in_array($mission->status, [MissionStatus::Closed, MissionStatus::PendingAttendanceValidation], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Cette mission ne peut pas être terminée dans son état actuel.'],
                ]);
            }

            if ($mission->hasOpenAttendanceDispute()) {
                throw ValidationException::withMessages([
                    'status' => ['Une absence est encore dans sa fenêtre de contestation de 72 h ou fait l\'objet d\'un litige : la mission ne peut pas être terminée pour le moment.'],
                ]);
            }

            if (! $this->missionPaymentService->hasPaidPayment($mission)) {
                throw new \RuntimeException('Mission completion requires a confirmed payment.');
            }

            if ($this->missionPaymentService->hasUnconfirmedSelectedFaces($mission)) {
                throw new \RuntimeException('Mission completion requires all selected faces to confirm participation.');
            }

            // FIX-26.2 BACKWARD-COMPAT BRIDGE — TEMPORARY
            // Auto-mark all `Locked + pending` entries as `present` so the legacy Producer
            // flow (POST /api/v1/producer/missions/{uuid}/complete, called by older clients
            // and existing CompleteMissionTest fixtures) continues to behave as before.
            // FIX-26.4 added the new attendance endpoint
            // (POST /api/v1/producer/missions/{uuid}/validate-attendance) but kept this
            // bridge intact to avoid migrating CompleteMissionTest. Bridge retirement is
            // deferred to FIX-26.10 (legacy auto-release-funds cron deprecation).
            $mission->payment?->entries()
                ->where('escrow_status', EscrowStatus::Locked)
                ->where('attendance_status', AttendanceStatus::Pending)
                // Lot B4 : une place libérée n'est jamais versée.
                ->whereNull('freed_at')
                ->update(['attendance_status' => AttendanceStatus::Present]);

            // Release funds to selected faces if payment exists
            $this->missionPaymentService->releaseFunds($mission);

            $mission->update([
                'status' => MissionStatus::Completed,
            ]);

            /** @var Mission $freshMission */
            $freshMission = $mission->fresh();
            $this->notifyProducerOnCompletion($freshMission);

            return $freshMission;
        }, 3);
    }

    /**
     * Lot B8 : termine une mission UGC si la règle de fin est remplie (sweep, validation de
     * l'Avis). Sans effet sinon. Retourne vrai si la mission vient d'être terminée.
     */
    public function completeUgcMissionIfFinished(Mission $mission): bool
    {
        if ($mission->type_mission !== MissionType::Ugc) {
            return false;
        }

        return $this->completeUgcMission($mission, throwWhenBlocked: false) !== null;
    }

    /**
     * Fin d'une mission UGC sous verrou : aucun mouvement d'argent (commission payée à la
     * publication, escrow hybride déjà libéré ou remboursé candidature par candidature).
     *
     * @throws ValidationException quand $throwWhenBlocked et que la règle de fin bloque
     */
    private function completeUgcMission(Mission $mission, bool $throwWhenBlocked): ?Mission
    {
        $completed = DB::transaction(function () use ($mission, $throwWhenBlocked): ?Mission {
            /** @var Mission $locked */
            $locked = Mission::query()->lockForUpdate()->findOrFail($mission->id);

            if ($locked->type_mission !== MissionType::Ugc) {
                return null;
            }

            $blocker = $locked->canBeCompleted() ? null : ($locked->completionBlocker() ?? ['status', 'Cette mission ne peut pas être terminée dans son état actuel.']);

            if ($blocker !== null) {
                if ($throwWhenBlocked) {
                    throw ValidationException::withMessages([$blocker[0] => [$blocker[1]]]);
                }

                return null;
            }

            $locked->update(['status' => MissionStatus::Completed]);

            /** @var Mission $fresh */
            $fresh = $locked->fresh();

            return $fresh;
        }, 3);

        if ($completed !== null) {
            $this->notifyProducerOnCompletion($completed);
        }

        return $completed;
    }

    public function notifyProducerOnCompletion(Mission $mission): void
    {
        /** @var User|null $producerUser */
        $producerUser = User::where('userable_type', Producer::class)
            ->where('userable_id', $mission->producer_id)
            ->first();

        // Compte supprimé : plus personne ne lit ses messages.
        if (! $producerUser || User::isAnonymizedEmail((string) $producerUser->email)) {
            return;
        }

        try {
            Notification::create([
                'user_id' => $producerUser->id,
                'type' => 'mission_completed_producer',
                'data' => [
                    // Lot C8 : invitation à noter les Faces, facultative et sans relance.
                    'message' => "La mission \"{$mission->titre}\" est terminée. Vous pouvez noter vos Faces (facultatif).",
                    'mission_id' => $mission->id,
                    'url' => "/producer/missions/{$mission->uuid}?tab=candidatures",
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('Mission completion notification for producer failed', [
                'mission_id' => $mission->id,
                'producer_id' => $mission->producer_id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
