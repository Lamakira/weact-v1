<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\ReliabilityReportStatus;
use App\Models\Booking;
use App\Models\FaceSubscription;
use App\Models\Mission;
use App\Models\ReliabilityReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Blocage des nouveaux UGC (#318, contrat C10) : à partir de deux écarts prouvés sur les 12 derniers
 * mois, ou tant qu'un complément de commission reste impayé, le Producteur ne crée plus de booking
 * ni de mission UGC. Ses deals en cours continuent ; un booking cash n'est jamais concerné.
 */
class UgcCreationGateTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const BLOCKED_BY_COUNT = "Vous ne pouvez plus proposer d'UGC\u{00A0}: 2\u{00A0}écarts de valeur ont été prouvés en 12\u{00A0}mois. Vous pourrez de nouveau en proposer le 1er mars 2027. Vos deals en cours continuent normalement.";

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-18 10:00:00');
        $this->freezeSecond();
        Storage::fake('local');
        Storage::fake('public');
        Queue::fake();
        $this->setUpDisputeParties();
        $this->face->update(['is_available' => true, 'tarif_horaire' => 5000, 'tarif_journalier' => 30000]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);
    }

    public function test_one_proven_gap_does_not_block(): void
    {
        $this->provenGap('2026-12-01 09:00:00');

        $this->createUgcBooking()->assertCreated();
        $this->createUgcMission()->assertCreated();
    }

    public function test_two_proven_gaps_in_twelve_months_block_a_new_ugc_booking(): void
    {
        $this->provenGap('2026-03-01 09:00:00');
        $this->provenGap('2026-12-01 09:00:00');
        $before = Booking::count();

        $this->createUgcBooking()
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'UGC_CREATION_BLOCKED')
            ->assertJsonPath('errors.ugc.0', self::BLOCKED_BY_COUNT);

        $this->assertSame($before, Booking::count());
    }

    public function test_the_refusal_gives_the_real_number_of_gaps(): void
    {
        $this->provenGap('2026-03-01 09:00:00');
        $this->provenGap('2026-06-15 09:00:00');
        $this->provenGap('2026-12-01 09:00:00');

        // Le blocage se lève quand il ne reste qu'un écart : celui du 15 juin sort le 15 juin 2027.
        $this->createUgcBooking()
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.ugc.0',
                "Vous ne pouvez plus proposer d'UGC\u{00A0}: 3\u{00A0}écarts de valeur ont été prouvés en 12\u{00A0}mois. Vous pourrez de nouveau en proposer le 15 juin 2027. Vos deals en cours continuent normalement.",
            );
    }

    public function test_two_proven_gaps_block_a_new_ugc_mission(): void
    {
        $this->provenGap('2026-03-01 09:00:00');
        $this->provenGap('2026-12-01 09:00:00');
        $before = Mission::count();

        $this->createUgcMission()
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'UGC_CREATION_BLOCKED')
            ->assertJsonPath('errors.ugc.0', self::BLOCKED_BY_COUNT);

        $this->assertSame($before, Mission::count());
    }

    public function test_unproven_and_open_reports_never_count(): void
    {
        $this->provenGap('2026-12-01 09:00:00');
        $this->provenGap('2026-12-02 09:00:00', ReliabilityReportStatus::NotProven);
        $this->provenGap(null, ReliabilityReportStatus::Open);

        $this->createUgcBooking()->assertCreated();
    }

    public function test_a_cash_booking_is_never_blocked(): void
    {
        $this->provenGap('2026-03-01 09:00:00');
        $this->provenGap('2026-12-01 09:00:00');

        $this->actingAs($this->producerUser)->postJson('/api/v1/bookings', [
            'face_id' => $this->face->uuid,
            'date_debut' => now()->addWeek()->toDateString(),
            'date_fin' => now()->addWeeks(2)->toDateString(),
            'duree_heures' => 8,
            'type_contenu' => 'Publicité',
            'lieu' => 'Cotonou',
        ])->assertCreated();
    }

    public function test_an_accepted_deal_goes_on_despite_the_block(): void
    {
        $this->provenGap('2026-03-01 09:00:00');
        $this->provenGap('2026-12-01 09:00:00');
        /** @var Booking $deal */
        $deal = $this->makeShippedDeal('product_booking');

        $this->actingAs($this->faceUser)->post(
            "/api/v1/face/shipments/{$deal->shipment()->first()->uuid}/confirm-receipt",
            ['reception_photos' => [UploadedFile::fake()->image('coffret.jpg')]],
            ['Accept' => 'application/json'],
        )->assertOk();

        $this->assertSame(BookingStatus::Accepted, $deal->fresh()->status);
        $this->assertSame('received', $deal->shipment()->first()->tunnel_status->value);
    }

    /**
     * Règle des 12 mois, calcul à la lecture : à 12 mois moins un jour, l'écart du 1er mars compte
     * encore ; à 12 mois plus un jour, il ne compte plus et le blocage se lève sans tâche planifiée.
     */
    public function test_a_gap_older_than_twelve_months_stops_counting(): void
    {
        $this->provenGap('2026-03-01 09:00:00');
        $this->provenGap('2026-12-01 09:00:00');

        $this->travelTo('2027-02-28 09:00:00');
        $this->createUgcBooking()->assertStatus(422)->assertJsonPath('error.code', 'UGC_CREATION_BLOCKED');

        $this->travelTo('2027-03-02 09:00:00');
        $this->createUgcBooking()->assertCreated();
    }

    /** L'ajout de places crée de nouveaux UGC : même refus ; la mission reste telle quelle. */
    public function test_two_proven_gaps_block_adding_places_to_a_ugc_mission(): void
    {
        $mission = $this->publishedUgcMission();
        $this->provenGap('2026-03-01 09:00:00');
        $this->provenGap('2026-12-01 09:00:00');

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/missions/{$mission->uuid}/add-places", ['places' => 2])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'UGC_CREATION_BLOCKED')
            ->assertJsonPath('errors.ugc.0', self::BLOCKED_BY_COUNT);

        $this->assertSame(1, $mission->fresh()->nombre_faces_voulu);

        $this->travelTo('2027-03-02 09:00:00');
        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/missions/{$mission->uuid}/add-places", ['places' => 2])
            ->assertOk()
            ->assertJsonPath('data.nombre_faces_voulu', 3);
    }

    private function publishedUgcMission(): Mission
    {
        $mission = $this->producer->missions()->create([
            'titre' => 'Unboxing du coffret Karité',
            'description' => 'Brief',
            'profil_recherche' => 'Faces lifestyle',
            'budget' => 0,
            'date_limite_candidature' => now()->addWeeks(2),
            'nombre_faces_voulu' => 1,
            'type_mission' => 'ugc',
            'genre_voulu' => 'tous',
            'status' => 'published',
            'commission_paid_at' => now(),
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 20000,
            'nombre_videos' => 2,
            'commission_ugc' => 2500,
        ]);
        $mission->forceFill(['published_at' => now()->subDay()])->saveQuietly();

        return $mission;
    }

    private function provenGap(?string $decidedAt, ReliabilityReportStatus $status = ReliabilityReportStatus::Proven): ReliabilityReport
    {
        /** @var Booking $deal */
        $deal = $this->makeReceivedDeal('product_booking');
        $report = new ReliabilityReport([
            'producer_user_id' => $this->producerUser->id,
            'declared_value' => 60000,
            'status' => $status,
            'decided_at' => $decidedAt,
        ]);
        $report->owner()->associate($deal);
        $report->save();

        return $report;
    }

    private function createUgcBooking(): TestResponse
    {
        return $this->actingAs($this->producerUser)->post('/api/v1/bookings', [
            'face_id' => $this->face->uuid,
            'type_contenu' => 'UGC',
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 20000,
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
            'price_proof_links' => ['https://boutique.example.com/karite'],
        ], ['Accept' => 'application/json']);
    }

    private function createUgcMission(): TestResponse
    {
        return $this->actingAs($this->producerUser)->post('/api/v1/producer/missions', [
            'titre' => 'Unboxing du coffret Karité',
            'description' => 'Nous cherchons des Faces pour un unboxing et un avis.',
            'profil_recherche' => 'Faces lifestyle, lumière naturelle',
            'date_limite_candidature' => now()->addWeeks(2)->format('Y-m-d'),
            'nombre_faces_voulu' => 2,
            'type_mission' => 'ugc',
            'genre_voulu' => 'femme',
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 20000,
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
            'price_proof_links' => ['https://boutique.example.com/karite'],
        ], ['Accept' => 'application/json']);
    }
}
