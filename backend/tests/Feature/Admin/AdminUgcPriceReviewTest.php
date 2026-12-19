<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AdminRole;
use App\Enums\PriceReviewStatus;
use App\Enums\ReliabilityReportStatus;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Mission;
use App\Models\Producer;
use App\Models\ReliabilityReport;
use App\Models\User;
use App\Services\Ugc\PriceReviewService;
use App\Services\Ugc\UgcCreationGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Back-office « Demandes à vérifier » (#316) : bookings et missions UGC envoyés sans preuve de prix.
 */
class AdminUgcPriceReviewTest extends TestCase
{
    use RefreshDatabase;

    private Admin $admin;

    private User $producerUser;

    private User $faceUser;

    private Face $face;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Queue::fake();
        Mail::fake();
        $this->travelTo('2026-12-18 08:00:00');

        $this->admin = Admin::factory()->create(['role' => AdminRole::Admin]);

        $producer = Producer::factory()->create(['type' => 'agency', 'agency_name' => 'Spa Lumière']);
        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $producer->id,
        ]);

        $this->face = Face::factory()->create(['is_available' => true, 'prenom' => 'Aïcha', 'nom' => 'Dossou']);
        $this->faceUser = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $this->face->id,
        ]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);
    }

    private function prestationBooking(): Booking
    {
        $this->actingAs($this->producerUser)->post('/api/v1/bookings', [
            'face_id' => $this->face->uuid,
            'type_contenu' => 'UGC',
            'ugc_nature' => 'prestation',
            'type_compensation' => 'product',
            'nom_produit' => 'Soin visage éclat 60 min',
            'valeur_produit' => 60000,
            'prestation_description' => 'Nettoyage, gommage, masque à l\'argile et massage du visage.',
            'prestation_location' => 'on_site',
            'prestation_address' => 'Haie Vive, Cotonou',
            'validity_starts_on' => '2026-12-22',
            'validity_ends_on' => '2027-01-20',
        ], ['Accept' => 'application/json'])->assertCreated();

        return Booking::query()->latest('id')->firstOrFail();
    }

    private function productMission(): Mission
    {
        $this->actingAs($this->producerUser)->post('/api/v1/producer/missions', [
            'titre' => 'Unboxing du coffret Karité',
            'description' => 'Un unboxing et un avis sur notre coffret.',
            'profil_recherche' => 'Faces lifestyle',
            'date_limite_candidature' => '2027-01-15',
            'nombre_faces_voulu' => 3,
            'type_mission' => 'ugc',
            'genre_voulu' => 'femme',
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 35000,
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
        ], ['Accept' => 'application/json'])->assertCreated();

        return Mission::query()->latest('id')->firstOrFail();
    }

    public function test_only_an_admin_lists_and_decides(): void
    {
        $booking = $this->prestationBooking();
        $editor = Admin::factory()->create(['role' => AdminRole::Editor]);

        foreach ([$editor, $this->producerUser, $this->faceUser] as $user) {
            $this->actingAs($user);
            $this->getJson('/api/v1/admin/ugc/price-reviews')->assertForbidden();
            $this->getJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid)->assertForbidden();
            $this->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/approve', ['version' => PriceReviewService::versionOf($booking->fresh())])->assertForbidden();
            $this->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/refuse', ['version' => PriceReviewService::versionOf($booking->fresh()), 'note' => 'Valeur trop élevée.'])->assertForbidden();
        }

        $this->assertSame(PriceReviewStatus::Pending, $booking->fresh()->price_review_status);
    }

    public function test_the_list_shows_bookings_and_missions_waiting_newest_first(): void
    {
        $booking = $this->prestationBooking();
        $this->travelTo('2026-12-18 09:00:00');
        $mission = $this->productMission();

        // Avec preuve, annulée ou déjà tranchée : hors de la liste.
        $this->actingAs($this->producerUser)->post('/api/v1/bookings', [
            'face_id' => $this->face->uuid,
            'type_contenu' => 'UGC',
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret',
            'valeur_produit' => 20000,
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
            'price_proof_links' => ['https://boutique.example.com/coffret'],
        ], ['Accept' => 'application/json'])->assertCreated();
        $cancelled = $this->prestationBooking();
        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/bookings/'.$cancelled->uuid.'/cancel', ['cancellation_reason' => 'other', 'custom_cancellation_reason' => 'Plus besoin.'])
            ->assertOk();
        $approved = $this->prestationBooking();
        $this->actingAs($this->admin)->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$approved->uuid.'/approve', ['version' => PriceReviewService::versionOf($approved->fresh())])->assertOk();

        $response = $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/price-reviews')->assertOk();

        $this->assertSame([$mission->uuid, $booking->uuid], array_column($response->json('data'), 'id'));
        $response->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.kind', 'mission')
            ->assertJsonPath('data.0.places', 3)
            ->assertJsonPath('data.0.nature', 'product')
            ->assertJsonPath('data.0.declared_value', 35000)
            ->assertJsonPath('data.0.face', null)
            ->assertJsonPath('data.1.kind', 'booking')
            ->assertJsonPath('data.1.producer.name', 'Spa Lumière')
            ->assertJsonPath('data.1.face.name', 'Aïcha Dossou');
    }

    public function test_the_detail_carries_everything_needed_to_decide(): void
    {
        $booking = $this->prestationBooking();

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid)
            ->assertOk()
            ->assertJsonPath('data.kind', 'booking')
            ->assertJsonPath('data.nature', 'prestation')
            ->assertJsonPath('data.title', 'Soin visage éclat 60 min')
            ->assertJsonPath('data.description', 'Nettoyage, gommage, masque à l\'argile et massage du visage.')
            ->assertJsonPath('data.declared_value', 60000)
            ->assertJsonPath('data.producer.name', 'Spa Lumière')
            ->assertJsonPath('data.face.name', 'Aïcha Dossou')
            ->assertJsonPath('data.prestation.location', 'on_site')
            ->assertJsonPath('data.prestation.location_label', 'Sur place')
            ->assertJsonPath('data.prestation.address', 'Haie Vive, Cotonou')
            ->assertJsonPath('data.prestation.validity_starts_on', '2026-12-22')
            ->assertJsonPath('data.prestation.validity_ends_on', '2027-01-20')
            ->assertJsonPath('data.price_proofs', [])
            ->assertJsonPath('data.proven_gaps', 0)
            ->assertJsonPath('data.acceptance_window_days', 7)
            ->assertJsonPath('data.payment_window_hours', 48)
            ->assertJsonPath('data.submitted_at', '2026-12-18T08:00:00+00:00');
    }

    public function test_the_candidature_deadline_is_given_for_a_mission_only(): void
    {
        $booking = $this->prestationBooking();
        $mission = $this->productMission();

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid)
            ->assertOk()
            ->assertJsonPath('data.candidature_deadline', '2027-01-15');

        $list = $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/price-reviews')->assertOk()->json('data');
        $deadlines = array_column($list, 'candidature_deadline', 'id');
        ksort($deadlines);
        $expected = [$booking->uuid => null, $mission->uuid => '2027-01-15'];
        ksort($expected);
        $this->assertSame($expected, $deadlines);
    }

    public function test_the_detail_counts_the_producer_proven_gaps_of_the_last_12_months(): void
    {
        $booking = $this->prestationBooking();
        $report = function (ReliabilityReportStatus $status, ?string $decidedAt) use ($booking): void {
            (new ReliabilityReport)->forceFill([
                'uuid' => (string) Str::uuid(),
                'owner_type' => Booking::class,
                'owner_id' => $booking->id,
                'producer_user_id' => $this->producerUser->id,
                'status' => $status,
                'decided_at' => $decidedAt,
            ])->save();
        };
        // Comptés : prouvés depuis le 18 décembre 2025.
        $report(ReliabilityReportStatus::Proven, '2026-03-01 10:00:00');
        $report(ReliabilityReportStatus::Proven, '2025-12-18 09:00:00');
        // Pas comptés : trop ancien, non prouvé, pas encore classé.
        $report(ReliabilityReportStatus::Proven, '2025-12-17 23:00:00');
        $report(ReliabilityReportStatus::NotProven, '2026-06-01 10:00:00');
        $report(ReliabilityReportStatus::Open, null);

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid)
            ->assertOk()
            ->assertJsonPath('data.proven_gaps', 2);
        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/ugc/price-reviews')
            ->assertOk()
            ->assertJsonPath('data.0.proven_gaps', 2);
    }

    /**
     * Borne de la fenêtre (correctif de revue, point 29) : la même que la garde de création. Un écart
     * décidé il y a exactement 12 mois ne compte plus ; une seconde plus tard, il comptait encore.
     */
    public function test_a_gap_decided_exactly_12_months_ago_no_longer_counts_as_for_the_gate(): void
    {
        $booking = $this->prestationBooking();
        (new ReliabilityReport)->forceFill([
            'uuid' => (string) Str::uuid(),
            'owner_type' => Booking::class,
            'owner_id' => $booking->id,
            'producer_user_id' => $this->producerUser->id,
            'status' => ReliabilityReportStatus::Proven,
            'decided_at' => '2025-12-18 08:00:00',
        ])->save();

        $this->assertSame(0, app(UgcCreationGate::class)->countedGaps($this->producerUser->id)->count());
        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid)
            ->assertOk()
            ->assertJsonPath('data.proven_gaps', 0);

        $this->travelTo('2026-12-18 07:59:59');
        $this->assertSame(1, app(UgcCreationGate::class)->countedGaps($this->producerUser->id)->count());
        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/ugc/price-reviews')
            ->assertOk()
            ->assertJsonPath('data.0.proven_gaps', 1);
    }

    public function test_a_refusal_needs_a_reason(): void
    {
        $booking = $this->prestationBooking();

        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/refuse', ['version' => PriceReviewService::versionOf($booking->fresh()), 'note' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['note']);

        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/refuse', ['version' => PriceReviewService::versionOf($booking->fresh()), 'note' => str_repeat('a', 1001)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['note']);

        $this->assertSame(PriceReviewStatus::Pending, $booking->fresh()->price_review_status);
    }

    public function test_a_decision_on_a_request_already_decided_is_refused(): void
    {
        $booking = $this->prestationBooking();
        $mission = $this->productMission();

        $this->actingAs($this->admin)->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/approve', ['version' => PriceReviewService::versionOf($booking->fresh())])->assertOk();
        $this->actingAs($this->admin)->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid.'/refuse', ['version' => PriceReviewService::versionOf($mission->fresh()), 'note' => 'Valeur à justifier.'])->assertOk();

        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/refuse', ['version' => PriceReviewService::versionOf($booking->fresh()), 'note' => 'Finalement non.'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRICE_REVIEW_ALREADY_DECIDED')
            ->assertJsonPath('errors.status.0', 'Cette demande a déjà été traitée. Rechargez la liste.');
        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid.'/approve', ['version' => PriceReviewService::versionOf($mission->fresh())])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRICE_REVIEW_ALREADY_DECIDED');

        $this->assertSame(PriceReviewStatus::Approved, $booking->fresh()->price_review_status);
        $this->assertSame(PriceReviewStatus::Refused, $mission->fresh()->price_review_status);
        $this->assertSame($this->admin->id, $booking->fresh()->price_reviewed_by);
        $this->assertSame('2026-12-18 08:00:00', $booking->fresh()->price_reviewed_at?->format('Y-m-d H:i:s'));
    }
}
