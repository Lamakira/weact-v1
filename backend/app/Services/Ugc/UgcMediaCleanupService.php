<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Models\Candidature;
use App\Models\Mission;
use App\Models\PriceProof;
use App\Models\ProductPhoto;
use App\Models\Shipment;
use App\Support\ImageVariantGenerator;

/**
 * Nettoyage explicite des médias UGC (product_photos + price_proofs + shipments + deliverables)
 * au hard-delete d'une mission. Une suppression de compte, elle, garde les médias
 * des deals (App\Services\Account\AccountErasure).
 *
 * Ces 3 tables enfants sont polymorphes SANS FK : une cascade DB ne les touche
 * jamais et ne réveille aucun event Eloquent. Le nettoyage est donc appelé
 * explicitement par MissionService::deleteMission, DANS sa transaction et AVANT la
 * cascade, pour supprimer les rows tant que l'owner existe encore, puis les
 * fichiers (disque public/privé, résolu par-row) une fois la transaction validée
 * — sinon rows et fichiers restent orphelins (ce que la commande
 * ugc:purge-orphan-media rattrape a posteriori).
 *
 * Idempotent et défensif (calque ProductPhotoService::detachAll /
 * ImageVariantGenerator::deleteFiles) : un fichier déjà absent est ignoré, une
 * entité sans média est un no-op.
 */
class UgcMediaCleanupService
{
    public function __construct(
        private readonly ImageVariantGenerator $imageVariantGenerator,
        private readonly UgcDeliverableService $deliverableService,
        private readonly PriceProofService $priceProofService,
    ) {}

    private bool $deferringFiles = false;

    /** @var list<\Closure> */
    private array $deferredFileDeletions = [];

    /**
     * La variante « DeferringFiles » ne supprime que les ROWS : les fichiers sont différés et
     * rendus dans une closure à appeler APRÈS le commit de la transaction englobante (un rollback
     * ne perd alors aucun fichier).
     */
    public function purgeForMissionDeferringFiles(Mission $mission): \Closure
    {
        return $this->deferringFiles(fn () => $this->purgeForMission($mission));
    }

    private function deferringFiles(\Closure $purge): \Closure
    {
        $this->deferringFiles = true;

        try {
            $purge();
            $jobs = $this->deferredFileDeletions;
        } finally {
            $this->deferringFiles = false;
            $this->deferredFileDeletions = [];
        }

        return function () use ($jobs): void {
            foreach ($jobs as $job) {
                try {
                    $job();
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('UgcMediaCleanupService: suppression différée de fichier échouée', [
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        };
    }

    private function removeFiles(\Closure $deletion): void
    {
        if ($this->deferringFiles) {
            $this->deferredFileDeletions[] = $deletion;

            return;
        }

        $deletion();
    }

    /**
     * Nettoie les médias d'une mission supprimée : ses product_photos (disque
     * public) ET, pour chaque candidature, son shipment (+ photos de réception)
     * et ses deliverables.
     */
    public function purgeForMission(Mission $mission): void
    {
        $this->purgeOwner($mission);

        foreach ($mission->candidatures()->get() as $candidature) {
            /** @var Candidature $candidature */
            $this->purgeOwner($candidature);
        }
    }

    /**
     * Supprime fichiers + rows de tous les médias directement portés par un
     * owner : ses product_photos (Mission public | Shipment réception) et, pour une
     * Candidature, ses deliverables et son shipment.
     *
     * Les photos de réception vivent sur le Shipment (owner distinct de la
     * Candidature) : la récursion sur le shipment les purge.
     * Idempotent : un owner sans média est un no-op.
     */
    private function purgeOwner(Candidature|Shipment|Mission $owner): void
    {
        // product_photos : Mission (public) et Shipment (photos de réception, privé)
        // portent la relation ; une Candidature n'en porte pas.
        if (! $owner instanceof Candidature) {
            foreach ($owner->productPhotos()->get() as $photo) {
                /** @var ProductPhoto $photo */
                $this->removeFiles(fn () => $this->imageVariantGenerator->deleteFiles($photo));
                $photo->delete();
            }
        }

        // Preuves de prix (#315) : portées par la Mission, fichiers sur le disque UGC privé.
        if ($owner instanceof Mission) {
            foreach ($owner->priceProofs()->get() as $proof) {
                /** @var PriceProof $proof */
                $this->removeFiles(fn () => $this->priceProofService->deleteFile($proof));
                $proof->delete();
            }
        }

        // deliverables + shipment : portés par la Candidature.
        if ($owner instanceof Candidature) {
            // Les litiges du deal restent (trace de décision et d'argent) mais sans aucun message.
            UgcDisputeErasure::messagesOfDeal($owner);

            foreach ($owner->deliverables()->get() as $deliverable) {
                $this->removeFiles(fn () => $this->deliverableService->deleteFiles($deliverable));
                $deliverable->delete();
            }

            // Le Shipment n'a pas de fichier propre : on purge d'abord ses photos
            // de réception (récursion), puis la row.
            $shipment = $owner->shipment;
            if ($shipment !== null) {
                $this->purgeOwner($shipment);
                $shipment->delete();
            }
        }
    }
}
