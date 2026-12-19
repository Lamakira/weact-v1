<?php

declare(strict_types=1);

namespace App\Services;

use App\Concerns\RecordsFinancialEvent;
use App\Enums\BookingCancellationReason;
use App\Enums\BookingStatus;
use App\Enums\CompensationType;
use App\Enums\DisputeResolutionOutcome;
use App\Enums\EscrowStatus;
use App\Enums\FinancialEventType;
use App\Enums\PriceReviewStatus;
use App\Enums\UgcNature;
use App\Enums\UgcRefundReason;
use App\Enums\UgcTunnelStatus;
use App\Enums\WalletCreditMotif;
use App\Events\BookingAccepted;
use App\Events\BookingCancelled;
use App\Events\BookingCompleted;
use App\Events\BookingCreated;
use App\Events\BookingDisputeSettled;
use App\Events\BookingExpired;
use App\Events\BookingNoShowReported;
use App\Events\BookingPaid;
use App\Events\BookingPartiallyConfirmed;
use App\Events\BookingRefused;
use App\Exceptions\SignatureCodeException;
use App\Mail\WalletCreditedMail;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\EscrowTransaction;
use App\Models\Face;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\User;
use App\Services\Account\ManualRefundLedger;
use App\Services\Agenda\FaceAgendaService;
use App\Services\ImageContract\ImageContractService;
use App\Services\Ugc\PriceProofService;
use App\Services\Ugc\PriceReviewService;
use App\Services\Ugc\UgcCommissionService;
use App\Services\Ugc\UgcCreationGate;
use App\Services\Ugc\UgcRefundService;
use App\Services\Ugc\UgcTunnelGuard;
use App\Support\FedapayPollCache;
use App\Support\PriceProofs;
use App\ValueObjects\BookingPricing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BookingService
{
    use RecordsFinancialEvent;

    /** Fenêtre de contestation Face avant remboursement automatique du Producteur. */
    public const DISPUTE_WINDOW_HOURS = 72;

    /** Au-delà, un booking payé sans suite est « legacy » : jamais relancé ni payé automatiquement. */
    public const LEGACY_AFTER_DAYS = 30;

    /** Relance 24 h après la fin du jour de tournage (jour J + 2 à 00:00). */
    public const REMINDER_AFTER_DAYS = 2;

    /** Paiement automatique de la Face 7 jours après la fin du jour de tournage (jour J + 8 à 00:00). */
    public const SILENT_AUTO_COMPLETE_AFTER_DAYS = 8;

    /** Motif posé sur une demande refusée automatiquement : la Face a accepté une autre demande sur ces dates. */
    public const OVERLAP_AUTO_REFUSAL_REASON = 'La Face a accepté une autre demande sur ces dates : votre demande a été refusée automatiquement.';

    public function __construct(
        private readonly FedapayService $fedapayService,
        private readonly EscrowService $escrowService,
        private readonly WalletService $walletService,
        private readonly FaceEntitlementService $faceEntitlementService,
        private readonly UgcCommissionService $ugcCommissionService,
        private readonly UgcRefundService $ugcRefundService,
        private readonly ProductPhotoService $productPhotoService,
        private readonly PriceProofService $priceProofService,
        private readonly ImageContractService $imageContractService,
        private readonly FaceAgendaService $faceAgendaService,
        private readonly ManualRefundLedger $manualRefunds,
        private readonly UgcTunnelGuard $tunnelGuard,
    ) {}

    /**
     * Create a new booking request.
     *
     * @param  array<string, mixed>  $data  Validated request data
     * @param  User  $producer  The authenticated Producer user
     * @return Booking The newly created booking
     *
     * @throws ValidationException
     */
    public function create(array $data, User $producer, ?string $userAgent = null, ?PriceProofs $priceProofs = null): Booking
    {
        // Preuves de prix (#315) : celles de la requête ; à défaut, lues dans les données validées.
        $priceProofs ??= PriceProofs::fromValidated($data);
        $face = Face::where('uuid', $data['face_id'])->firstOrFail();
        $faceUser = User::where('userable_type', Face::class)
            ->where('userable_id', $face->id)
            ->firstOrFail();

        // FR11: Validate Face availability
        if (! $face->is_available) {
            throw ValidationException::withMessages([
                'face_id' => ['Cette Face n\'est pas disponible pour le moment.'],
            ]);
        }

        // FR10: Validate minimum 4h duration (cash bookings only — a UGC dotation has no shoot duration).
        if (($data['type_contenu'] ?? null) !== 'UGC' && ($data['duree_heures'] ?? 0) < 4) {
            throw ValidationException::withMessages([
                'duree_heures' => ['La duree minimale est de 4 heures.'],
            ]);
        }

        // Calendrier de la Face : une demande cash ne peut pas tomber sur un jour qu'elle a bloqué
        // (un booking UGC n'a pas de date de tournage).
        if (($data['type_contenu'] ?? null) !== 'UGC') {
            $blockedDay = $this->faceAgendaService->firstBlockedDay($face->id, (string) $data['date_debut'], (string) $data['date_fin']);

            if ($blockedDay !== null) {
                throw ValidationException::withMessages([
                    'date_debut' => ["Cette Face a indiqué être indisponible le {$this->faceAgendaService->frenchDay($blockedDay)}. Choisissez d'autres dates."],
                ]);
            }
        }

        $withContract = $this->imageContractService->enabled();
        if ($withContract && (! is_array($data['image_terms'] ?? null) || ! is_array($data['signature'] ?? null))) {
            throw ValidationException::withMessages([
                'signature' => ['Les conditions d\'utilisation de l\'image et la signature sont requises.'],
            ]);
        }

        // Autorisation d'image : le code se vérifie DANS la transaction de création. Un code faux
        // ne laisse ni booking, ni contrat, ni événement. L'échec est levé APRÈS le commit : lever
        // dans la transaction annulerait l'incrément du compteur de tentatives.
        $failure = null;

        $booking = DB::transaction(function () use ($data, $producer, $faceUser, $face, $withContract, $userAgent, $priceProofs, &$failure): ?Booking {
            $challenge = null;
            if ($withContract) {
                $verified = $this->imageContractService->verifyProducerCode($producer, (string) ($data['signature']['code'] ?? ''));
                if ($verified instanceof SignatureCodeException) {
                    $failure = $verified;

                    return null;
                }
                $challenge = $verified;
            }

            // UGC (story 1.1 ; RH.2): compensation produit/hybride — produit seul = commission sur la
            // valeur produit (compute) ; hybride = cash tarifé comme un booking cash (BookingPricing,
            // modèle two-sided : Producteur +10 % flat, Face −palier, WeAct les deux). Pas de tarif
            // horaire ni de garde tarif. Le chemin cash reste strictement inchangé.
            $booking = ($data['type_contenu'] ?? null) === 'UGC'
                ? $this->createUgcBooking($data, $producer, $faceUser, $face, $priceProofs)
                : $this->createCashBooking($data, $producer, $faceUser, $face);

            if ($challenge !== null) {
                $this->imageContractService->createForBooking(
                    $booking,
                    $producer,
                    $face,
                    $data['image_terms'],
                    $challenge,
                    trim((string) $data['signature']['name']),
                    $userAgent,
                );
            }

            return $booking;
        });

        if ($failure !== null) {
            throw $failure;
        }

        BookingCreated::dispatch($booking);
        app(PriceReviewService::class)->announceIfHeld($booking);

        return $booking;
    }

    /**
     * Cash booking path (existing behavior, unchanged) — server-side pricing via BookingPricing VO.
     *
     * @param  array<string, mixed>  $data
     */
    private function createCashBooking(array $data, User $producer, User $faceUser, Face $face): Booking
    {
        // FR4: Calculate pricing via BookingPricing VO (server-side recalculation)
        $tarifBase = $this->calculateTarifBase($face, (int) $data['duree_heures']);

        if ($tarifBase === 0) {
            throw ValidationException::withMessages([
                'face_id' => ['Cette Face n\'a pas encore défini ses tarifs.'],
            ]);
        }

        // FP-3.1a: Face-side commission is tier-driven (Découverte 15 % / Starter-Pro 10 % / Élite 5 %),
        // locked in at booking creation. Producer side stays a flat 10 % (BookingPricing constant).
        $faceCommissionRate = $this->faceEntitlementService->capabilities($face)->commissionRate;
        $pricing = new BookingPricing($tarifBase, $faceCommissionRate);

        return Booking::create([
            'face_id' => $faceUser->id,
            'producer_id' => $producer->id,
            'status' => BookingStatus::Pending,
            'date_debut' => $data['date_debut'],
            'date_fin' => $data['date_fin'],
            'duree_heures' => $data['duree_heures'],
            'type_contenu' => $data['type_contenu'],
            'lieu' => ! empty($data['lieu']) ? $data['lieu'] : null,
            'message' => $data['message'] ?? null,
            'tarif_base' => $pricing->baseTarif,
            'montant_total_producteur' => $pricing->totalProducerPays,
            'montant_face_recoit' => $pricing->faceReceives,
        ]);
    }

    /**
     * UGC booking path (story 1.1, D-1.1.b ; RH.2): bypass de la garde tarif (tarif_base=0).
     * Hybride = le cash se tarife comme un booking cash (BookingPricing : Producteur +10 % flat,
     * Face −palier) → commission_ugc=platformRevenue, montant_total_producteur=totalProducerPays,
     * montant_face_recoit=faceReceives. Produit seul = commission produit (compute),
     * montant_total_producteur=commission, montant_face_recoit=0.
     * Escrow du net Face = RH.2 (markBookingCommissionPaid) ; versement Face = RH.3.
     *
     * @param  array<string, mixed>  $data
     */
    private function createUgcBooking(array $data, User $producer, User $faceUser, Face $face, PriceProofs $priceProofs): Booking
    {
        app(UgcCreationGate::class)->assertCanCreate($producer); // #318 : sanctions de fiabilité
        $compensation = $data['type_compensation'];
        $valeurProduit = (int) $data['valeur_produit'];
        $isHybrid = $compensation === CompensationType::Hybrid->value;
        $nombreVideos = $isHybrid ? (int) $data['nombre_videos'] : (int) config('ugc.product_only_video_count');

        if ($isHybrid) {
            // RH.2 : le cash hybride se tarife comme un booking cash (BookingPricing) —
            // Producteur +10 % flat, Face −palier. Le produit reste hors-plateforme.
            $montantRemuneration = (int) $data['montant_remuneration'];
            $pricing = new BookingPricing(
                $montantRemuneration,
                $this->faceEntitlementService->capabilities($face)->commissionRate,
            );
            $commission = $pricing->platformRevenue;               // round(cash×0.10) + round(cash×palier)
            $montantTotalProducteur = $pricing->totalProducerPays; // cash + round(cash×0.10)
            $montantFaceRecoit = $pricing->faceReceives;           // cash − round(cash×palier)
        } else {
            $montantRemuneration = 0;
            $amounts = $this->ugcCommissionService->productOnlyAmounts($valeurProduit); // produit seul
            $commission = $amounts['commission_ugc'];
            $montantTotalProducteur = $amounts['montant_total_producteur'];
            $montantFaceRecoit = $amounts['montant_face_recoit'];
        }

        // Nature (#319) : absente = produit. Une prestation n'a ni photo produit ni expédition ; un
        // produit n'a aucun champ de prestation, même si un client en envoie.
        $isPrestation = ($data['ugc_nature'] ?? null) === UgcNature::Prestation->value;
        $prestation = $isPrestation
            ? [
                'ugc_nature' => UgcNature::Prestation,
                'prestation_description' => $data['prestation_description'],
                'prestation_location' => $data['prestation_location'],
                'prestation_address' => $data['prestation_address'],
                'validity_starts_on' => $data['validity_starts_on'],
                'validity_ends_on' => $data['validity_ends_on'],
            ]
            : ['ugc_nature' => UgcNature::Product];

        // Photos produit (spec photos produit) : création + stockage originaux + rows
        // en transaction — sur throw, ProductPhotoService nettoie les fichiers écrits
        // et le booking est rollbacké. Jobs de variantes afterCommit.
        /** @var list<\Illuminate\Http\UploadedFile> $productPhotos */
        $productPhotos = $isPrestation ? [] : ($data['product_photos'] ?? []);

        return DB::transaction(function () use (
            $producer,
            $faceUser,
            $data,
            $compensation,
            $valeurProduit,
            $nombreVideos,
            $isHybrid,
            $montantRemuneration,
            $commission,
            $montantTotalProducteur,
            $montantFaceRecoit,
            $productPhotos,
            $priceProofs,
            $prestation,
        ): Booking {
            $booking = Booking::create([
                'face_id' => $faceUser->id,
                'producer_id' => $producer->id,
                'status' => BookingStatus::Pending,
                // UGC dotations have no shoot date/duration/location — never persist them, even
                // if a client sends them (the form omits them; this enforces the invariant server-side).
                'date_debut' => null,
                'date_fin' => null,
                'duree_heures' => null,
                'type_contenu' => 'UGC',
                'lieu' => null,
                'message' => $data['message'] ?? null,
                'tarif_base' => 0,                                    // D-1.1.b : pas de tarif horaire
                'montant_face_recoit' => $montantFaceRecoit,          // net Face (0 si produit seul)
                'montant_total_producteur' => $montantTotalProducteur,
                'type_compensation' => $compensation,
                'nom_produit' => $data['nom_produit'],
                'valeur_produit' => $valeurProduit,
                'nombre_videos' => $nombreVideos,
                'montant_remuneration' => $isHybrid ? $montantRemuneration : null,
                'commission_ugc' => $commission,
                // Nouveau régime (C1) : tout nouveau booking UGC, avec ou sans preuve jointe.
                'price_proof_required' => true,
                // Sans aucune preuve, l'admin vérifie la valeur avant que la demande parte (#316, C9).
                'price_review_status' => $priceProofs->isEmpty() ? PriceReviewStatus::Pending : null,
                ...$prestation,
            ]);

            // Photos d'un booking = disque UGC PRIVÉ (URLs signées, deux parties) —
            // jamais `public`, contrairement aux photos de mission (décision PO 2026-07-06).
            $this->productPhotoService->attach(
                $booking,
                $productPhotos,
                (string) config('ugc.storage_disk', 'local'),
            );

            // Preuves de prix (#315), stockées dans la même transaction.
            $this->priceProofService->attach($booking, $priceProofs);

            return $booking;
        });
    }

    /**
     * Accept a pending booking request.
     *
     * Un booking portant une autorisation d'image non signée par la Face ne s'accepte qu'avec
     * `signature` (nom + code reçu par e-mail) ; un booking sans contrat s'accepte comme avant.
     *
     * @param  array{name?: mixed, code?: mixed}|null  $signature
     *
     * @throws ValidationException
     * @throws SignatureCodeException
     */
    public function accept(Booking $booking, ?array $signature = null, ?string $userAgent = null): Booking
    {
        /** @var list<int> $concurrentPendingIds */
        $concurrentPendingIds = [];
        $signedContractId = null;
        $failure = null;

        $accepted = DB::transaction(function () use ($booking, $signature, $userAgent, &$concurrentPendingIds, &$signedContractId, &$failure) {
            $booking = $booking->lockForUpdate()->find($booking->id);

            // UGC (2.4) : l'acceptation n'ouvre qu'une fois la commission réglée.
            $expectedStatus = $booking->type_contenu === 'UGC'
                ? BookingStatus::CommissionPaid
                : BookingStatus::Pending;

            // Lot B10 : échéance de réponse de la Face (cash), appliquée à l'accept lui-même.
            if ($booking->status === BookingStatus::Pending && $booking->faceResponseWindowElapsed()) {
                throw ValidationException::withMessages([
                    'status' => ['Le délai de réponse est dépassé : cette demande a expiré.'],
                ]);
            }

            // Re-check sous lock du refund hors-procédure (AC8a/D-2.5.h) : la policy
            // est évaluée AVANT le lock — un webhook transaction.refunded settled
            // entre les deux laisserait accepter un deal remboursé.
            $refundedUgc = $booking->type_contenu === 'UGC' && $booking->commission_refunded_at !== null;

            if ($booking->status !== $expectedStatus || $refundedUgc) {
                throw ValidationException::withMessages([
                    'status' => ['Ce booking ne peut pas être accepté dans son état actuel.'],
                ]);
            }

            // Prestation : plus d'acceptation après la période de validité (la Face ne pourrait plus passer).
            $booking->assertPrestationPeriodNotOver('ce booking ne peut plus être accepté.');

            // Anti double-booking : les demandes Pending peuvent se chevaucher (la Face choisit),
            // mais une seule peut être acceptée par plage. On sérialise les accepts d'une même
            // Face en verrouillant sa ligne users (ordre : booking puis user, comme WalletService
            // appelé depuis les flux déjà sous lock booking). Bookings UGC sans dates : ignorés.
            if ($booking->date_debut !== null && $booking->date_fin !== null) {
                User::query()->whereKey($booking->face_id)->lockForUpdate()->first();

                $overlaps = Booking::query()
                    ->overlappingActiveForFace(
                        (int) $booking->face_id,
                        $booking->date_debut->copy()->startOfDay(),
                        $booking->date_fin->copy()->endOfDay(),
                        $booking->id,
                    )
                    // Lecture NON verrouillante, volontairement : sous REPEATABLE READ l'instantané
                    // naît à la première lecture simple de la transaction. Invariant : AUCUNE lecture
                    // simple avant le verrou de la Face ci-dessus (seulement des lockForUpdate), donc
                    // cette lecture voit l'accept concurrent validé pendant l'attente du verrou.
                    // Ne pas la rendre verrouillante : elle prendrait les verrous des autres bookings
                    // de la Face après celui de la Face, à l'inverse des flux de paiement
                    // (booking -> Face via WalletService::credit) => interblocage.
                    ->exists();

                if ($overlaps) {
                    throw ValidationException::withMessages([
                        'date_debut' => ['Vous avez déjà un booking accepté sur ces dates.'],
                    ]);
                }

                // Demandes concurrentes (lot B9) : relevées ici (lecture simple, après le verrou
                // de la Face, même raisonnement que ci-dessus) mais refusées APRÈS le commit,
                // chacune sous son propre verrou : les verrouiller ici inverserait l'ordre
                // booking -> Face des autres flux.
                $concurrentPendingIds = Booking::query()
                    ->pendingOverlappingForFace(
                        (int) $booking->face_id,
                        $booking->date_debut->copy()->startOfDay(),
                        $booking->date_fin->copy()->endOfDay(),
                        $booking->id,
                    )
                    ->pluck('id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();
            }

            // Après le verrou de la Face (invariant ci-dessus). Un deal UGC déjà réglé n'est pas concerné.
            if ($booking->status === BookingStatus::Pending) {
                $this->ensureNoDeletedParty($booking);
            }

            // Autorisation d'image : la signature de la Face se vérifie ICI, après les lectures
            // protégées par le verrou de la Face (invariant ci-dessus) et avant toute écriture.
            // Aucun statut ne change si le code est faux ; seul le compteur de tentatives persiste.
            $contract = $this->imageContractService->lockUnsignedContract($booking);
            if ($contract !== null) {
                $signed = $this->imageContractService->signByFace($contract, $booking, $signature, $userAgent);
                if ($signed instanceof SignatureCodeException) {
                    $failure = $signed;
                    $concurrentPendingIds = [];

                    return $booking;
                }
                $signedContractId = $signed->id;
            }

            $booking->update([
                'status' => BookingStatus::Accepted,
                'accepted_at' => now(),
                'payment_reminder_sent_at' => null,
            ]);

            // Booking prestation (#319) : le tunnel s'ouvre ici, sous le verrou de l'acceptation, là
            // où l'expédition d'un produit devient possible (même garde). Aucune donnée d'expédition.
            if ($booking->isPrestation() && $this->tunnelGuard->blocker($booking) === null) {
                $booking->shipment()->create(['tunnel_status' => UgcTunnelStatus::AwaitingVisit]);
            }

            BookingAccepted::dispatch($booking);

            return $booking->fresh();
        });

        if ($failure !== null) {
            throw $failure;
        }

        if ($signedContractId !== null) {
            $this->imageContractService->queuePdf($signedContractId);
        }

        foreach ($concurrentPendingIds as $concurrentId) {
            $this->autoRefuseConcurrentRequest($concurrentId);
        }

        return $accepted;
    }

    /**
     * Refus automatique d'une demande en attente dont les dates chevauchent un booking que
     * la Face vient d'accepter (lot B9). Transaction propre, idempotent : une demande déjà
     * traitée entre-temps (acceptée ailleurs, annulée, expirée) est laissée telle quelle.
     * Non-fatal : l'acceptation est déjà validée ; une demande restée en attente ne pourra
     * de toute façon plus être acceptée (contrôle de chevauchement) et expirera.
     */
    private function autoRefuseConcurrentRequest(int $bookingId): void
    {
        try {
            DB::transaction(function () use ($bookingId): void {
                /** @var Booking|null $locked */
                $locked = Booking::query()->lockForUpdate()->find($bookingId);

                if ($locked === null
                    || $locked->status !== BookingStatus::Pending
                    || $locked->type_contenu === 'UGC') {
                    return;
                }

                $locked->update([
                    'status' => BookingStatus::Refused,
                    'cancellation_reason' => self::OVERLAP_AUTO_REFUSAL_REASON,
                ]);

                BookingRefused::dispatch($locked->fresh(), true);
            });
        } catch (\Throwable $e) {
            Log::warning('Concurrent booking auto-refusal failed', [
                'booking_id' => $bookingId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Refuse a booking request.
     *
     * @throws ValidationException
     */
    public function refuse(Booking $booking, ?string $reason = null): Booking
    {
        $wasCommissionPaid = false;

        $refused = DB::transaction(function () use ($booking, $reason, &$wasCommissionPaid) {
            $booking = $booking->lockForUpdate()->find($booking->id);

            // UGC (2.4) : refus possible avant paiement et après (refund = story 2.5).
            $refusableStatuses = $booking->type_contenu === 'UGC'
                ? [BookingStatus::Pending, BookingStatus::CommissionPaid]
                : [BookingStatus::Pending];

            if (! in_array($booking->status, $refusableStatuses, true)) {
                throw ValidationException::withMessages([
                    'status' => ['Ce booking ne peut pas être refusé dans son état actuel.'],
                ]);
            }

            $wasCommissionPaid = $booking->status === BookingStatus::CommissionPaid;

            $booking->update([
                'status' => BookingStatus::Refused,
                'cancellation_reason' => $reason,
            ]);

            BookingRefused::dispatch($booking);

            return $booking->fresh();
        });

        // UGC (2.6) : un refus APRÈS encaissement règle le remboursement (crédit wallet
        // synchrone, post-commit, no-throw — l'API refuse a déjà réussi). Refus à pending : rien.
        if ($wasCommissionPaid && $refused->type_contenu === 'UGC') {
            $this->ugcRefundService->settleRefundForBooking($refused, UgcRefundReason::Refused);
        }

        return $refused;
    }

    /**
     * Cancel a booking (Producer only).
     * - pending/accepted: immediate cancel with no financial operation
     * - paid, before the shoot day: credit 90% to the Producer wallet immediately
     * - paid, from the shoot day: escrow held 72 h (Face can contest), refund via settleDispute
     *
     * @throws ValidationException
     */
    public function cancel(Booking $booking, string $reason, ?string $customReason = null): Booking
    {
        $customReason = trim((string) $customReason) ?: null;

        $cancelledBooking = DB::transaction(function () use ($booking, $reason, $customReason) {
            $booking = $booking->lockForUpdate()->find($booking->id);

            $cancellableStatuses = [
                BookingStatus::Pending,
                BookingStatus::Accepted,
                BookingStatus::Paid,
            ];

            if (! in_array($booking->status, $cancellableStatuses, true)) {
                throw ValidationException::withMessages([
                    'status' => ['Ce booking ne peut pas être annulé dans son état actuel.'],
                ]);
            }

            // D-5.0.b : defense-in-depth — un deal UGC dont la commission est payée
            // (escrow net Face Locked dès CommissionPaid, RH.2) n'est pas annulable
            // hors clôture (RH.3) / suspension (5.1). Garde primaire en policy.
            if ($booking->type_contenu === 'UGC'
                && in_array($booking->status, [BookingStatus::CommissionPaid, BookingStatus::Accepted], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Un deal UGC ne peut pas être annulé après paiement de la commission.'],
                ]);
            }

            // Annulation tardive d'un booking payé (à partir du jour du tournage) : les fonds
            // restent en séquestre 72 h, la Face peut contester ; sans contestation le
            // remboursement 90 % part automatiquement (bookings:settle-disputes).
            $settlementDueAt = null;

            if ($booking->status === BookingStatus::Paid) {
                $escrow = EscrowTransaction::query()
                    ->where('booking_id', $booking->id)
                    ->lockForUpdate()
                    ->first();

                if ($this->isShootDayReached($booking) && $escrow?->status === EscrowStatus::Locked->value) {
                    $settlementDueAt = now()->addHours(self::DISPUTE_WINDOW_HOURS);
                } else {
                    $this->escrowService->refund($booking, $this->walletService);
                }
            }

            $booking->update([
                'status' => BookingStatus::CancelledByProducer,
                'cancellation_reason' => BookingCancellationReason::from($reason)->value,
                'custom_cancellation_reason' => $reason === BookingCancellationReason::Other->value
                    ? $customReason
                    : null,
                'settlement_due_at' => $settlementDueAt,
            ]);

            return $booking->fresh();
        });

        try {
            BookingCancelled::dispatch($cancelledBooking);
        } catch (\Throwable $e) {
            Log::warning('BookingCancelled broadcast failed', [
                'booking_id' => $cancelledBooking->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $cancelledBooking;
    }

    /**
     * Cancel a booking as Face.
     * - accepted: immediate cancel with no financial operation
     * - paid: credit 90% to the Producer wallet
     * - after cancellation, apply face rating penalty (+1.0)
     *
     * @throws ValidationException
     */
    public function cancelByFace(Booking $booking, string $reason, ?string $customReason = null): Booking
    {
        $customReason = trim((string) $customReason) ?: null;

        $cancelledBooking = DB::transaction(function () use ($booking, $reason, $customReason) {
            $booking = $booking->lockForUpdate()->find($booking->id);

            $cancellableStatuses = [
                BookingStatus::Accepted,
                BookingStatus::Paid,
            ];

            if (! in_array($booking->status, $cancellableStatuses, true)) {
                throw ValidationException::withMessages([
                    'status' => ['Ce booking ne peut pas être annulé dans son état actuel.'],
                ]);
            }

            // D-5.0.b : defense-in-depth — la Face n'a aucune annulation volontaire
            // d'un deal UGC accepté (escrow net Face Locked, RH.2). Liste de statuts
            // explicite pour symétrie avec cancel() (statut UGC atteignable = Accepted).
            if ($booking->type_contenu === 'UGC'
                && in_array($booking->status, [BookingStatus::CommissionPaid, BookingStatus::Accepted], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Un deal UGC ne peut pas être annulé après paiement de la commission.'],
                ]);
            }

            if (! $booking->faceCancellationWindowOpen()) {
                throw ValidationException::withMessages([
                    'date_debut' => ["L'annulation n'est plus possible à moins de 24 h du jour du tournage."],
                ]);
            }

            if ($booking->status === BookingStatus::Paid) {
                $this->escrowService->refund($booking, $this->walletService);
            }

            $booking->update([
                'status' => BookingStatus::CancelledByFace,
                'cancellation_reason' => BookingCancellationReason::from($reason)->value,
                'custom_cancellation_reason' => $reason === BookingCancellationReason::Other->value
                    ? $customReason
                    : null,
            ]);

            return $booking->fresh();
        });

        // Dispatch after transaction commits. A broadcast failure is non-fatal:
        // the booking status is already persisted in DB.
        try {
            BookingCancelled::dispatch($cancelledBooking);
        } catch (\Throwable $e) {
            Log::warning('BookingCancelled broadcast failed', [
                'booking_id' => $cancelledBooking->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $cancelledBooking->loadMissing('face.userable');

            $faceProfile = $cancelledBooking->face?->userable;
            if ($faceProfile instanceof Face) {
                $faceProfile->increment('rating_penalty', 1.0);
            }
        } catch (\Throwable $exception) {
            Log::warning('Failed to apply face rating penalty after cancellation', [
                'booking_id' => $cancelledBooking->id,
                'error' => $exception->getMessage(),
            ]);
        }

        return $cancelledBooking;
    }

    /**
     * Annule un booking pas encore payé dont une partie vient de supprimer son compte, et prévient
     * l'autre. Aucune pénalité, aucun délai. Un deal UGC réglé (payé puis accepté) continue : no-op.
     */
    public function cancelForDeletedAccount(Booking $booking, User $deleted): void
    {
        $cancelled = DB::transaction(function () use ($booking, $deleted): ?Booking {
            /** @var Booking $locked */
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);

            $unpaid = $locked->status === BookingStatus::Pending
                || ($locked->status === BookingStatus::Accepted && $locked->type_contenu !== 'UGC');

            if (! $unpaid) {
                return null;
            }

            $locked->update([
                'status' => $locked->face_id === $deleted->id
                    ? BookingStatus::CancelledByFace
                    : BookingStatus::CancelledByProducer,
                'cancellation_reason' => Booking::ACCOUNT_DELETED_REASON,
            ]);

            return $locked->fresh();
        });

        if ($cancelled === null) {
            return;
        }

        try {
            BookingCancelled::dispatch($cancelled);
        } catch (\Throwable $e) {
            Log::warning('BookingCancelled broadcast failed', [
                'booking_id' => $cancelled->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Report a Face no-show on a paid (or Face-confirmed) booking, from the day AFTER the
     * shoot day. The money stays in escrow for 72 h: the Face can contest, an admin decides;
     * uncontested, bookings:settle-disputes refunds the Producer (settleDispute).
     * No wallet credit / escrow flip / rating penalty at report time.
     *
     * @throws ValidationException
     */
    public function reportNoShow(Booking $booking, User $reporter): Booking
    {
        $reportedBooking = DB::transaction(function () use ($booking, $reporter): Booking {
            $lockedBooking = Booking::query()
                ->with(['face.userable'])
                ->lockForUpdate()
                ->findOrFail($booking->id);

            if (! in_array($lockedBooking->status, [BookingStatus::Paid, BookingStatus::ConfirmedByFace], true)
                || $lockedBooking->type_contenu === 'UGC') {
                throw ValidationException::withMessages([
                    'status' => ['Le signalement d\'absence n\'est possible que sur un booking payé.'],
                ]);
            }

            if ($reporter->id !== $lockedBooking->producer_id) {
                throw ValidationException::withMessages([
                    'reporter' => ['Seul le producteur peut signaler une absence.'],
                ]);
            }

            // Pas d'heure de tournage : absence signalable à partir du lendemain du jour de tournage.
            if ($lockedBooking->date_debut === null
                || now()->lt($lockedBooking->date_debut->copy()->startOfDay()->addDay())) {
                throw ValidationException::withMessages([
                    'date_debut' => ['Le signalement d\'absence est possible à partir du lendemain du tournage.'],
                ]);
            }

            $escrow = EscrowTransaction::query()
                ->where('booking_id', $lockedBooking->id)
                ->lockForUpdate()
                ->first();

            if ($escrow === null || $escrow->status !== EscrowStatus::Locked->value) {
                throw ValidationException::withMessages([
                    'status' => ['Ce booking n\'a pas de paiement en séquestre.'],
                ]);
            }

            $lockedBooking->update([
                'status' => BookingStatus::NoShow,
                'settlement_due_at' => now()->addHours(self::DISPUTE_WINDOW_HOURS),
            ]);

            return $lockedBooking->fresh();
        });

        // Dispatch event (non-fatal)
        try {
            BookingNoShowReported::dispatch($reportedBooking);
        } catch (\Throwable $e) {
            Log::warning('BookingNoShowReported broadcast failed', [
                'booking_id' => $reportedBooking->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $reportedBooking;
    }

    /**
     * The Face contests a no-show report / a late Producer cancellation within the 72 h
     * window. Freezes the automatic settlement: an admin decides (resolveDispute side).
     *
     * @throws ValidationException
     */
    public function contest(Booking $booking, User $face, string $message): Booking
    {
        $contested = DB::transaction(function () use ($booking, $face, $message): Booking {
            /** @var Booking $locked */
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);

            if ($face->id !== $locked->face_id) {
                throw ValidationException::withMessages([
                    'actor' => ['Seule la Face concernée peut contester.'],
                ]);
            }

            if (! $this->isPendingSettlementStatus($locked)) {
                throw ValidationException::withMessages([
                    'status' => ['Ce booking ne peut pas être contesté dans son état actuel.'],
                ]);
            }

            if ($locked->disputed_at !== null) {
                throw ValidationException::withMessages([
                    'status' => ['Ce booking est déjà contesté.'],
                ]);
            }

            $escrow = EscrowTransaction::query()
                ->where('booking_id', $locked->id)
                ->lockForUpdate()
                ->first();

            if ($escrow === null || $escrow->status !== EscrowStatus::Locked->value) {
                throw ValidationException::withMessages([
                    'status' => ['Ce booking n\'a pas de paiement en séquestre.'],
                ]);
            }

            if (now()->gte($locked->settlement_due_at)) {
                throw ValidationException::withMessages([
                    'settlement_due_at' => ['Le délai de contestation de 72 h est dépassé.'],
                ]);
            }

            $locked->update([
                'disputed_at' => now(),
                'dispute_message' => trim($message),
            ]);

            return $locked->fresh();
        });

        Log::info('BookingService::contest — booking contested by Face', [
            'booking_id' => $contested->id,
            'face_id' => $contested->face_id,
            'status' => $contested->status->value,
        ]);

        try {
            Notification::create([
                'user_id' => $contested->producer_id,
                'type' => 'booking_dispute_opened',
                'data' => [
                    'message' => 'La Face conteste votre signalement ou votre annulation. Un administrateur va trancher.',
                    'booking_id' => $contested->id,
                    'url' => "/producer/bookings/{$contested->uuid}",
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('BookingDisputeOpened notification failed', [
                'booking_id' => $contested->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $contested;
    }

    /**
     * Settle a pending-settlement booking (no-show / late Producer cancellation).
     * - `$admin === null` : automatic settlement after the 72 h window, favor_producer only,
     *   silent no-op (returns null) if the booking is no longer eligible (idempotent).
     * - `$admin !== null` : admin decision on a CONTESTED booking, 422 if not eligible.
     *
     * Money (single transaction, booking row then escrow row):
     * - favor_producer / no-show : escrow refunded, 100 % montant_total_producteur credited,
     *   rating penalty on the Face (after commit).
     * - favor_producer / late cancel : EscrowService::refund (90 %).
     * - favor_face / no-show : booking Completed + escrow released (Face paid).
     * - favor_face / late cancel : status unchanged + escrow released (Face paid).
     *
     * @return Booking|null the settled booking, null on automatic no-op
     *
     * @throws ValidationException
     */
    public function settleDispute(
        Booking $booking,
        DisputeResolutionOutcome $outcome,
        ?Admin $admin = null,
        ?string $notes = null,
    ): ?Booking {
        $automatic = $admin === null;

        if ($automatic && $outcome !== DisputeResolutionOutcome::FavorProducer) {
            throw new \InvalidArgumentException('Automatic settlement can only favor the Producer.');
        }

        $creditedAmount = 0;
        $wasNoShow = false;

        $settled = DB::transaction(function () use ($booking, $outcome, $admin, $notes, $automatic, &$creditedAmount, &$wasNoShow): ?Booking {
            /** @var Booking|null $locked */
            $locked = Booking::query()->with('face.userable')->lockForUpdate()->find($booking->id);

            $eligible = $locked !== null
                && $this->isPendingSettlementStatus($locked)
                && ($automatic
                    ? $locked->disputed_at === null && $locked->settlement_due_at->lte(now())
                    : $locked->disputed_at !== null);

            $escrow = $eligible
                ? EscrowTransaction::query()->where('booking_id', $locked->id)->lockForUpdate()->first()
                : null;

            if (! $eligible || $escrow === null || $escrow->status !== EscrowStatus::Locked->value) {
                if ($automatic) {
                    return null;
                }

                throw ValidationException::withMessages([
                    'booking' => ['Ce booking n\'est pas un litige en cours de résolution.'],
                ]);
            }

            $wasNoShow = $locked->status === BookingStatus::NoShow;

            $auditMetadata = array_filter([
                'outcome' => $outcome->value,
                'admin_id' => $admin?->id,
                'admin_notes' => $notes,
                'automatic' => $automatic,
            ], static fn (mixed $value): bool => $value !== null);

            $update = [
                'dispute_resolved_at' => now(),
                'dispute_outcome' => $outcome->value,
                'dispute_resolved_by' => $admin?->id,
                'dispute_admin_notes' => $notes,
            ];

            if ($outcome === DisputeResolutionOutcome::FavorProducer) {
                if ($wasNoShow) {
                    $this->escrowService->markRefundedForNoShow($locked);
                    $creditedAmount = (int) $locked->montant_total_producteur;

                    $this->walletService->credit(
                        $locked->producer_id,
                        $creditedAmount,
                        $locked,
                        'Booking : remboursement absence Face (100%)',
                    );

                    $this->recordFinancialEvent(
                        FinancialEventType::Refund,
                        $locked,
                        $creditedAmount,
                        [
                            'status' => 'completed',
                            'metadata' => array_merge(['reason' => 'no_show', 'refund_percentage' => 100], $auditMetadata),
                        ],
                    );
                } else {
                    $creditedAmount = (int) round($locked->montant_total_producteur * 0.90);
                    $this->escrowService->refund($locked, $this->walletService, $auditMetadata);
                }
            } else {
                $creditedAmount = (int) $locked->montant_face_recoit;

                if ($wasNoShow) {
                    $update['status'] = BookingStatus::Completed;
                }

                $locked->update($update);
                $this->escrowService->release($locked->fresh(), $this->walletService);

                return $locked->fresh();
            }

            $locked->update($update);

            return $locked->fresh();
        });

        if ($settled === null) {
            return null;
        }

        if ($outcome === DisputeResolutionOutcome::FavorProducer && $wasNoShow) {
            try {
                $settled->loadMissing('face.userable');
                $faceProfile = $settled->face?->userable;
                if ($faceProfile instanceof Face) {
                    $faceProfile->increment('rating_penalty', 1.0);
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to apply face rating penalty after no-show settlement', [
                    'booking_id' => $settled->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($outcome === DisputeResolutionOutcome::FavorFace && $wasNoShow) {
            try {
                BookingCompleted::dispatch($settled);
            } catch (\Throwable $e) {
                Log::warning('BookingCompleted dispatch failed after dispute settlement', [
                    'booking_id' => $settled->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        try {
            BookingDisputeSettled::dispatch($settled, $outcome, $creditedAmount);
        } catch (\Throwable $e) {
            Log::warning('BookingDisputeSettled dispatch failed', [
                'booking_id' => $settled->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $settled;
    }

    /**
     * Initiate a hosted checkout payment for an accepted booking.
     * Returns the booking and the FedaPay checkout URL.
     *
     * @return array{booking: Booking, checkout_url: string}
     *
     * @throws ValidationException
     */
    public function initiatePayment(Booking $booking): array
    {
        $lock = Cache::lock("booking_payment_{$booking->id}", 30);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'status' => ['Un paiement est deja en cours pour ce booking.'],
            ]);
        }

        $initiationKey = null;
        $remotePaymentCreated = false;

        try {
            $prepared = DB::transaction(function () use ($booking): array {
                /** @var Booking $lockedBooking */
                $lockedBooking = Booking::query()->lockForUpdate()->findOrFail($booking->id);

                if ($lockedBooking->status !== BookingStatus::Accepted) {
                    throw ValidationException::withMessages([
                        'status' => ['Ce booking ne peut pas être payé dans son état actuel.'],
                    ]);
                }

                $this->ensureBookingPaymentIsSupported($lockedBooking);
                $this->ensurePaymentWindowIsOpen($lockedBooking);
                $this->ensureNoDeletedParty($lockedBooking);

                if ($lockedBooking->fedapay_transaction_id !== null) {
                    return [
                        'booking' => $lockedBooking->fresh(['producer']),
                        'existing_transaction_id' => (int) $lockedBooking->fedapay_transaction_id,
                        'idempotency_key' => null,
                    ];
                }

                $idempotencyKey = $lockedBooking->payment_initiation_key ?: Str::uuid()->toString();
                $lockedBooking->update(['payment_initiation_key' => $idempotencyKey]);

                return [
                    'booking' => $lockedBooking->fresh(['producer']),
                    'existing_transaction_id' => null,
                    'idempotency_key' => $idempotencyKey,
                ];
            });

            if ($prepared['existing_transaction_id'] !== null) {
                $existing = $this->fedapayService->retrieveTransaction($prepared['existing_transaction_id']);
                if (! in_array($existing->status, FedapayService::TERMINAL_FAILED_STATUSES, true)) {
                    /** @var object{url:string} $tokenObj */
                    $tokenObj = $existing->generateToken();

                    return [
                        'booking' => Booking::query()->findOrFail($booking->id),
                        'checkout_url' => $tokenObj->url,
                    ];
                }

                $prepared = DB::transaction(function () use ($booking, $prepared): array {
                    /** @var Booking $lockedBooking */
                    $lockedBooking = Booking::query()->lockForUpdate()->findOrFail($booking->id);

                    if ($lockedBooking->status !== BookingStatus::Accepted) {
                        throw ValidationException::withMessages([
                            'status' => ['Ce booking ne peut pas être payé dans son état actuel.'],
                        ]);
                    }

                    if ((int) $lockedBooking->fedapay_transaction_id === $prepared['existing_transaction_id']) {
                        $lockedBooking->update([
                            'fedapay_transaction_id' => null,
                            'payment_mode' => null,
                        ]);
                    }

                    $idempotencyKey = Str::uuid()->toString();
                    $lockedBooking->update(['payment_initiation_key' => $idempotencyKey]);

                    return [
                        'booking' => $lockedBooking->fresh(['producer']),
                        'existing_transaction_id' => null,
                        'idempotency_key' => $idempotencyKey,
                    ];
                });
            }

            $initiationKey = $prepared['idempotency_key'];
            $result = $this->fedapayService->initiatePayment($prepared['booking'], $initiationKey);
            $remotePaymentCreated = true;

            return DB::transaction(function () use ($booking, $result, $initiationKey): array {
                /** @var Booking $lockedBooking */
                $lockedBooking = Booking::query()->lockForUpdate()->findOrFail($booking->id);

                if ($lockedBooking->status !== BookingStatus::Accepted) {
                    throw ValidationException::withMessages([
                        'status' => ['Ce booking ne peut pas être payé dans son état actuel.'],
                    ]);
                }

                if ($lockedBooking->fedapay_transaction_id !== null) {
                    return [
                        'booking' => $lockedBooking->fresh(),
                        'checkout_url' => $result['checkout_url'],
                    ];
                }

                $lockedBooking->update([
                    'fedapay_transaction_id' => $result['fedapay_transaction_id'],
                    'payment_initiation_key' => null,
                ]);

                $this->recordFinancialEvent(
                    FinancialEventType::PaymentInitiated,
                    $lockedBooking,
                    $lockedBooking->montant_total_producteur,
                    ['idempotency_key' => $initiationKey]
                );

                return [
                    'booking' => $lockedBooking->fresh(),
                    'checkout_url' => $result['checkout_url'],
                ];
            });
        } catch (\Throwable $exception) {
            if ($initiationKey !== null && ! $remotePaymentCreated) {
                DB::transaction(function () use ($booking, $initiationKey): void {
                    /** @var Booking $lockedBooking */
                    $lockedBooking = Booking::query()->lockForUpdate()->findOrFail($booking->id);

                    if ($lockedBooking->payment_initiation_key === $initiationKey && $lockedBooking->fedapay_transaction_id === null) {
                        $lockedBooking->update(['payment_initiation_key' => null]);
                    }
                });
            }

            throw $exception;
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Mark a booking as paid after successful Fedapay webhook.
     * Idempotent: skips if booking is already paid.
     *
     * @throws ValidationException
     */
    public function markAsPaid(Booking $booking, string $fedapayRef): Booking
    {
        // Defense-in-depth (resolves deferred-work.md:572): UGC bookings never go
        // through the cash escrow settlement. Even if a UGC fedapay_transaction_id
        // reached this path, it is a no-op here — UGC is settled by
        // UgcCommissionPaymentService (D-1.5.b).
        if ($booking->type_contenu === 'UGC') {
            return $booking;
        }

        $lateCredit = null;
        $lateMotif = WalletCreditMotif::BookingLatePaymentRefund;
        $expiredHere = false;

        $result = DB::transaction(function () use ($booking, $fedapayRef, &$lateCredit, &$lateMotif, &$expiredHere) {
            $booking = $booking->lockForUpdate()->find($booking->id);

            // Idempotent: already paid, skip
            if ($booking->status === BookingStatus::Paid) {
                return $booking;
            }

            // Compte du Producteur supprimé : rien ne s'ouvre, rien n'est crédité, l'admin rembourse.
            // Un booking déjà encaissé garde son propre chemin ci-dessous.
            if (! $this->hasExistingFinancialEvent($booking->id, FinancialEventType::PaymentConfirmed)
                && ! $booking->escrowTransaction()->exists()
                && User::isDeletedAccount($booking->producer_id, lock: true)) {
                $this->manualRefunds->record(
                    (string) $booking->fedapay_transaction_id,
                    (int) $booking->montant_total_producteur,
                    $fedapayRef,
                    [],
                    $booking->id,
                );

                if ($booking->status === BookingStatus::Accepted) {
                    $booking->update([
                        'status' => BookingStatus::CancelledByProducer,
                        'cancellation_reason' => Booking::ACCOUNT_DELETED_REASON,
                    ]);
                }

                return $booking->fresh();
            }

            // Compte de la Face supprimé : le booking s'annule, le paiement revient au Producteur plus bas.
            if ($booking->status === BookingStatus::Accepted && User::isDeletedAccount($booking->face_id)) {
                $booking->update([
                    'status' => BookingStatus::CancelledByFace,
                    'cancellation_reason' => Booking::ACCOUNT_DELETED_REASON,
                ]);
            }

            // Lot B11 : paiement approuvé après l'expiration (checkout ouvert avant les 24 h,
            // validé après). L'encaissement est enregistré et intégralement crédité au wallet
            // du Producteur ; le booking reste expiré, aucun escrow. Idempotent par l'événement
            // PaymentConfirmed (un second webhook ne recrédite pas).
            // Déterministe : une approbation traitée à partir de l'échéance (accepted_at + 24 h)
            // sur un booking encore Accepted (cron pas passé) l'expire d'abord, comme le cron,
            // puis suit le même chemin de crédit tardif — que le cron soit passé avant ou non.
            if ($booking->status === BookingStatus::Accepted
                && ! $this->hasExistingFinancialEvent($booking->id, FinancialEventType::PaymentConfirmed)) {
                $deadline = $booking->paymentDeadline();

                if ($deadline !== null && now()->greaterThanOrEqualTo($deadline)) {
                    $booking->update(['status' => BookingStatus::Expired]);
                    $booking = $booking->fresh();
                    $expiredHere = true;
                }
            }

            if ($booking->status === BookingStatus::Expired) {
                if ($this->hasExistingFinancialEvent($booking->id, FinancialEventType::PaymentConfirmed)) {
                    return $booking;
                }

                $lateCredit = $this->creditLatePayment($booking, $fedapayRef, 'expiry');

                return $booking->fresh();
            }

            // Lot B11b : paiement approuvé après l'annulation (Face ou Producteur) pendant que le
            // checkout était ouvert (ex. délai de confirmation mobile money). Même crédit wallet
            // intégral que l'expiré, statut inchangé, aucun escrow. Uniquement si le booking n'a
            // JAMAIS été payé : un booking payé puis annulé a déjà son propre remboursement
            // (escrow) et un PaymentConfirmed — on ne recrédite pas (idempotent).
            if (in_array($booking->status, [BookingStatus::CancelledByFace, BookingStatus::CancelledByProducer], true)) {
                if ($this->hasExistingFinancialEvent($booking->id, FinancialEventType::PaymentConfirmed)
                    || $booking->escrowTransaction()->exists()) {
                    return $booking;
                }

                $lateCredit = $this->creditLatePayment($booking, $fedapayRef, 'cancellation');
                $lateMotif = WalletCreditMotif::BookingLatePaymentAfterCancellation;

                return $booking->fresh();
            }

            // Guard: prevent duplicate PaymentConfirmed FinancialEvent. Avant le statut : `transferred` arrive
            // après `approved`, quand le booking a pu avancer, et ne doit ni régler ni alerter.
            if ($this->hasExistingFinancialEvent($booking->id, FinancialEventType::PaymentConfirmed)) {
                return $booking;
            }

            if ($booking->status !== BookingStatus::Accepted) {
                throw ValidationException::withMessages([
                    'status' => ['Ce booking ne peut pas passer au statut payé.'],
                ]);
            }

            $booking->update(['status' => BookingStatus::Paid]);

            $freshBooking = $booking->fresh();
            $this->escrowService->lock($freshBooking);

            $this->recordFinancialEvent(
                FinancialEventType::PaymentConfirmed,
                $freshBooking,
                $freshBooking->montant_total_producteur,
                ['fedapay_ref' => $fedapayRef, 'status' => 'confirmed'],
            );

            BookingPaid::dispatch($freshBooking);

            return $freshBooking;
        });

        if ($expiredHere) {
            try {
                BookingExpired::dispatch($result->fresh(), true);
            } catch (\Throwable $e) {
                Log::warning('BookingExpired broadcast failed', [
                    'booking_id' => $result->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($lateCredit !== null) {
            $this->notifyLatePaymentCredit($result, $lateCredit, $lateMotif);
        }

        return $result;
    }

    /**
     * Crédit wallet d'un paiement arrivé sur un booking expiré (lot B11) ou annulé jamais payé
     * (lot B11b) : `$cause` = 'expiry' | 'cancellation'. Sous le verrou du booking, dans la
     * transaction de markAsPaid. Retourne le montant crédité.
     */
    private function creditLatePayment(Booking $booking, string $fedapayRef, string $cause): int
    {
        $amount = (int) $booking->montant_total_producteur;

        $this->recordFinancialEvent(
            FinancialEventType::PaymentConfirmed,
            $booking,
            $amount,
            ['fedapay_ref' => $fedapayRef, 'status' => 'confirmed', 'metadata' => ["late_after_{$cause}" => true]],
        );

        $this->walletService->credit(
            (int) $booking->producer_id,
            $amount,
            $booking,
            ($cause === 'cancellation'
                ? WalletCreditMotif::BookingLatePaymentAfterCancellation
                : WalletCreditMotif::BookingLatePaymentRefund)->label(),
        );

        $this->recordFinancialEvent(
            FinancialEventType::Refund,
            $booking,
            $amount,
            ['fedapay_ref' => $fedapayRef, 'status' => 'refunded', 'metadata' => ['reason' => "late_payment_after_{$cause}", 'settlement' => 'wallet']],
        );

        Log::warning("Booking payment approved after {$cause} — credited to the Producer wallet", [
            'booking_id' => $booking->id,
            'fedapay_ref' => $fedapayRef,
            'amount' => $amount,
        ]);

        return $amount;
    }

    /**
     * Après commit : notification in-app et e-mail « wallet crédité » au Producteur. Non-fatal.
     */
    private function notifyLatePaymentCredit(Booking $booking, int $amount, WalletCreditMotif $motif): void
    {
        try {
            Notification::create([
                'user_id' => $booking->producer_id,
                'type' => 'booking_wallet_credited',
                'data' => [
                    'message' => $motif === WalletCreditMotif::BookingLatePaymentAfterCancellation
                        ? $motif->label()
                        : 'Votre paiement est arrivé après l\'expiration du booking : '
                            .\App\Support\Money::format($amount).' ont été crédités sur votre wallet.',
                    'booking_id' => $booking->id,
                    'url' => "/producer/bookings/{$booking->uuid}",
                ],
            ]);

            $producerUser = User::query()->find($booking->producer_id);
            $producer = $producerUser?->userable;
            $email = trim((string) $producerUser?->email);

            if ($producerUser !== null && $producer instanceof Producer && $email !== '') {
                Mail::to($email)->queue(new WalletCreditedMail(
                    producer: $producer,
                    amount: $amount,
                    motif: $motif,
                    newBalance: (int) $producerUser->balance,
                ));
            }
        } catch (\Throwable $e) {
            Log::warning('Late booking payment credit notification failed', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Record a failed payment attempt. Does NOT change booking status (stays accepted for retry).
     */
    public function markPaymentFailed(Booking $booking, string $fedapayRef, string $reason): void
    {
        DB::transaction(function () use ($booking, $fedapayRef, $reason) {
            $booking = $booking->lockForUpdate()->find($booking->id);

            // Guard: prevent duplicate PaymentFailed for same fedapay_ref
            if ($this->hasExistingFinancialEvent($booking->id, FinancialEventType::PaymentFailed, $fedapayRef)) {
                return;
            }

            $this->recordFinancialEvent(
                FinancialEventType::PaymentFailed,
                $booking,
                $booking->montant_total_producteur,
                ['fedapay_ref' => $fedapayRef, 'status' => 'failed', 'metadata' => ['reason' => $reason]],
            );
        });
    }

    /**
     * Check Fedapay transaction status and process payment if approved.
     * Fallback for when webhook delivery is unreliable (sandbox / network issues).
     */
    public function checkAndProcessPayment(Booking $booking): Booking
    {
        // Already processed — return as-is. Un booking expiré ou annulé reste réconciliable : un
        // paiement approuvé tardivement est crédité au wallet (même chemin que le webhook, idempotent).
        if (! in_array($booking->status, [
            BookingStatus::Accepted,
            BookingStatus::Expired,
            BookingStatus::CancelledByFace,
            BookingStatus::CancelledByProducer,
        ], true)) {
            return $booking;
        }

        if (! $booking->fedapay_transaction_id) {
            return $booking;
        }

        // Annulé après un vrai paiement : déjà réglé (remboursement escrow), rien à réconcilier.
        if (in_array($booking->status, [BookingStatus::CancelledByFace, BookingStatus::CancelledByProducer], true)
            && $this->hasExistingFinancialEvent($booking->id, FinancialEventType::PaymentConfirmed)) {
            return $booking;
        }

        $transaction = FedapayPollCache::remember(
            (int) $booking->fedapay_transaction_id,
            fn () => $this->fedapayService->retrieveTransaction($booking->fedapay_transaction_id),
        );

        if (FedapayService::isPaid((string) $transaction->status)) {
            return $this->markAsPaid($booking, $transaction->reference ?? 'fedapay_poll');
        }

        return $booking;
    }

    /**
     * Confirm a booking (double-confirmation logic).
     * - First confirmation: transitions to confirmed_by_face or confirmed_by_producer
     * - Second confirmation: transitions to completed, releases escrow, credits wallet
     *
     * @throws ValidationException
     */
    public function confirm(Booking $booking, User $confirmer): Booking
    {
        return DB::transaction(function () use ($booking, $confirmer) {
            $booking = $booking->lockForUpdate()->find($booking->id);

            if ($booking->date_debut?->isFuture() ?? false) {
                throw ValidationException::withMessages([
                    'date_debut' => ['La confirmation n\'est possible qu\'à partir du jour du tournage.'],
                ]);
            }

            $isFace = ($confirmer->id === $booking->face_id);
            $isProducer = ($confirmer->id === $booking->producer_id);

            $allowedStatuses = [
                BookingStatus::Paid,
                BookingStatus::ConfirmedByFace,
                BookingStatus::ConfirmedByProducer,
            ];

            if (! in_array($booking->status, $allowedStatuses, true)) {
                throw ValidationException::withMessages([
                    'status' => ['Ce booking ne peut pas être confirmé dans son état actuel.'],
                ]);
            }

            $alreadyConfirmedByFace = $booking->status === BookingStatus::ConfirmedByFace;
            $alreadyConfirmedByProducer = $booking->status === BookingStatus::ConfirmedByProducer;

            // Guard: same party already confirmed — idempotent return
            if ($isFace && $alreadyConfirmedByFace) {
                return $booking;
            }
            if ($isProducer && $alreadyConfirmedByProducer) {
                return $booking;
            }

            // Second confirmation → complete
            if ($isFace && $alreadyConfirmedByProducer) {
                return $this->completeBooking($booking);
            }

            if ($isProducer && $alreadyConfirmedByFace) {
                return $this->completeBooking($booking);
            }

            // First confirmation
            $newStatus = $isFace
                ? BookingStatus::ConfirmedByFace
                : BookingStatus::ConfirmedByProducer;

            $booking->update($isFace
                ? ['status' => $newStatus, 'face_confirmed_at' => now()]
                : ['status' => $newStatus]);

            BookingPartiallyConfirmed::dispatch($booking->fresh(), $confirmer);

            return $booking->fresh();
        });
    }

    /**
     * Auto-complete a booking (72h timeout without mutual confirmation).
     * Same financial outcome as mutual confirmation but system-initiated.
     */
    public function autoComplete(Booking $booking): void
    {
        DB::transaction(function () use ($booking) {
            $booking = $booking->lockForUpdate()->find($booking->id);

            // Re-fetch under row lock so the command stays idempotent under concurrent runs.
            if ($booking->status === BookingStatus::Completed) {
                return;
            }

            $isSilentPaid = $booking->status === BookingStatus::Paid
                && $this->isEligibleForSilentAutoComplete($booking);

            if (! $isSilentPaid && ! in_array($booking->status, [
                BookingStatus::ConfirmedByFace,
                BookingStatus::ConfirmedByProducer,
            ], true)) {
                return;
            }

            // Confirmée par la Face seule : le Producteur garde son délai pour signaler une absence
            // (jamais payée avant date_fin + 72 h, confirmation + 72 h, ni l'échéance du rappel).
            if ($booking->status === BookingStatus::ConfirmedByFace) {
                // Legacy (jamais relancé, fin > 30 j avant la confirmation de la Face) : jamais payé
                // automatiquement, il attend la confirmation du Producteur ou un signalement.
                if ($booking->face_confirmed_at !== null
                    && $booking->isLegacyForAutoPayment($booking->face_confirmed_at)) {
                    return;
                }

                $dueAt = $booking->faceConfirmedAutoCompleteDueAt();

                if ($dueAt === null || now()->lt($dueAt)) {
                    return;
                }
            }

            $this->completeBooking($booking);
        });
    }

    /**
     * Booking payé dont personne n'a confirmé ni signalé : complété automatiquement
     * 7 jours après la fin du jour de tournage, uniquement après la relance, jamais pour
     * un booking « legacy » (date_fin de plus de 30 jours) ni en cours de règlement.
     * Appelé sous verrou de ligne par autoComplete.
     */
    private function isEligibleForSilentAutoComplete(Booking $booking): bool
    {
        $dueAt = $booking->silentAutoCompleteDueAt();

        if ($booking->type_contenu === 'UGC'
            || $dueAt === null
            || $booking->settlement_due_at !== null) {
            return false;
        }

        // La relance (déjà exigée ci-dessus) tient lieu d'avertissement : l'âge ne compte plus.
        return now()->gte($dueAt);
    }

    private function isShootDayReached(Booking $booking): bool
    {
        return $booking->date_debut !== null
            && now()->gte($booking->date_debut->copy()->startOfDay());
    }

    /**
     * Statut « règlement en attente » (hors contrôle d'escrow) : absence / annulation tardive
     * avec fenêtre ouverte et non encore tranchée.
     */
    private function isPendingSettlementStatus(Booking $booking): bool
    {
        return in_array($booking->status, [BookingStatus::NoShow, BookingStatus::CancelledByProducer], true)
            && $booking->settlement_due_at !== null
            && $booking->dispute_resolved_at === null;
    }

    /**
     * Expire an unpaid accepted booking after timeout.
     */
    public function expire(Booking $booking): void
    {
        $expired = false;

        DB::transaction(function () use ($booking, &$expired) {
            $booking = $booking->lockForUpdate()->find($booking->id);

            // Idempotent: only accepted bookings can be expired.
            if ($booking->status !== BookingStatus::Accepted) {
                return;
            }

            $booking->update(['status' => BookingStatus::Expired]);
            $expired = true;
        });

        // Dispatch after the transaction commits. A broadcast failure is
        // non-fatal: the booking status is already persisted in DB.
        if ($expired) {
            try {
                BookingExpired::dispatch($booking->fresh());
            } catch (\Throwable $e) {
                Log::warning('BookingExpired broadcast failed', [
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Expire an unanswered pending cash booking once the Face response deadline has passed
     * (lot B10 : création + 72 h, ou 08 h le jour du tournage si cette heure arrive plus tôt).
     */
    public function expireUnaccepted(Booking $booking): void
    {
        $expired = false;

        DB::transaction(function () use ($booking, &$expired): void {
            $booking = Booking::query()->lockForUpdate()->find($booking->id);

            if ($booking === null) {
                return;
            }

            if ($booking->status !== BookingStatus::Pending) {
                return;
            }

            // Dotation UGC : pas d'échéance de réponse ici (fenêtre de commission dédiée,
            // expireUnpaidUgc) — null = jamais expirée par ce chemin.
            $deadline = $booking->faceResponseDeadline();

            if ($deadline === null || now()->lt($deadline)) {
                return;
            }

            $booking->update([
                'status' => BookingStatus::Expired,
                'accepted_at' => null,
            ]);
            $expired = true;
        });

        if ($expired) {
            try {
                BookingExpired::dispatch($booking->fresh());
            } catch (\Throwable $e) {
                Log::warning('BookingExpired broadcast failed', [
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Expire une demande UGC dont la commission n'a pas été réglée 48 h après sa création
     * (lot B10). Aucun argent n'est engagé à ce stade ; un paiement approuvé plus tard est
     * crédité au wallet du Producteur (UgcCommissionPaymentService::markBookingCommissionPaid).
     *
     * @return bool true si la demande vient d'expirer
     */
    public function expireUnpaidUgc(Booking $booking): bool
    {
        $expired = DB::transaction(function () use ($booking): bool {
            /** @var Booking|null $locked */
            $locked = Booking::query()->lockForUpdate()->find($booking->id);

            if ($locked === null
                || $locked->type_contenu !== 'UGC'
                || $locked->status !== BookingStatus::Pending
                || $locked->commission_paid_at !== null) {
                return false;
            }

            $deadline = $locked->ugcCommissionPaymentDeadline();

            if ($deadline === null || now()->lt($deadline)) {
                return false;
            }

            $locked->update(['status' => BookingStatus::Expired]);

            return true;
        });

        if ($expired) {
            try {
                BookingExpired::dispatch($booking->fresh());
            } catch (\Throwable $e) {
                Log::warning('BookingExpired broadcast failed', [
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $expired;
    }

    /**
     * Complete a booking: update status, release escrow, credit wallet, dispatch event.
     * MUST be called inside an existing DB::transaction().
     *
     * Cash dual-confirm path only. A UGC booking can never reach this method — `confirm`
     * requires Paid/ConfirmedBy*, whereas UGC bookings are CommissionPaid/Accepted/Completed
     * and never Paid (D-RH3.b). UGC bookings are closed by completeUgcBooking instead (RH.3),
     * called inline from UgcDeliverableService::validate. No dead guard added here (parity with
     * the structural reasoning behind the markAsPaid UGC no-op).
     */
    private function completeBooking(Booking $booking): Booking
    {
        $booking->update(['status' => BookingStatus::Completed]);
        $fresh = $booking->fresh();
        $this->escrowService->release($fresh, $this->walletService);
        BookingCompleted::dispatch($fresh);

        return $fresh;
    }

    /**
     * Complete a UGC booking once its delivery tunnel reaches `completed` (RH.3) —
     * called inline from UgcDeliverableService::validate when the Producer validates
     * the Avis. Calque of completeBooking, but UGC-specific: it acquires its OWN
     * booking lock (the caller locks the deliverable + shipment, not the booking)
     * and guards the UGC lifecycle. Hybrid → release the escrow (net Face) to the
     * Face wallet; product-only → no escrow → release() is a no-op. Idempotent.
     * MUST be called inside an existing DB::transaction().
     */
    public function completeUgcBooking(Booking $booking): Booking
    {
        /** @var Booking $locked */
        $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);

        // Idempotent: already completed → no double release / event / credit.
        if ($locked->status === BookingStatus::Completed) {
            return $locked;
        }

        // Defense-in-depth (D-RH3.d): only an Accepted UGC booking settles here.
        // The tunnel runs while Accepted (UgcDeliverableService::guardBooking);
        // a deal cancelled in the race window is left untouched.
        if ($locked->type_contenu !== 'UGC' || $locked->status !== BookingStatus::Accepted) {
            return $locked;
        }

        $locked->update(['status' => BookingStatus::Completed]);
        $fresh = $locked->fresh();

        // Hybrid: escrow Locked → Released + credit Face montant_face_recoit + EscrowRelease event.
        // Product-only: no escrow row → release() returns early (no-op).
        $this->escrowService->release($fresh, $this->walletService);

        BookingCompleted::dispatch($fresh);

        return $fresh;
    }

    /**
     * Calculate the base tariff: always tarif_journalier / 8 × duree_heures.
     * Mirrors the frontend preview formula exactly.
     */
    private function calculateTarifBase(Face $face, int $dureeHeures): int
    {
        if ($face->tarif_journalier !== null) {
            return (int) round(($face->tarif_journalier / 8) * $dureeHeures);
        }

        return 0;
    }

    /** @throws ValidationException */
    private function ensureNoDeletedParty(Booking $booking): void
    {
        if ($booking->hasDeletedParty()) {
            throw ValidationException::withMessages([
                'status' => ["L'autre personne a supprimé son compte\u{00A0}: ce booking ne peut plus être accepté ni payé."],
            ]);
        }
    }

    /**
     * Lot B11 : plus aucun paiement (ni réutilisation d'un checkout existant) à partir de
     * accepted_at + 24 h, même si le cron d'expiration n'est pas encore passé.
     */
    private function ensurePaymentWindowIsOpen(Booking $booking): void
    {
        if ($booking->isPaymentWindowOpen()) {
            return;
        }

        throw ValidationException::withMessages([
            'status' => ['Le délai de paiement de 24 h est dépassé.'],
        ]);
    }

    private function ensureBookingPaymentIsSupported(Booking $booking): void
    {
        if ($booking->type_contenu !== 'UGC') {
            return;
        }

        throw ValidationException::withMessages([
            'type_contenu' => ['Le paiement des bookings UGC sera disponible dans une prochaine version.'],
        ]);
    }
}
