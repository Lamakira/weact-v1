<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\PriceValueAnswer;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcTunnelStatus;
use App\Events\PrestationVisitConfirmed;
use App\Events\ProductReceived;
use App\Events\ShipmentConfirmed;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\ImageContract;
use App\Models\Mission;
use App\Models\Shipment;
use App\Models\User;
use App\Services\ProductPhotoService;
use App\Support\UgcPrestation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Confirmation d'expédition d'un deal UGC (FR6 étape 3) : crée le Shipment
 * polymorphe (owner Booking accepté | Candidature confirmée), fige le snapshot
 * destinataire et ouvre le micro-tunnel à `shipped`. Transitions gardées
 * idempotentes sous lock owner (AR2) ; unique DB en backstop. Le dispatch
 * ShipmentConfirmed est POST-COMMIT (D-3.1.i, leçon AC6↔S-3 de 2.5).
 */
class UgcShipmentService
{
    public function __construct(
        private readonly ProductPhotoService $productPhotoService,
        private readonly UgcTunnelGuard $guard,
        private readonly UgcDisputeService $disputes,
        private readonly ReliabilityReportService $reliability,
    ) {}

    /**
     * @param  array{transporteur: string, numero_suivi: string, note_envoi?: string|null}  $data
     * @return array{outcome: string, shipment?: Shipment}
     */
    public function confirm(Booking|Candidature $owner, array $data): array
    {
        $result = DB::transaction(function () use ($owner, $data): array {
            if ($owner instanceof Booking) {
                /** @var Booking $locked */
                $locked = Booking::query()->lockForUpdate()->findOrFail($owner->id);
                $guard = $this->guard->blocker($locked);
                $face = $locked->face?->userable; // face_id = users.id → User->userable = Face
            } else {
                /** @var Candidature $locked */
                $locked = Candidature::query()->lockForUpdate()->findOrFail($owner->id);
                $guard = $this->guard->blocker($locked);
                $face = $locked->face; // face_id = faces.id → Face direct
            }

            // Prestation (#319, place de mission #335) : rien n'est jamais expédié. Avant l'idempotence : sa
            // ligne existe dès la confirmation, ce n'est pas une expédition « déjà confirmée ».
            if (UgcPrestation::is($locked)) {
                return ['outcome' => 'prestation'];
            }

            if ($guard !== null) {
                return ['outcome' => $guard];
            }

            // Idempotence : re-check sous lock (sérialisé par le lock owner).
            if ($locked->shipment()->exists()) {
                return ['outcome' => 'already'];
            }

            if (! $face instanceof Face) {
                Log::critical('UGC shipment: Face introuvable pour le snapshot destinataire', [
                    'owner_type' => $locked::class,
                    'owner_id' => $locked->id,
                ]);

                return ['outcome' => 'invalid_status'];
            }

            // Son adresse est effacée : le colis n'arriverait à personne.
            if (User::isDeletedProfile(Face::class, $face->id)) {
                return ['outcome' => 'face_deleted'];
            }

            try {
                $shipment = $locked->shipment()->create([
                    'transporteur' => $data['transporteur'],
                    'numero_suivi' => $data['numero_suivi'],
                    'note_envoi' => $data['note_envoi'] ?? null,
                    'tunnel_status' => UgcTunnelStatus::Shipped,
                    'shipped_at' => now(),
                    // prenom/nom font 255 chacun — la concat peut dépasser la colonne (255).
                    'destinataire_nom' => Str::limit(trim($face->prenom.' '.$face->nom), 255, ''),
                    'destinataire_ville' => $face->ville,
                    'destinataire_pays' => $face->pays,
                ]);
            } catch (UniqueConstraintViolationException) {
                // Backstop shipments_owner_unique (D-3.1.b) : un writer hors-lock
                // a gagné la course — même contrat que le re-check exists().
                return ['outcome' => 'already'];
            }

            return ['outcome' => 'confirmed', 'shipment' => $shipment];
        });

        // Post-commit : un rollback ne doit pas notifier (D-2.4.f reconduite).
        if ($result['outcome'] === 'confirmed') {
            ShipmentConfirmed::dispatch($result['shipment']);
        }

        return $result;
    }

