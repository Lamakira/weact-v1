<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcSuspensionAppealStatus;
use App\Enums\UgcSuspensionReason;
use App\Enums\UgcTunnelStatus;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\Face;
use App\Models\Mission;
use App\Models\Producer;
use App\Models\Shipment;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Services\Ugc\UgcDeliverableService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcShipments;
use Tests\TestCase;

/**
 * Litige UGC (#265) : état final d'envoi « Clos par litige ». Aucun parcours ne le pose encore ;
 * ces tests l'écrivent directement et vérifient ce que l'API et les commandes en font.
 *
 * `closeShipmentOnly` ne change QUE l'état de l'envoi (le deal garde son statut actif) : c'est le
 * cas le plus sévère, qui prouve que le filtre sur l'état de l'envoi suffit à lui seul.
 * `closeDeal` pose aussi le statut final du deal, comme le fera la décision de l'admin.
 */
class UgcClosedByDisputeTest extends TestCase
{
    use BuildsUgcShipments;
    use RefreshDatabase;

    private Producer $producer;

    private User $producerUser;

    private Face $face;

    private User $faceUser;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Storage::fake('local');
        $this->freezeTime();

        $this->producer = Producer::factory()->create();
        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $this->producer->id,
            'balance' => 0,
        ]);
        $this->face = Face::factory()->create(['prenom' => 'Aïcha', 'nom' => 'Bello']);
        $this->faceUser = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $this->face->id,
            'balance' => 0,
        ]);
    }

    // ===================================================================
    // Fixtures
    // ===================================================================

    private function ugcBooking(): Booking
    {
        return Booking::create([
            'face_id' => $this->faceUser->id,          // users.id
            'producer_id' => $this->producerUser->id,  // users.id
            'status' => BookingStatus::Accepted,
            'accepted_at' => now()->subDays(20),
            'type_contenu' => 'UGC',
            'type_compensation' => 'hybrid',
            'nom_produit' => 'Coffret Nala',
            'valeur_produit' => 20000,
            'nombre_videos' => 2,
            'commission_ugc' => 2250,
            'commission_paid_at' => now()->subDays(21),
            'tarif_base' => 0,
            'montant_remuneration' => 15000,
            'montant_face_recoit' => 14250,
            'montant_total_producteur' => 16500,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function ugcMission(array $overrides = []): Mission
    {
        return $this->producer->missions()->create(array_merge([
            'titre' => 'Appel UGC : coffret Nala',
            'description' => 'Brief',
            'date_tournage' => now()->addMonth(),
            'profil_recherche' => 'Créatrices lifestyle',
            'budget' => 0,
            'date_limite_candidature' => now()->addWeeks(2),
            'nombre_faces_voulu' => 2,
            'type_mission' => 'ugc',
            'genre_voulu' => 'tous',
            'lieu' => 'Cotonou',
            'duree' => 'Livrables vidéo',
            'status' => MissionStatus::Closed,
            'commission_paid_at' => now()->subDays(21),
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret Nala',
            'valeur_produit' => 20000,
            'nombre_videos' => 2,
            'commission_ugc' => 2500,
        ], $overrides));
    }

    private function candidature(?Mission $mission = null): Candidature
    {
        return Candidature::create([
            'face_id' => $this->face->id,   // faces.id
            'mission_id' => ($mission ?? $this->ugcMission())->id,
            'status' => CandidatureStatus::Confirmed,
        ]);
    }

    private function owner(string $kind): Booking|Candidature
    {
        return $kind === 'booking' ? $this->ugcBooking() : $this->candidature();
    }

    private function ship(Booking|Candidature $owner, UgcTunnelStatus $status, ?int $receivedDaysAgo = 3): Shipment
    {
        $shipment = $this->makeShippedShipment($owner);
        $shipment->update([
            'tunnel_status' => $status,
            'shipped_at' => now()->subDays(19),
            'recu_le' => $receivedDaysAgo === null ? null : now()->subDays($receivedDaysAgo),
        ]);

        return $shipment;
    }

    private function deliverable(Booking|Candidature $owner, DeliverableKind $kind, DeliverableValidationStatus $status): Deliverable
    {
        return $owner->deliverables()->create([
            'kind' => $kind,
            'validation_status' => $status,
            'chrono_started_at' => now()->subDays(3),
            'deadline_at' => now()->addDays(4),
            'submitted_at' => now()->subDay(),
            'validated_at' => $status === DeliverableValidationStatus::Validated ? now()->subDay() : null,
            'video_path' => 'ugc/deliverables/seed.mp4',
            'duree_seconds' => 42,
        ]);
    }

    private function closeShipmentOnly(Booking|Candidature $owner): void
    {
        $owner->shipment()->firstOrFail()->update(['tunnel_status' => UgcTunnelStatus::ClosedByDispute]);
    }

    private function closeDeal(Booking|Candidature $owner): void
    {
        $this->closeShipmentOnly($owner);
        $owner->update([
            'status' => $owner instanceof Booking ? BookingStatus::CancelledByFace : CandidatureStatus::Cancelled,
        ]);
    }

    /** @return array<string, array{string}> */
    public static function dealKinds(): array
    {
        return ['booking' => ['booking'], 'candidature' => ['candidature']];
    }

    /** Deal dont l'Unboxing est validé et l'Avis en attente de validation par le Producteur. */
    private function dealWithAvisInReview(string $kind, ?Mission $mission = null): Booking|Candidature
    {
        $owner = $kind === 'booking' ? $this->ugcBooking() : $this->candidature($mission);
        $this->ship($owner, UgcTunnelStatus::AvisInReview);
        $this->deliverable($owner, DeliverableKind::Unboxing, DeliverableValidationStatus::Validated);
        $this->deliverable($owner, DeliverableKind::Avis, DeliverableValidationStatus::InReview);

        return $owner;
    }

    private function otherCandidatureWithAvisInReview(Mission $mission): Candidature
    {
        $face = Face::factory()->create();
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);
        $candidature = Candidature::create([
            'face_id' => $face->id,
            'mission_id' => $mission->id,
            'status' => CandidatureStatus::Confirmed,
        ]);
        $this->ship($candidature, UgcTunnelStatus::AvisInReview);
        $this->deliverable($candidature, DeliverableKind::Unboxing, DeliverableValidationStatus::Validated);
        $this->deliverable($candidature, DeliverableKind::Avis, DeliverableValidationStatus::InReview);

        return $candidature;
    }

    private function suspendFaceFor(Shipment $shipment): UgcSuspension
    {
        return UgcSuspension::create([
            'face_id' => $this->face->id,
            'shipment_id' => $shipment->id,
            'reason' => UgcSuspensionReason::UnboxingDeadlineMissed,
            'appeal_status' => UgcSuspensionAppealStatus::None,
            'suspended_at' => now()->subDay(),
        ]);
    }

    /** @return list<string> */
    private function todoTypes(string $role): array
    {
        $items = $this->actingAs($role === 'face' ? $this->faceUser : $this->producerUser)
            ->getJson("/api/v1/{$role}/dashboard/todo")
            ->assertOk()
            ->json('data');

        return array_column($items, 'type');
    }

    // ===================================================================
    // Affichage : libellé connu, aucune échéance
    // ===================================================================

    public function test_a_closed_booking_reads_clos_par_litige_for_both_parties_without_any_deadline(): void
    {
        $booking = $this->ugcBooking();
        $this->ship($booking, UgcTunnelStatus::AvisPending);
        // Réception et Unboxing validé : sans la règle, les deux échéances seraient renseignées.
        $this->deliverable($booking, DeliverableKind::Unboxing, DeliverableValidationStatus::Validated);
        $this->closeDeal($booking);

        foreach ([$this->faceUser, $this->producerUser] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/bookings/{$booking->uuid}")
                ->assertOk()
                ->assertJsonPath('data.shipment.tunnel_status', 'closed_by_dispute')
                ->assertJsonPath('data.shipment.tunnel_status_label', 'Clos par litige')
                ->assertJsonPath('data.shipment.transporteur', 'Gozem')
                ->assertJsonPath('data.shipment.unboxing_deadline_at', null)
                ->assertJsonPath('data.shipment.avis_deadline_at', null);

            $this->getJson('/api/v1/bookings')
                ->assertOk()
                ->assertJsonPath('data.0.shipment.tunnel_status_label', 'Clos par litige');
        }
    }

    public function test_a_closed_candidature_reads_clos_par_litige_for_both_parties_without_any_deadline(): void
    {
        $candidature = $this->candidature();
        $missionUuid = $candidature->mission->uuid;
        $this->ship($candidature, UgcTunnelStatus::AvisPending);
        $this->deliverable($candidature, DeliverableKind::Unboxing, DeliverableValidationStatus::Validated);
        $this->closeDeal($candidature);

        $screens = [
            'Mes candidatures' => [$this->faceUser, '/api/v1/face/candidatures', 'data.0.shipment'],
            'Mission, côté Face' => [$this->faceUser, "/api/v1/face/missions/{$missionUuid}", 'candidature.shipment'],
            'Mission, côté Producteur' => [$this->producerUser, "/api/v1/producer/missions/{$missionUuid}/candidatures", 'data.0.shipment'],
        ];

        foreach ($screens as [$user, $url, $path]) {
            $this->actingAs($user)->getJson($url)
                ->assertOk()
                ->assertJsonPath("{$path}.tunnel_status", 'closed_by_dispute')
                ->assertJsonPath("{$path}.tunnel_status_label", 'Clos par litige')
                ->assertJsonPath("{$path}.unboxing_deadline_at", null)
                ->assertJsonPath("{$path}.avis_deadline_at", null);
        }
    }

    // ===================================================================
    // Vidéo en attente de validation d'un deal clos : plus jamais proposée au Producteur
    // ===================================================================

    #[DataProvider('dealKinds')]
    public function test_the_validation_inbox_drops_the_video_of_a_closed_deal(string $kind): void
    {
        $owner = $this->dealWithAvisInReview($kind);
        $this->actingAs($this->producerUser)
            ->getJson('/api/v1/producer/deliverables')->assertOk()->assertJsonCount(1, 'data');

        $this->closeDeal($owner);

        $this->getJson('/api/v1/producer/deliverables')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_mission_inbox_drops_the_video_of_a_closed_candidature_and_keeps_the_others(): void
    {
        $mission = $this->ugcMission();
        $closed = $this->dealWithAvisInReview('candidature', $mission);
        $other = $this->otherCandidatureWithAvisInReview($mission);
        $url = "/api/v1/producer/deliverables?mission={$mission->uuid}";
        $this->actingAs($this->producerUser)->getJson($url)->assertOk()->assertJsonCount(2, 'data');

        $this->closeDeal($closed);

        $this->getJson($url)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $other->deliverables()->where('kind', DeliverableKind::Avis)->firstOrFail()->uuid);
    }

    #[DataProvider('dealKinds')]
    public function test_the_producer_video_counter_ignores_a_closed_deal(string $kind): void
    {
        $owner = $this->dealWithAvisInReview($kind);
        $this->actingAs($this->producerUser)
            ->getJson('/api/v1/me/action-counts')->assertOk()->assertJsonPath('data.livrables', 1);

        $this->closeDeal($owner);

        $this->getJson('/api/v1/me/action-counts')->assertOk()->assertJsonPath('data.livrables', 0);
    }

    #[DataProvider('dealKinds')]
    public function test_the_producer_dashboard_no_longer_asks_to_validate_a_closed_deal(string $kind): void
    {
        $owner = $this->dealWithAvisInReview($kind);
        $this->assertContains('ugc_deliverable_review', $this->todoTypes('producer'));

        $this->closeDeal($owner);

        $this->assertNotContains('ugc_deliverable_review', $this->todoTypes('producer'));
    }

    public function test_a_mission_whose_only_video_to_validate_is_on_a_closed_deal_leaves_the_to_process_list(): void
    {
        $candidature = $this->dealWithAvisInReview('candidature');
        $url = '/api/v1/producer/missions?status=to_process';
        $this->actingAs($this->producerUser)->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/me/action-counts')->assertJsonPath('data.missions', 1);

        $this->closeDeal($candidature);

        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/me/action-counts')->assertJsonPath('data.missions', 0);
    }

    public function test_the_mission_summary_stops_counting_the_video_to_review_of_a_closed_deal_but_keeps_validated_ones(): void
    {
        $candidature = $this->dealWithAvisInReview('candidature');
        $url = "/api/v1/producer/missions/{$candidature->mission->uuid}";
        $this->actingAs($this->producerUser)
            ->getJson($url)->assertOk()
            ->assertJsonPath('data.summary.ugc_deliverables.to_review', 1)
            ->assertJsonPath('data.summary.ugc_deliverables.validated', 1);

        $this->closeDeal($candidature);

        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.summary.ugc_deliverables.to_review', 0)
            ->assertJsonPath('data.summary.ugc_deliverables.validated', 1);
    }

    // ===================================================================
    // Filtres serveur sur l'état de l'envoi : un deal clos n'attend plus rien
    // ===================================================================

    /** @return array<string, array{string, UgcTunnelStatus, int|null, string}> */
    public static function activeFaceStates(): array
    {
        $cases = [];
        foreach (['booking', 'candidature'] as $kind) {
            $cases["{$kind}, colis à recevoir"] = [$kind, UgcTunnelStatus::Shipped, null, 'ugc_receipt'];
            $cases["{$kind}, Unboxing à envoyer"] = [$kind, UgcTunnelStatus::Received, 3, 'ugc_deliverable'];
            $cases["{$kind}, Avis à envoyer"] = [$kind, UgcTunnelStatus::AvisPending, 3, 'ugc_deliverable'];
        }

        return $cases;
    }

    #[DataProvider('activeFaceStates')]
    public function test_the_face_dashboard_asks_nothing_for_a_closed_deal(string $kind, UgcTunnelStatus $from, ?int $receivedDaysAgo, string $type): void
    {
        $owner = $this->owner($kind);
        $this->ship($owner, $from, $receivedDaysAgo);
        if ($from === UgcTunnelStatus::AvisPending) {
            $this->deliverable($owner, DeliverableKind::Unboxing, DeliverableValidationStatus::Validated);
        }
        $this->assertContains($type, $this->todoTypes('face'));

        $this->closeShipmentOnly($owner);

        $this->assertSame([], array_values(array_filter(
            $this->todoTypes('face'),
            fn (string $t): bool => str_starts_with($t, 'ugc_'),
        )));
    }

    /** @return array<string, array{UgcTunnelStatus, int|null, string}> */
    public static function activeBookingStates(): array
    {
        return [
            'Face, colis à recevoir' => [UgcTunnelStatus::Shipped, null, 'face'],
            'Face, Unboxing à envoyer' => [UgcTunnelStatus::Received, 3, 'face'],
            'Face, Avis à envoyer' => [UgcTunnelStatus::AvisPending, 3, 'face'],
            'Producteur, Unboxing à valider' => [UgcTunnelStatus::UnboxingInReview, 3, 'producer'],
            'Producteur, Avis à valider' => [UgcTunnelStatus::AvisInReview, 3, 'producer'],
        ];
    }

    #[DataProvider('activeBookingStates')]
    public function test_a_closed_booking_leaves_the_to_process_list(UgcTunnelStatus $from, ?int $receivedDaysAgo, string $role): void
    {
        $booking = $this->ugcBooking();
        $this->ship($booking, $from, $receivedDaysAgo);
        $this->actingAs($role === 'face' ? $this->faceUser : $this->producerUser)
            ->getJson('/api/v1/bookings?status=to_process')->assertOk()->assertJsonCount(1, 'data');

        $this->closeShipmentOnly($booking);

        $this->getJson('/api/v1/bookings?status=to_process')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/me/action-counts')
            ->assertOk()
            ->assertJsonPath('data.bookings', 0)
            ->assertJsonPath('data.livrables', 0);
    }

    public function test_a_closed_candidature_leaves_the_to_process_list_of_the_face(): void
    {
        $candidature = $this->candidature();
        $this->ship($candidature, UgcTunnelStatus::Received);
        $url = '/api/v1/face/candidatures?status=to_process';
        $this->actingAs($this->faceUser)->getJson($url)->assertOk()->assertJsonCount(1, 'data');

        $this->closeShipmentOnly($candidature);

        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/me/action-counts')
            ->assertOk()
            ->assertJsonPath('data.candidatures', 0)
            ->assertJsonPath('data.livrables', 0);
    }

    #[DataProvider('dealKinds')]
    public function test_the_deadline_command_neither_reminds_nor_suspends_the_face_of_a_closed_deal(string $kind): void
    {
        // Reçu il y a 5 jours (rappel dû) puis 8 jours (délai de 7 jours dépassé, suspension due).
        foreach ([5, 8] as $receivedDaysAgo) {
            $owner = $this->owner($kind);
            $this->ship($owner, UgcTunnelStatus::Received, $receivedDaysAgo);
            $this->closeShipmentOnly($owner);
        }

        $this->artisan('ugc:process-deadlines')->assertSuccessful();

        $this->assertDatabaseCount('notifications', 0);
        Mail::assertNothingOutgoing();
        $this->actingAs($this->faceUser)
            ->getJson('/api/v1/face/ugc/suspension')
            ->assertOk()
            ->assertJsonPath('data.is_suspended', false);
        $this->assertSame(
            [UgcTunnelStatus::ClosedByDispute, UgcTunnelStatus::ClosedByDispute],
            Shipment::query()->get()->map(fn (Shipment $s) => $s->tunnel_status)->all(),
        );
    }

    public function test_a_closed_candidature_does_not_block_the_automatic_end_of_the_mission(): void
    {
        $mission = $this->ugcMission();
        $closed = $this->candidature($mission);
        $this->ship($closed, UgcTunnelStatus::Received);

        $face = Face::factory()->create();
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);
        $done = Candidature::create(['face_id' => $face->id, 'mission_id' => $mission->id, 'status' => CandidatureStatus::Completed]);
        $this->ship($done, UgcTunnelStatus::Completed);

        $this->artisan('missions:complete-finished-ugc')->assertSuccessful();
        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);

        $this->closeDeal($closed);
        $this->artisan('missions:complete-finished-ugc')->assertSuccessful();

        $this->assertSame(MissionStatus::Completed, $mission->fresh()->status);
        $this->assertSame(CandidatureStatus::Cancelled, $closed->fresh()->status);
    }

    public function test_the_mission_command_never_completes_a_candidature_closed_by_dispute(): void
    {
        $candidature = $this->candidature();
        $this->ship($candidature, UgcTunnelStatus::AvisInReview);
        $this->closeShipmentOnly($candidature);

        $this->artisan('missions:complete-finished-ugc')->assertSuccessful();

        $this->assertSame(CandidatureStatus::Confirmed, $candidature->fresh()->status);
    }

    // ===================================================================
    // Aucune action de livraison, de validation ou de confirmation
    // ===================================================================

    #[DataProvider('dealKinds')]
    public function test_the_face_can_neither_confirm_receipt_nor_send_a_video_on_a_closed_deal(string $kind): void
    {
        $owner = $this->owner($kind);
        $shipment = $this->ship($owner, UgcTunnelStatus::Shipped, null);
        $this->closeShipmentOnly($owner);
        // Seule la sonde ffmpeg est doublée (même couture que UgcDeliverableUploadTest) ; l'envoi reste réel.
        $this->partialMock(UgcDeliverableService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getVideoDuration')->andReturn(42.0);
            $mock->shouldReceive('storeMedia')->andReturn([
                'video_path' => 'ugc/deliverables/unboxing/test.mp4',
                'thumbnail_path' => null,
                'duree_seconds' => 42,
            ]);
        });

        $this->actingAs($this->faceUser)
            ->post("/api/v1/face/shipments/{$shipment->uuid}/confirm-receipt", $this->receiptPhotos(), ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS');
        $this->post(
            "/api/v1/face/shipments/{$shipment->uuid}/deliverables",
            ['video' => UploadedFile::fake()->create('unboxing.mp4', 1024, 'video/mp4')],
            ['Accept' => 'application/json'],
        )
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS');

        $this->assertNull($shipment->fresh()->recu_le);
        $this->assertSame(UgcTunnelStatus::ClosedByDispute, $shipment->fresh()->tunnel_status);
        $this->assertSame(0, $owner->deliverables()->count());
    }

    /** @return array<string, array{string, string, array<string, string>}> */
    public static function producerDecisions(): array
    {
        $cases = [];
        foreach (['booking', 'candidature'] as $kind) {
            $cases["{$kind}, valider"] = [$kind, 'validate', []];
            $cases["{$kind}, rejeter"] = [$kind, 'reject', ['review_note' => 'Vidéo trop sombre.']];
            $cases["{$kind}, retouche"] = [$kind, 'request-retouche', ['review_note' => 'Vidéo trop sombre.']];
        }

        return $cases;
    }

    /**
     * @param  array<string, string>  $payload
     */
    #[DataProvider('producerDecisions')]
    public function test_the_producer_cannot_decide_on_a_video_of_a_closed_deal(string $kind, string $action, array $payload): void
    {
        $owner = $this->dealWithAvisInReview($kind);
        $avis = $owner->deliverables()->where('kind', DeliverableKind::Avis)->firstOrFail();
        $this->closeShipmentOnly($owner);

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/deliverables/{$avis->uuid}/{$action}", $payload)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS');

        $this->assertSame(DeliverableValidationStatus::InReview, $avis->fresh()->validation_status);
        $this->assertSame(UgcTunnelStatus::ClosedByDispute, $owner->shipment()->firstOrFail()->tunnel_status);
        $this->assertSame(0, $this->faceUser->fresh()->balance);
    }

    #[DataProvider('dealKinds')]
    public function test_the_producer_cannot_ship_again_on_a_closed_deal(string $kind): void
    {
        $owner = $this->owner($kind);
        $this->ship($owner, UgcTunnelStatus::Shipped, null);
        $this->closeShipmentOnly($owner);
        $segment = $kind === 'booking' ? 'bookings' : 'candidatures';

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/{$segment}/{$owner->uuid}/confirm-shipment", $this->confirmPayload(['numero_suivi' => 'AUTRE-COLIS']))
            ->assertUnprocessable();

        $this->assertSame('GZM-COT-882194', $owner->shipment()->firstOrFail()->numero_suivi);
    }

    // ===================================================================
    // Suspension antérieure : la reprise en retard n'est plus possible
    // ===================================================================

    #[DataProvider('dealKinds')]
    public function test_a_suspended_face_cannot_resume_a_closed_deal_and_is_told_so(string $kind): void
    {
        $owner = $this->owner($kind);
        $this->suspendFaceFor($this->ship($owner, UgcTunnelStatus::Suspended, 8));
        $this->actingAs($this->faceUser)
            ->getJson('/api/v1/face/ugc/suspension')->assertOk()
            ->assertJsonPath('data.suspension.deal.closed_by_dispute', false);

        $this->closeDeal($owner);

        $this->getJson('/api/v1/face/ugc/suspension')
            ->assertOk()
            ->assertJsonPath('data.is_suspended', true)
            ->assertJsonPath('data.suspension.deal.closed_by_dispute', true)
            // L'échéance manquée reste un fait : la page continue de dire pourquoi la Face est suspendue.
            ->assertJsonPath('data.suspension.deal.missed_deadline_at', now()->subDay()->toIso8601String());
        $this->postJson('/api/v1/face/ugc/suspension/resume')
            ->assertUnprocessable()
            ->assertJsonPath('error.message', "Ce deal n'est plus disponible pour une reprise.");
        $this->assertSame(UgcTunnelStatus::ClosedByDispute, $owner->shipment()->firstOrFail()->tunnel_status);
    }

    public function test_the_admin_booking_pages_tell_a_closed_deal_from_a_plain_cancellation(): void
    {
        $closed = $this->ugcBooking();
        $this->ship($closed, UgcTunnelStatus::Received);
        $this->closeDeal($closed);
        $cancelled = $this->ugcBooking();
        $cancelled->update(['status' => BookingStatus::CancelledByFace]);
        $this->actingAs(Admin::factory()->create(), 'admin');

        $this->getJson("/api/v1/admin/bookings/{$closed->uuid}")->assertOk()->assertJsonPath('data.closed_by_dispute', true);
        $this->getJson("/api/v1/admin/bookings/{$cancelled->uuid}")->assertOk()->assertJsonPath('data.closed_by_dispute', false);

        $flags = $this->getJson('/api/v1/admin/bookings')->assertOk()->collect('data')->pluck('closed_by_dispute', 'id');
        $this->assertTrue($flags[$closed->uuid]);
        $this->assertFalse($flags[$cancelled->uuid]);
    }

    public function test_lifting_the_suspension_leaves_the_deal_closed_and_the_admin_sees_it_is_closed(): void
    {
        $booking = $this->ugcBooking();
        $suspension = $this->suspendFaceFor($this->ship($booking, UgcTunnelStatus::Suspended, 8));
        $suspension->update(['appeal_status' => UgcSuspensionAppealStatus::Pending]);
        $this->closeDeal($booking);
        $this->actingAs(Admin::factory()->create(), 'admin');

        $this->getJson('/api/v1/admin/ugc/suspensions')
            ->assertOk()
            ->assertJsonPath('data.0.deal.closed_by_dispute', true);
        $this->postJson("/api/v1/admin/ugc/suspensions/{$suspension->uuid}/reactivate")->assertOk();

        $this->assertSame(UgcTunnelStatus::ClosedByDispute, $booking->shipment()->firstOrFail()->tunnel_status);
    }
}
