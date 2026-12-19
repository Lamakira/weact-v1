<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc\Concerns;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\PrestationLocation;
use App\Enums\UgcDisputeReason;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcNature;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\EscrowTransaction;
use App\Models\Face;
use App\Models\MissionPaymentCandidature;
use App\Models\Producer;
use App\Models\Shipment;
use App\Models\UgcDispute;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/**
 * Deals UGC reçus et litiges, dans les quatre formes de deal. Montants d'un deal payant :
 * rémunération 40 000, payé 44 000 (+ 10 %), séquestre 36 000 (palier Face 10 %).
 * Booking produit seul : commission de 3 000 (5 % de 60 000), seul montant payé.
 *
 * Rappel des identifiants : bookings.face_id / producer_id = users.id ;
 * candidatures.face_id = faces.id ; missions.producer_id = producers.id.
 */
trait BuildsUgcDisputes
{
    protected Producer $producer;

    protected User $producerUser;

    protected Face $face;

    protected User $faceUser;

    /**
     * Les deux parties des deals construits ensuite (à appeler dans setUp).
     */
    protected function setUpDisputeParties(): void
    {
        $this->producer = Producer::factory()->agency()->create(['agency_name' => 'Nala Cosmétiques']);
        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $this->producer->id,
            'balance' => 0,
        ]);
        $this->face = Face::factory()->create(['prenom' => 'Aïcha', 'nom' => 'Dossou']);
        $this->faceUser = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $this->face->id,
            'balance' => 0,
        ]);
    }

    /** Parties sans nom affichable : les textes doivent les appeler par leur rôle. */
    protected function eraseDisputePartyNames(): void
    {
        $this->producer->update(['agency_name' => '', 'first_name' => '', 'last_name' => '']);
        $this->face->update(['prenom' => '', 'nom' => '', 'username' => '']);
    }

    /**
     * Les quatre formes de deal, à passer à makeReceivedDeal().
     *
     * @return array<string, array{0: string}>
     */
    public static function ugcDealForms(): array
    {
        return [
            'booking produit seul' => ['product_booking'],
            'booking payant' => ['paid_booking'],
            'mission produit seul' => ['product_mission'],
            'mission payante' => ['paid_mission'],
        ];
    }

    /**
     * Deal dont la Face a confirmé la réception (par défaut la veille).
     *
     * @param  array<string, mixed>  $shipment  Colonnes de l'envoi à remplacer (recu_le, tunnel_status…)
     */
    protected function makeReceivedDeal(string $form, array $shipment = []): Booking|Candidature
    {
        $deal = match ($form) {
            'product_booking' => $this->makeUgcBookingDeal(paid: false),
            'paid_booking' => $this->makeUgcBookingDeal(paid: true),
            'product_mission' => $this->makeUgcMissionDeal(paid: false),
            'paid_mission' => $this->makeUgcMissionDeal(paid: true),
            default => throw new \InvalidArgumentException("Forme de deal inconnue : {$form}"),
        };

        $this->shipDeal($deal, $shipment);

        return $deal;
    }

    /**
     * Deal dont le produit est expédié depuis 8 jours et que la Face n'a pas confirmé : elle peut
     * signaler un produit non reçu.
     *
     * @param  array<string, mixed>  $shipment
     */
    protected function makeShippedDeal(string $form, array $shipment = []): Booking|Candidature
    {
        return $this->makeReceivedDeal($form, [
            'tunnel_status' => UgcTunnelStatus::Shipped,
            'shipped_at' => now()->subDays(8),
            'recu_le' => null,
            ...$shipment,
        ]);
    }

    /**
     * Litige enregistré directement en base, ouvert par défaut.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function makeDispute(
        Booking|Candidature $deal,
        UgcDisputeType $type = UgcDisputeType::ReceptionContested,
        array $attributes = [],
    ): UgcDispute {
        return $deal->ugcDisputes()->create([
            'type' => $type,
            'opened_by_user_id' => $type->openedBy() === 'producer' ? $this->producerUser->id : $this->faceUser->id,
            'reason' => match ($type) {
                UgcDisputeType::ReceptionContested => UgcDisputeReason::DifferentProduct,
                UgcDisputeType::ProductDamaged => UgcDisputeReason::DamagedProduct,
                UgcDisputeType::FalseVisitConfirmation => UgcDisputeReason::FaceDidNotCome,
                UgcDisputeType::PrestationNotProvided => UgcDisputeReason::ProducerUnreachable,
                default => null,
            },
            'message' => match ($type) {
                UgcDisputeType::ReceptionContested => 'Les photos montrent un tube en plastique d’une autre marque.',
                UgcDisputeType::ProductDamaged => 'Un des deux pots est arrivé fendu.',
                UgcDisputeType::FalseVisitConfirmation => 'Aucun rendez-vous à son nom le 26 décembre.',
                UgcDisputeType::PrestationNotProvided => 'Trois créneaux proposés depuis le 24 décembre, sans réponse.',
                default => 'Le transporteur ne répond plus depuis trois jours.',
            },
            'status' => UgcDisputeStatus::Open,
            'opened_at' => now(),
            ...$attributes,
        ]);
    }

    /** La Face signale un produit non reçu, par l'API. */
    protected function reportNotReceived(Booking|Candidature $deal, mixed $message, ?User $as = null): TestResponse
    {
        $segment = $deal instanceof Booking ? 'bookings' : 'candidatures';

        return $this->actingAs($as ?? $this->faceUser)
            ->postJson("/api/v1/face/{$segment}/{$deal->uuid}/disputes", ['message' => $message]);
    }

    /** La Face signale un produit abîmé ou différent, par l'API, avec `$photos` photos. */
    protected function reportDamagedProduct(
        Booking|Candidature $deal,
        mixed $reason = 'damaged_product',
        mixed $message = 'Un des deux pots est arrivé fendu.',
        int $photos = 1,
        ?User $as = null,
    ): TestResponse {
        $segment = $deal instanceof Booking ? 'bookings' : 'candidatures';
        $payload = array_filter(['reason' => $reason, 'message' => $message], fn (mixed $value): bool => $value !== null);
        if ($photos > 0) {
            $payload['damage_photos'] = array_map(
                fn (int $i): UploadedFile => UploadedFile::fake()->image("abime-{$i}.jpg", 800, 600),
                range(1, $photos),
            );
        }

        return $this->actingAs($as ?? $this->faceUser)
            ->post("/api/v1/face/{$segment}/{$deal->uuid}/disputes/damaged", $payload, ['Accept' => 'application/json']);
    }

    /**
     * Booking prestation payé et accepté (#319), en attente de passage : aucune donnée d'expédition.
     * Période de validité du 24 décembre 2026 au 5 janvier 2027 (heure du Bénin, UTC+1). Mêmes montants
     * qu'un booking produit : `prestation_only` (commission 3 000) ou `paid_prestation` (44 000 payés,
     * 36 000 de séquestre).
     *
     * @param  array<string, mixed>  $shipment  Colonnes de l'envoi à remplacer (recu_le, tunnel_status…)
     */
    protected function makePrestationDeal(string $form, array $shipment = []): Booking
    {
        $booking = match ($form) {
            'prestation_only' => $this->makeUgcBookingDeal(paid: false),
            'paid_prestation' => $this->makeUgcBookingDeal(paid: true),
            default => throw new \InvalidArgumentException("Forme de prestation inconnue : {$form}"),
        };
        $booking->update([
            'ugc_nature' => UgcNature::Prestation,
            'nom_produit' => 'Soin visage éclat 60 min',
            'prestation_description' => 'Nettoyage, gommage, masque et massage du visage.',
            'prestation_location' => PrestationLocation::OnSite,
            'prestation_address' => 'Rue 12.104, Haie Vive, Cotonou',
            'validity_starts_on' => '2026-12-24',
            'validity_ends_on' => '2027-01-05',
        ]);
        $booking->shipment()->create([
            'tunnel_status' => UgcTunnelStatus::AwaitingVisit,
            ...$shipment,
        ]);

        return $booking->refresh();
    }

    /**
     * Booking prestation dont la Face a confirmé son passage (par défaut le 26 décembre 2026 à 09:20 UTC).
     *
     * @param  array<string, mixed>  $shipment
     */
    protected function makeVisitedPrestation(string $form, array $shipment = []): Booking
    {
        return $this->makePrestationDeal($form, [
            'tunnel_status' => UgcTunnelStatus::Received,
            'recu_le' => '2026-12-26 09:20:00',
            ...$shipment,
        ]);
    }

    private function makeUgcBookingDeal(bool $paid): Booking
    {
        $booking = Booking::create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
            'status' => BookingStatus::Accepted,
            'accepted_at' => now()->subDays(8),
            'type_contenu' => 'UGC',
            'type_compensation' => $paid ? 'hybrid' : 'product',
            'nom_produit' => 'Coffret karité',
            'valeur_produit' => 60000,
            'nombre_videos' => 2,
            'montant_remuneration' => $paid ? 40000 : null,
            'commission_ugc' => $paid ? 8000 : 3000,
            'commission_paid_at' => now()->subDays(9),
            'tarif_base' => 0,
            'montant_total_producteur' => $paid ? 44000 : 3000,
            'montant_face_recoit' => $paid ? 36000 : 0,
        ]);

        if ($paid) {
            EscrowTransaction::create([
                'booking_id' => $booking->id,
                'amount' => 36000,
                'status' => EscrowStatus::Locked->value,
                'locked_at' => now()->subDays(9),
            ]);
        }

        return $booking;
    }

    private function makeUgcMissionDeal(bool $paid): Candidature
    {
        $mission = $this->producer->missions()->create([
            'titre' => 'Appel UGC : coffret karité',
            'description' => 'Montrez le coffret en situation.',
            'date_tournage' => now()->addMonth(),
            'profil_recherche' => 'Créatrices lifestyle',
            'budget' => 0,
            'date_limite_candidature' => now()->addWeeks(2),
            'nombre_faces_voulu' => 2,
            'type_mission' => 'ugc',
            'genre_voulu' => 'tous',
            'lieu' => 'Cotonou',
            'duree' => 'Livrables vidéo',
            'status' => MissionStatus::Published,
            'commission_paid_at' => $paid ? null : now()->subDays(12),
            'type_compensation' => $paid ? 'hybrid' : 'product',
            'nom_produit' => 'Coffret karité',
            'valeur_produit' => 60000,
            'nombre_videos' => 2,
            'montant_remuneration' => $paid ? 40000 : null,
            'commission_ugc' => $paid ? null : 3000,
        ]);

        $candidature = Candidature::create([
            'face_id' => $this->face->id,
            'mission_id' => $mission->id,
            'status' => CandidatureStatus::Confirmed,
            'accepted_at' => now()->subDays(9),
        ]);

        if ($paid) {
            MissionPaymentCandidature::create([
                'mission_payment_id' => null,
                'candidature_id' => $candidature->id,
                'face_id' => $this->face->id,
                'montant_face_recoit' => 36000,
                'escrow_status' => EscrowStatus::Locked,
                'locked_at' => now()->subDays(9),
                'fedapay_transaction_id' => '99'.$candidature->id,
            ]);
        }

        return $candidature;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function shipDeal(Booking|Candidature $deal, array $overrides): Shipment
    {
        return $deal->shipment()->create([
            'transporteur' => 'Gozem',
            'numero_suivi' => 'GZ-48213',
            'tunnel_status' => UgcTunnelStatus::Received,
            'shipped_at' => now()->subDays(7),
            'recu_le' => now()->subDay(),
            'destinataire_nom' => 'Aïcha Dossou',
            'destinataire_ville' => 'Cotonou',
            'destinataire_pays' => 'Bénin',
            ...$overrides,
        ]);
    }
}