    /**
     * « Produit reçu » (FR6 étape 4) : fige recu_le (ancre du chrono Unboxing,
     * dérivé — D-3.3.a) et ouvre `received`. Idempotent sur le FAIT de
     * réception (recu_le, D-3.3.d) ; gardes owner ré-exécutées sous
     * transaction (statut + refund — action #5 rétro). Dispatch POST-COMMIT.
     * Un signalement « produit non reçu » ouvert se ferme dans la même transaction.
     *
     * Les photos de réception (1-2, obligatoires côté HTTP — spec réception)
     * sont stockées DANS la transaction, uniquement sur l'issue `received`
     * (après les gardes idempotence/statut/owner) : un échec de stockage
     * rollback le passage `Shipped → Received` ET n'émet pas ProductReceived
     * (post-commit préservé). Le défaut `[]` sert les appels internes/tests
     * unitaires directs (le chemin HTTP passe par ConfirmReceiptRequest, qui
     * impose 1-2 photos).
     *
     * @param  list<\Illuminate\Http\UploadedFile>  $photos
     * @return array{outcome: string, shipment?: Shipment, closed_report?: bool}
     */
    public function markReceived(Shipment $shipment, array $photos = [], ?PriceValueAnswer $valueAnswer = null): array
    {
        $result = DB::transaction(function () use ($shipment, $photos, $valueAnswer): array {
            /** @var Shipment $locked */
            $locked = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            // Idempotence sur le FAIT de réception : un second clic ne
            // réinitialise JAMAIS le chrono, quelle que soit la position du
            // tunnel (qui avancera aux épics 4-5). AVANT tout stockage : une
            // re-confirmation n'ajoute jamais de photos (I/O matrix).
            if ($locked->recu_le !== null) {
                return ['outcome' => 'already'];
            }

            if ($locked->tunnel_status !== UgcTunnelStatus::Shipped) {
                return ['outcome' => 'invalid_status'];
            }

            $owner = $locked->owner;

            $guard = $owner instanceof Booking || $owner instanceof Candidature
                ? $this->guard->blocker($owner)
                : 'invalid_status';

            if ($guard !== null) {
                return ['outcome' => $guard];
            }

            // Question de valeur (#317) : obligatoire sur un deal du nouveau régime. Déjà refusée par
            // ConfirmReceiptRequest ; relue ici pour tout autre appelant.
            if ($valueAnswer === null
                && ($owner instanceof Booking || $owner instanceof Candidature)
                && $this->reliability->requiresAnswer($owner)) {
                return ['outcome' => 'value_answer_required'];
            }

            $closedReport = $this->disputes->withdrawReportOnReceipt($locked);
            $locked->markReceivedAt(now());

            // Un « Non » crée le signalement de fiabilité, dans cette transaction ; sans effet sur
            // l'argent du deal et sur un ancien deal.
            if ($valueAnswer !== null) {
                $this->reliability->record($locked, $valueAnswer);
            }

            // Preuve « produit reçu » : disque privé, kind='reception'. attach()
            // écrit les originaux puis les rows DANS cette transaction ; un throw
            // (disque plein, row en échec) nettoie les fichiers et remonte pour
            // rollback le passage Received + empêcher le dispatch post-commit.
            $this->productPhotoService->attach(
                $locked,
                $photos,
                (string) config('ugc.storage_disk', 'local'),
                'reception',
            );

            return ['outcome' => 'received', 'shipment' => $locked, 'closed_report' => $closedReport];
        });

        // Post-commit : un rollback ne doit pas notifier (D-2.4.f reconduite).
        if ($result['outcome'] === 'received') {
            ProductReceived::dispatch($result['shipment'], $result['closed_report']);
        }

        return $result;
    }

