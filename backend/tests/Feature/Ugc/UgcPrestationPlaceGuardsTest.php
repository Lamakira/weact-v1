<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\PlaceClosedReason;
use App\Enums\PrestationLocation;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\Shipment;
use App\Models\UgcSuspension;
use App\Services\Account\AccountErasure;
use App\Services\MissionPaymentService;
use App\Services\Ugc\UgcFacePay;
use App\Support\AccountDeletionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Une place prestation confirmée a un suivi alors qu'aucun produit n'est parti (#335) : chaque lecteur de
 * « un envoi existe » répond pour une prestation, et la suppression d'un compte, d'un côté ou de l'autre,
 * ne laisse ni place morte ni sanction.
 *
 * Temps figé au mardi 22 décembre 2026, 10:00 UTC ; période du 24 décembre au 5 janvier.
 */
class UgcPrestationPlaceGuardsTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 10:00:00');
        Storage::fake('public');
        Storage::fake('local');
        Queue::fake();
        Mail::fake();
        $this->setUpDisputeParties();
    }

    /** Place retenue, que la Face n'a pas encore confirmée. */
    private function acceptedPlace(string $form = 'prestation_only'): Candidature
    {
        $place = $this->makePrestationPlace($form, $this->producer, $this->face);
        $place->shipment->delete();
        $place->update(['status' => CandidatureStatus::Accepted, 'confirmed_at' => null]);

        return $place->fresh();
    }

    private function openDispute(Candidature $place): void
    {
        $place->ugcDisputes()->create([
            'type' => 'prestation_not_provided',
            'status' => 'open',
            'opened_by_user_id' => $this->faceUser->id,
            'reason' => 'other',
            'message' => 'Le salon a refusé de me recevoir.',
            'opened_at' => now(),
        ]);
    }

    // ---------------------------------------------------------------- Le Producteur libère

    #[DataProvider('prestationPlaceForms')]
    public function test_the_producer_can_free_a_confirmed_place_before_the_period_starts(string $form): void
    {
        $place = $this->makePrestationPlace($form, $this->producer, $this->face);
        $this->travelTo('2026-12-23 22:59:59'); // dernière seconde du 23 au Bénin

        $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$place->mission->uuid}/candidatures")
            ->assertOk()
            ->assertJsonPath('data.0.release.reopens_mission', false);
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/release")->assertOk();

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertSame($form === 'paid_prestation' ? 36000 : 0, (int) $this->producerUser->fresh()->balance);
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_the_producer_cannot_free_a_place_once_the_period_has_started(string $form): void
    {
        $place = $this->makePrestationPlace($form, $this->producer, $this->face);
        $this->travelTo('2026-12-23 23:00:00'); // minuit au Bénin, le 24

        $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$place->mission->uuid}/candidatures")
            ->assertOk()
            ->assertJsonPath('data.0.release', null);
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/release")
            ->assertStatus(400)
            ->assertJsonPath('error.message', "La période de validité a commencé\u{00A0}: la place de cette Face ne peut plus être libérée.");
        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);
    }

    public function test_a_refusal_never_speaks_of_a_product(): void
    {
        $visited = $this->makeVisitedPrestationPlace('prestation_only', $this->producer, $this->face);
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$visited->uuid}/release")
            ->assertStatus(400)
            ->assertJsonPath('error.message', "Cette Face a déjà confirmé son passage\u{00A0}: sa place ne peut plus être libérée.");

        $visited->shipment->update(['tunnel_status' => UgcTunnelStatus::AwaitingVisit, 'recu_le' => null]);
        $this->openDispute($visited);
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$visited->uuid}/release")
            ->assertStatus(400)
            ->assertJsonPath('error.message', "Un litige est ouvert sur cette place\u{00A0}: elle ne peut pas être libérée avant sa fin.");
    }

    // ---------------------------------------------------------------- Rien n'est expédié

    #[DataProvider('prestationPlaceForms')]
    public function test_nothing_can_be_shipped_nor_is_asked_for(string $form): void
    {
        $place = $this->makePrestationPlace($form, $this->producer, $this->face);
        $parcel = ['transporteur' => 'DHL', 'numero_suivi' => 'BJ-99'];

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/confirm-shipment", $parcel)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'PRESTATION_NOT_SHIPPABLE')
            ->assertJsonPath('error.message', "Cette mission offre une prestation\u{00A0}: il n'y a rien à expédier.");
        $this->assertSame(UgcTunnelStatus::AwaitingVisit, $place->shipment->fresh()->tunnel_status);

        // Même sans suivi, une prestation n'est jamais « à expédier ».
        $place->shipment->delete();
        $this->assertSame(0, Candidature::query()->awaitingProducerShipment()->count());
        $todo = $this->actingAs($this->producerUser)->getJson('/api/v1/producer/dashboard/todo')->assertOk()->getContent();
        $this->assertStringNotContainsString("Confirmer l'envoi", stripslashes((string) $todo));
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/confirm-shipment", $parcel)
            ->assertJsonPath('error.code', 'PRESTATION_NOT_SHIPPABLE');
        $this->assertSame(0, Shipment::query()->count());
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_a_mission_with_a_waiting_place_is_not_deleted_and_never_speaks_of_a_parcel(string $form): void
    {
        $place = $this->makePrestationPlace($form, $this->producer, $this->face);

        $this->actingAs($this->producerUser)->deleteJson("/api/v1/producer/missions/{$place->mission->uuid}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mission' => Mission::ALREADY_PAID_MESSAGE]);

        $place->shipment->update(['tunnel_status' => UgcTunnelStatus::Received, 'recu_le' => now()]);
        $this->actingAs($this->producerUser)->deleteJson("/api/v1/producer/missions/{$place->mission->uuid}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mission' => Mission::VISIT_CONFIRMED_MESSAGE]);
        $this->assertModelExists($place);
    }

    public function test_a_freed_waiting_place_does_not_tell_the_face_its_pay_was_returned(): void
    {
        $place = $this->makePrestationPlace('paid_prestation', $this->producer, $this->face);
        app(MissionPaymentService::class)->unwindUgcCandidatureSlot($place, PlaceClosedReason::ProducerReleased, onlyBeforeShipment: true);

        $freed = $place->fresh();
        $this->assertSame(EscrowStatus::Refunded, $freed->paymentEntry->escrow_status);
        $this->assertFalse(UgcFacePay::wasReturned($freed));
    }

    // ---------------------------------------------------------------- 48 h pour confirmer

    #[DataProvider('prestationPlaceForms')]
    public function test_a_place_left_unconfirmed_for_48_hours_is_freed(string $form): void
    {
        $place = $this->acceptedPlace($form);
        $place->update(['accepted_at' => '2026-12-20 10:00:01']);
        $this->artisan('ugc:expire-unreconfirmed-candidatures')->assertSuccessful();
        $this->assertSame(CandidatureStatus::Accepted, $place->fresh()->status);

        $this->travelTo('2026-12-22 10:00:02');
        $this->artisan('ugc:expire-unreconfirmed-candidatures')->assertSuccessful();
        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertSame(0, UgcSuspension::query()->count());
    }

    // ---------------------------------------------------------------- Compte supprimé : la Face

    /** Pendant la période aussi : la Face partie n'est pas une absente. */
    #[DataProvider('daysOfDeparture')]
    public function test_a_leaving_face_frees_its_place_at_once_without_suspension(string $now, bool $confirmed): void
    {
        $place = $confirmed ? $this->makePrestationPlace('prestation_only', $this->producer, $this->face) : $this->acceptedPlace();
        $this->travelTo($now);

        app(AccountErasure::class)->erase($this->faceUser->fresh(), function (): void {});

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertSame(0, UgcSuspension::query()->count());
        $notice = Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'candidature_withdrawn_unavailable')->sole();
        $this->assertSame(
            "Une Face retenue pour votre mission « Appel UGC : soin visage éclat » n'est plus disponible\u{00A0}: sa place est libérée"
                .($now < '2026-12-29 23:00:00' ? " et rouverte aux candidatures jusqu'au 29 décembre 2026." : '.'),
            $notice->data['message'],
        );
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function daysOfDeparture(): array
    {
        return [
            'retenue' => ['2026-12-22 12:00:00', false],
            'confirmée, avant la période' => ['2026-12-23 12:00:00', true],
            'confirmée, pendant la période' => ['2026-12-31 12:00:00', true],
        ];
    }

    public function test_a_leaving_face_that_already_came_keeps_its_deal(): void
    {
        $place = $this->makeVisitedPrestationPlace('prestation_only', $this->producer, $this->face);

        app(AccountErasure::class)->erase($this->faceUser->fresh(), function (): void {});

        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);
    }

    // ---------------------------------------------------------------- Compte supprimé : le Producteur

    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function heldPlaces(): array
    {
        return [
            'retenue' => ['accepted', 'awaiting', true],
            'en attente de passage' => ['confirmed', 'awaiting_visit', true],
            'passage confirmé' => ['confirmed', 'received', true],
            'terminée' => ['completed', 'completed', false],
            'annulée' => ['cancelled', 'awaiting_visit', false],
        ];
    }

    #[DataProvider('heldPlaces')]
    public function test_a_producer_cannot_leave_while_a_prestation_place_is_in_progress(string $status, string $tunnel, bool $refused): void
    {
        $place = $tunnel === 'awaiting' ? $this->acceptedPlace() : $this->makePrestationPlace('prestation_only', $this->producer, $this->face, ['tunnel_status' => $tunnel]);
        $place->update(['status' => $status]);
        $place->mission->update(['status' => MissionStatus::Closed]);

        $commission = 'Une commission UGC est en cours sur une mission ou un booking : attendez sa clôture ou contactez le support.';
        $this->assertSame($refused ? [$commission] : [], AccountDeletionGuard::blockers($this->producerUser->fresh()));
    }

    /** Une mission produit clôturée garde sa règle : la suppression passe. */
    public function test_a_closed_product_mission_still_lets_its_producer_leave(): void
    {
        $place = $this->makeUgcMissionDeal(paid: false);
        $place->mission->update(['status' => MissionStatus::Closed]);

        $this->assertSame([], AccountDeletionGuard::blockers($this->producerUser->fresh()));
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_a_producer_deleted_anyway_frees_the_waiting_places_without_sanction(string $form): void
    {
        $place = $this->makePrestationPlace($form, $this->producer, $this->face);
        $visited = $this->addPrestationPlace($place->mission, Face::factory()->create(), [
            'tunnel_status' => UgcTunnelStatus::Received,
            'recu_le' => now(),
        ]);

        app(AccountErasure::class)->erase($this->producerUser->fresh(), function (): void {});
        app(AccountErasure::class)->resume($this->producer->fresh());

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertSame(CandidatureStatus::Confirmed, $visited->fresh()->status);
        $this->assertSame(0, UgcSuspension::query()->count());
        $this->assertNotSame(MissionStatus::Published, $place->mission->fresh()->status);
        $this->assertSame(
            "Votre place sur la mission « Appel UGC : soin visage éclat » est libérée\u{00A0}: le Producteur a supprimé son compte. Ne vous rendez pas sur place. Aucune sanction ne s'applique à votre compte.",
            Notification::query()->where('user_id', $this->faceUser->id)->sole()->data['message'],
        );
    }

    public function test_the_exact_address_leaves_with_the_producer_and_the_area_stays(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer, ['status' => MissionStatus::Closed]);
        $other = $this->makePrestationMission('prestation_only', Producer::factory()->agency()->create());

        app(AccountErasure::class)->erase($this->producerUser->fresh(), function (): void {});

        $this->assertNull($mission->fresh()->prestation_address);
        $this->assertSame('Haie Vive, Cotonou', $mission->fresh()->lieu);
        $this->assertSame(PrestationLocation::OnSite, $mission->fresh()->prestation_location);
        $this->assertSame('Rue 12.104, Haie Vive, Cotonou', $other->fresh()->prestation_address);
    }
}
