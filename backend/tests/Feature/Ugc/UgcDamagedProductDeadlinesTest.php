<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\UgcDispute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Gel des délais pendant un signalement « produit abîmé » (#314, C8), lu par `ugc:process-deadlines`.
 *
 * Calendrier (UTC) : réception le 12 décembre à 10:00, Unboxing dû 7 jours après, le 19 décembre à
 * 10:00. Signalement le 14 décembre à 10:00 : il reste 5 jours. Paliers de rappel à 40 %, 60 % et
 * 85 % des 7 jours.
 */
class UgcDamagedProductDeadlinesTest extends TestCase
{
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2026-12-14 10:00:00');
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
    }

    #[DataProvider('ugcDealForms')]
    public function test_while_the_report_is_open_nothing_is_reminded_late_or_suspended(string $form): void
    {
        $deal = $this->reportedDeal($form);

        foreach (['2026-12-16 00:00:00', '2026-12-18 12:00:00', '2026-12-19 10:00:00', '2027-01-20 10:00:00'] as $at) {
            $this->travelTo($at);
            $this->artisan('ugc:process-deadlines')->assertSuccessful();
        }

        $shipment = $deal->shipment()->first();
        $this->assertSame(UgcTunnelStatus::Received, $shipment->tunnel_status);
        $this->assertSame(0, $shipment->last_notified_threshold);
        $this->assertDatabaseCount('ugc_suspensions', 0);
        $this->assertDatabaseMissing('notifications', ['type' => 'ugc_deliverable_deadline_approaching']);
    }

    public function test_the_face_reads_that_her_deadlines_are_paused_with_the_time_left(): void
    {
        $deal = $this->reportedDeal('paid_booking');
        $this->travelTo('2026-12-17 08:00:00');

        $this->actingAs($this->faceUser)->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonPath('data.shipment.deadlines_paused', true)
            ->assertJsonPath('data.shipment.paused_remaining_seconds', 5 * 86400);
    }

    /** Raison au Producteur le 17 décembre à 16:30 : 3 j 6 h 30 en litige, l'Unboxing est dû le 22 décembre à 16:30. */
    #[DataProvider('ugcDealForms')]
    public function test_when_the_producer_is_right_the_deadline_moves_by_exactly_the_time_in_dispute(string $form): void
    {
        $deal = $this->reportedDeal($form);
        $this->travelTo('2026-12-17 16:30:00');
        $this->resolve($this->dispute(), 0, 'favor_producer')->assertOk();

        $shipment = $deal->shipment()->first();
        $this->assertNull($shipment->deadlines_paused_at);
        $this->assertSame(3 * 86400 + 6 * 3600 + 30 * 60, $shipment->deadline_extension_seconds);
        $this->assertUnboxingDueAt($deal, '2026-12-22T16:30:00+00:00');

        $this->travelTo('2026-12-22 16:29:59');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertDatabaseCount('ugc_suspensions', 0);

        $this->travelTo('2026-12-22 16:30:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertDatabaseCount('ugc_suspensions', 1);
        $this->assertSame(UgcTunnelStatus::Suspended, $deal->shipment()->first()->tunnel_status);
    }

    /**
     * La progression reprend où elle s'était arrêtée (2 jours sur 7, sous le premier palier) : pas de
     * rappel à la reprise. Le premier palier (40 %, 2 j 19 h 12) tombe 19 h 12 après la reprise.
     */
    public function test_no_reminder_fires_at_the_resumption_and_the_first_one_comes_on_the_shifted_calendar(): void
    {
        $deal = $this->reportedDeal('paid_booking');
        $this->travelTo('2026-12-17 16:30:00');
        $this->resolve($this->dispute(), 0, 'favor_producer')->assertOk();

        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(0, $deal->shipment()->first()->last_notified_threshold);

        $this->travelTo('2026-12-18 11:41:59');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(0, $deal->shipment()->first()->last_notified_threshold);

        $this->travelTo('2026-12-18 11:42:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(1, $deal->shipment()->first()->last_notified_threshold);
    }

    /** Retrait le 15 décembre à 10:00 : un jour en litige, l'Unboxing est dû le 20 décembre à 10:00. */
    public function test_when_the_face_withdraws_her_deadlines_restart_from_the_time_left(): void
    {
        $deal = $this->reportedDeal('product_mission');
        $this->travelTo('2026-12-15 10:00:00');
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/disputes/{$this->dispute()->uuid}/withdraw")->assertOk();

        $this->assertUnboxingDueAt($deal, '2026-12-20T10:00:00+00:00');

        $this->travelTo('2026-12-20 09:59:59');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertDatabaseCount('ugc_suspensions', 0);

        $this->travelTo('2026-12-20 10:00:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertDatabaseCount('ugc_suspensions', 1);
    }

    /** Un retrait rejoué le lendemain n'ajoute pas un jour de plus. */
    public function test_a_replayed_withdrawal_adds_nothing(): void
    {
        $deal = $this->reportedDeal('paid_booking');
        $this->travelTo('2026-12-15 10:00:00');
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/disputes/{$this->dispute()->uuid}/withdraw")->assertOk();
        $this->travelTo('2026-12-16 10:00:00');
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/disputes/{$this->dispute()->uuid}/withdraw")->assertConflict();

        $this->assertSame(86400, $deal->shipment()->first()->deadline_extension_seconds);
        $this->assertUnboxingDueAt($deal, '2026-12-20T10:00:00+00:00');
    }

    /** Raison à la Face : le deal est clos, il n'a plus de délai, et la pause est levée. */
    public function test_when_the_face_is_right_the_deal_is_closed_and_the_pause_lifted(): void
    {
        $deal = $this->reportedDeal('product_booking');
        $this->travelTo('2026-12-17 16:30:00');
        $this->resolve($this->dispute(), 0, 'favor_face')->assertOk();

        $shipment = $deal->shipment()->first();
        $this->assertSame(UgcTunnelStatus::ClosedByDispute, $shipment->tunnel_status);
        $this->assertNull($shipment->deadlines_paused_at);

        $this->travelTo('2027-01-20 10:00:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertDatabaseCount('ugc_suspensions', 0);
    }

    // --- Chaque échéance n'est décalée que de la pause survenue pendant qu'elle courait (user story 67) ---

    /**
     * Pause de 3 jours pendant l'Unboxing (du 14 au 17 décembre à 10:00), Unboxing validé le 18 décembre à
     * 10:00 : l'Avis est dû 14 jours après, le 1er janvier à 10:00, sans les 3 jours déjà rendus à l'Unboxing.
     */
    #[DataProvider('ugcDealForms')]
    public function test_a_pause_during_the_unboxing_does_not_move_the_avis(string $form): void
    {
        $deal = $this->reportedDeal($form);
        $this->travelTo('2026-12-17 10:00:00');
        $this->resolve($this->dispute(), 0, 'favor_producer')->assertOk();
        $this->assertSame(3 * 86400, $deal->shipment()->first()->deadline_extension_seconds);

        $this->travelTo('2026-12-18 10:00:00');
        $this->validateUnboxing($deal);

        $this->assertAvisDueAt($deal, '2027-01-01T10:00:00+00:00');

        // La liste « à faire » de la Face lit la même échéance : 19 h avant, le 31 décembre à 15:00.
        $this->travelTo('2026-12-31 15:00:00');
        $item = collect($this->actingAs($this->faceUser)->getJson('/api/v1/face/dashboard/todo')->assertOk()->json('data'))
            ->firstWhere('type', 'ugc_deliverable');
        $this->assertStringContainsString('Avis', $item['title']);
        $this->assertSame('reste 19 h', $item['urgent_meta']);

        $this->travelTo('2027-01-01 09:59:59');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertDatabaseCount('ugc_suspensions', 0);

        $this->travelTo('2027-01-01 10:00:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertDatabaseCount('ugc_suspensions', 1);
    }

    /**
     * Unboxing validé le 13 décembre à 10:00 (Avis dû le 27 décembre à 10:00), puis pause de 3 jours pendant
     * l'Avis (du 14 au 17 décembre à 10:00) : l'Avis est décalé de 3 jours, au 30 décembre à 10:00.
     */
    #[DataProvider('ugcDealForms')]
    public function test_a_pause_during_the_avis_moves_the_avis_by_the_time_in_dispute(string $form): void
    {
        $this->travelTo('2026-12-13 10:00:00');
        $deal = $this->makeReceivedDeal($form, ['recu_le' => '2026-12-12 10:00:00']);
        $this->validateUnboxing($deal);
        $this->assertAvisDueAt($deal, '2026-12-27T10:00:00+00:00');

        $this->travelTo('2026-12-14 10:00:00');
        $this->reportDamagedProduct($deal)->assertCreated();
        $this->travelTo('2026-12-17 10:00:00');
        $this->resolve($this->dispute(), 0, 'favor_producer')->assertOk();

        $this->assertAvisDueAt($deal, '2026-12-30T10:00:00+00:00');
    }

    // --- Les autres litiges ne gèlent rien (ADR 0002) ---

    /** Témoin : une réception contestée, ouverte pendant le délai, laisse la suspension tomber à l'heure. */
    public function test_an_open_reception_contest_freezes_nothing(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', ['recu_le' => '2026-12-12 10:00:00']);
        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/bookings/{$deal->uuid}/disputes", ['reason' => 'different_product', 'message' => 'Ce n\'est pas mon produit.'])
            ->assertCreated();

        $this->assertFalse($deal->shipment()->first()->deadlinesArePaused());
        $this->travelTo('2026-12-19 10:00:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();

        $this->assertDatabaseCount('ugc_suspensions', 1);
    }

    private function reportedDeal(string $form): Booking|Candidature
    {
        $deal = $this->makeReceivedDeal($form, ['recu_le' => '2026-12-12 10:00:00']);
        $this->reportDamagedProduct($deal)->assertCreated();

        return $deal;
    }

    private function dispute(): UgcDispute
    {
        return UgcDispute::query()->where('type', UgcDisputeType::ProductDamaged)->sole();
    }

    /** La Face a envoyé son Unboxing, le Producteur le valide maintenant : le chrono de l'Avis démarre. */
    private function validateUnboxing(Booking|Candidature $deal): void
    {
        $deal->shipment()->first()->update(['tunnel_status' => UgcTunnelStatus::UnboxingInReview]);
        $unboxing = Deliverable::factory()->for($deal, 'owner')->create([
            'chrono_started_at' => '2026-12-12 10:00:00',
            'submitted_at' => now(),
        ]);

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/deliverables/{$unboxing->uuid}/validate")
            ->assertOk();
        $this->assertSame(UgcTunnelStatus::AvisPending, $deal->shipment()->first()->tunnel_status);
    }

    private function assertAvisDueAt(Booking|Candidature $deal, string $expected): void
    {
        [$url, $path] = $deal instanceof Booking
            ? ["/api/v1/bookings/{$deal->uuid}", 'data.shipment']
            : ["/api/v1/face/missions/{$deal->mission->uuid}", 'candidature.shipment'];

        $this->actingAs($this->faceUser)->getJson($url)->assertOk()
            ->assertJsonPath("{$path}.avis_deadline_at", $expected);
    }

    private function assertUnboxingDueAt(Booking|Candidature $deal, string $expected): void
    {
        [$url, $path] = $deal instanceof Booking
            ? ["/api/v1/bookings/{$deal->uuid}", 'data.shipment']
            : ["/api/v1/face/missions/{$deal->mission->uuid}", 'candidature.shipment'];

        $this->actingAs($this->faceUser)->getJson($url)->assertOk()
            ->assertJsonPath("{$path}.unboxing_deadline_at", $expected)
            ->assertJsonPath("{$path}.deadlines_paused", false);
    }
}