    /**
     * Confirmation de passage d'une prestation, booking (#320) ou place de mission (#336) : elle
     * remplace la réception d'un produit. Sous le verrou de l'envoi (et de la place, freshDealOf) :
     * pose recu_le (ancre de la vidéo sur place), passe le tunnel à `received`, enregistre la réponse
     * à la question de valeur et stocke les 1 ou 2 photos comme des photos de réception. Une seule
     * fois, pendant la période de validité (dates du Bénin, bornes incluses), sur un deal payé, non
     * clos, sans litige ouvert. PrestationVisitConfirmed après le commit.
     *
     * @param  list<\Illuminate\Http\UploadedFile>  $photos
     * @return array{outcome: 'visited'|'already'|'invalid_status'|'refund_in_progress'|'too_early'|'too_late'|'dispute_open'|'value_answer_required', shipment?: Shipment, terms?: Booking|Mission}
     */
    public function confirmVisit(Shipment $shipment, array $photos, ?PriceValueAnswer $valueAnswer): array
    {
        $result = DB::transaction(function () use ($shipment, $photos, $valueAnswer): array {
            /** @var Shipment $locked */
            $locked = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);
            $deal = $this->freshDealOf($locked);
            // Un booking porte sa période ; une place lit celle de sa mission.
            $terms = UgcPrestation::terms($deal);

            if ($deal === null || $terms?->isPrestation() !== true) {
                return ['outcome' => 'invalid_status'];
            }

            // Une seule confirmation, avant tout stockage : un second envoi n'ajoute aucune photo.
            if ($locked->recu_le !== null) {
                return ['outcome' => 'already', 'terms' => $terms];
            }

            $guard = $locked->tunnel_status === UgcTunnelStatus::AwaitingVisit
                ? $this->guard->blocker($deal)
                : 'invalid_status';

            if ($guard !== null) {
                return ['outcome' => $guard];
            }

            $today = Mission::businessToday();
            if ($terms->validity_starts_on !== null && $today < $terms->validity_starts_on->toDateString()) {
                return ['outcome' => 'too_early', 'terms' => $terms];
            }
            if ($terms->validity_ends_on !== null && $today > $terms->validity_ends_on->toDateString()) {
                return ['outcome' => 'too_late', 'terms' => $terms];
            }

            if ($deal->ugcDisputes()->where('status', UgcDisputeStatus::Open->value)->exists()) {
                return ['outcome' => 'dispute_open'];
            }

            // Question de valeur : déjà refusée par ConfirmVisitRequest ; relue ici pour tout autre appelant.
            if ($valueAnswer === null && $this->reliability->requiresAnswer($deal)) {
                return ['outcome' => 'value_answer_required'];
            }

            $locked->markReceivedAt(now());

            // Un « Non » crée le signalement de fiabilité, dans cette transaction ; sans effet sur l'argent.
            if ($valueAnswer !== null) {
                $this->reliability->record($locked, $valueAnswer);
            }

            // Mêmes disque et kind que les photos de réception : un échec de stockage annule le passage.
            $this->productPhotoService->attach(
                $locked,
                $photos,
                (string) config('ugc.storage_disk', 'local'),
                'reception',
            );

            // Le contrat d'image d'une prestation seule prend effet au passage, comme un produit seul à
            // sa réception (écrit après le commit).
            ImageContract::markEffectiveOnReception($deal);

            return ['outcome' => 'visited', 'shipment' => $locked];
        });

        if ($result['outcome'] === 'visited') {
            PrestationVisitConfirmed::dispatch($result['shipment']);
        }

        return $result;
    }

    /**
     * Le deal de cet envoi, tel qu'il est maintenant. Une place de mission est verrouillée : la libérer
     * la verrouille aussi (MissionPaymentService::closeUgcCandidatureSlot), donc une place libérée au
     * même moment n'est jamais aussi « passage confirmé ».
     */
    private function freshDealOf(Shipment $locked): Booking|Candidature|null
    {
        $deal = $locked->owner;

        if ($deal instanceof Candidature) {
            $deal = Candidature::query()->lockForUpdate()->findOrFail($deal->id);
            $locked->setRelation('owner', $deal);
        }

        return $deal;
    }
}
