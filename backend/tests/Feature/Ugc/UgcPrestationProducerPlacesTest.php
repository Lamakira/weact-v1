<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\UgcSuspensionReason;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Mission;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Services\Ugc\UgcSuspensionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Le Producteur suit sa mission prestation place par place (#341, maquette P2).
 *
 * Période du 24 décembre 2026 au 5 janvier 2027, clôture des candidatures et dernier jour pour renoncer le
 * 29 décembre, place sans passage close le 7 janvier à 23:00 UTC (le 8 janvier à minuit au Bénin).
 */
class UgcPrestationProducerPlacesTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-23 10:00:00');
        Mail::fake();
        Queue::fake();
        $this->setUpDisputeParties();
    }

    private function places(Mission $mission): TestResponse
    {
        return $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/missions/{$mission->uuid}/candidatures")
            ->assertOk();
    }

    /** Une autre Face, abonnée, avec son compte. */
    private function otherFace(string $firstName): Face
    {
        $face = Face::factory()->create(['prenom' => $firstName, 'nom' => 'Agbo']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id, 'balance' => 0]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $face->id, 'expires_at' => '2027-12-22 10:00:00']);

        return $face;
    }

    private function closeMissedPlaces(): void
    {
        $this->travelTo('2027-01-07 23:00:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
    }

    // ---------------------------------------------------------------- Une place close dit pourquoi

    /** Même état en base (`cancelled`, envoi `awaiting_visit`) : seule la raison enregistrée les distingue. */
    #[DataProvider('prestationPlaceForms')]
    public function test_a_renounced_place_and_an_absence_are_told_apart(string $form): void
    {
        $mission = $this->makePrestationMission($form, $this->producer);
        $absent = $this->addPrestationPlace($mission, $this->otherFace('Inès'));
        $renounced = $this->addPrestationPlace($mission, $this->face);

        $this->travelTo('2026-12-28 09:00:00');
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/candidatures/{$renounced->uuid}/renounce")->assertOk();
        $this->closeMissedPlaces();
        $this->assertSame(1, UgcSuspension::query()->count());

        $response = $this->places($mission);
        $rows = collect($response->json('data'))->keyBy('id');

        $this->assertSame(
            ['kind' => 'renounced', 'text' => 'A renoncé le 28 décembre', 'reopening' => "Clôture des candidatures passée\u{00A0}: la place reste fermée", 'is_open' => false],
            $rows[$renounced->uuid]['place']['closed'],
        );
        $this->assertSame(
            ['kind' => 'no_visit', 'text' => "N'a pas confirmé de passage avant la fin de la période", 'reopening' => null, 'is_open' => false],
            $rows[$absent->uuid]['place']['closed'],
        );
        $this->assertStringNotContainsStringIgnoringCase('suspen', (string) $response->getContent());
        $this->assertStringNotContainsString('visit_not_confirmed', (string) $response->getContent());
    }

    /** La Face absente était déjà suspendue pour un autre deal : aucune suspension neuve, la place dit la même chose. */
    public function test_an_absence_is_known_even_when_the_face_was_already_suspended(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $earlier = UgcSuspension::create([
            'face_id' => $this->face->id,
            'shipment_id' => null,
            'reason' => UgcSuspensionReason::UnboxingDeadlineMissed,
            'appeal_status' => 'none',
            'suspended_at' => '2027-01-03 10:00:00',
        ]);

        $this->closeMissedPlaces();

        $this->assertSame([$earlier->id], UgcSuspension::query()->pluck('id')->all());
        $this->places($place->mission)->assertJsonPath('data.0.place.closed.kind', 'no_visit');
    }

    /** Libérée par le Producteur avant la date limite : la place se rouvre, et la raison le dit. */
    public function test_a_place_freed_by_the_producer_says_until_when_it_is_open_again(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/release")->assertOk();

        $this->assertSame(
            ['kind' => 'released', 'text' => 'Vous avez libéré cette place le 23 décembre', 'reopening' => "Place rouverte aux candidatures jusqu'au 29 décembre", 'is_open' => true],
            $this->places($place->mission)->json('data.0.place.closed'),
        );
    }

    /** 48 h sans confirmation de la Face retenue. */
    public function test_a_place_never_confirmed_says_so(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $place->shipment()->delete();
        $place->update(['status' => CandidatureStatus::Accepted, 'confirmed_at' => null]);

        $this->travelTo('2026-12-24 08:00:01');
        $this->artisan('ugc:expire-unreconfirmed-candidatures')->assertSuccessful();

        $this->places($place->mission)
            ->assertJsonPath('data.0.place.closed.kind', 'not_confirmed')
            ->assertJsonPath('data.0.place.closed.text', "N'a pas confirmé sa place à temps");
    }

    /** Candidature jamais retenue, retirée par la Face : ce n'est pas une place close. */
    public function test_a_withdrawn_candidature_is_not_a_closed_place(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        Candidature::create(['face_id' => $this->face->id, 'mission_id' => $mission->id, 'status' => CandidatureStatus::Cancelled]);

        $this->places($mission)->assertJsonPath('data.0.place.closed', null);
    }

    // ---------------------------------------------------------------- Une place vivante donne ses dates

    public function test_a_waiting_place_gives_its_dates(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);

        $this->assertSame([
            'accepted_at' => '2026-12-22T08:00:00+00:00',
            'confirmed_at' => '2026-12-22T08:30:00+00:00',
            'renounce_until' => '2026-12-29',
            'visit_until' => '2027-01-05',
            'closed' => null,
        ], $this->places($place->mission)->json('data.0.place'));

        // Le 30 décembre, la Face ne peut plus renoncer sans sanction.
        $this->travelTo('2026-12-29 23:00:00');
        $this->places($place->mission)->assertJsonPath('data.0.place.renounce_until', null);
    }

    /** Vidéo sur place jamais envoyée : la Face est suspendue, le Producteur lit un délai dépassé. */
    public function test_a_late_video_never_says_the_face_is_suspended(): void
    {
        $place = $this->makeVisitedPrestationPlace('prestation_only', $this->producer, $this->face);
        $this->travelTo('2026-12-29 09:20:01');
        app(UgcSuspensionService::class)->suspendForOverdueShipment($place->shipment()->sole());
        $this->assertSame(1, UgcSuspension::query()->count());

        $response = $this->places($place->mission);

        $shipment = $response->json('data.0.shipment');
        $this->assertSame(['overdue', 'Délai dépassé'], [$shipment['tunnel_status'], $shipment['tunnel_status_label']]);
        $this->assertStringNotContainsStringIgnoringCase('suspen', (string) $response->getContent());
    }

    public function test_a_product_place_has_no_place_block(): void
    {
        $place = $this->makeReceivedDeal('product_mission');

        $response = $this->places($place->mission);

        $this->assertArrayNotHasKey('place', $response->json('data.0'));
    }

    /** La liste ne lit rien par ligne : quatre places vivantes ou closes coûtent autant que deux. */
    #[DataProvider('prestationPlaceForms')]
    public function test_the_list_costs_the_same_whatever_the_number_of_places(string $form): void
    {
        $mission = function (string ...$names) use ($form): Mission {
            $mission = $this->makePrestationMission($form, $this->producer, ['nombre_faces_voulu' => 10]);
            foreach ($names as $name) {
                $this->addPrestationPlace($mission, $this->otherFace($name));
            }
            $this->addPrestationPlace($mission, $this->otherFace('Rita'))
                ->update(['status' => CandidatureStatus::Cancelled, 'place_closed_reason' => 'ugc_face_renounced', 'place_closed_at' => now()]);

            return $mission;
        };
        $one = $mission('Inès');
        $three = $mission('Fatou', 'Nadia', 'Awa');

        $this->places($one);
        $count = function (Mission $mission): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->places($mission);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->assertSame($count($one), $count($three));
    }

    // ---------------------------------------------------------------- La mission compte ses places

    /** Trois places : une renoncée après la date limite, une sans passage, une passée. */
    public function test_the_mission_counts_filled_and_closed_places(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        $renounced = $this->addPrestationPlace($mission, $this->face);
        $this->addPrestationPlace($mission, $this->otherFace('Inès'));
        $this->addPrestationPlace($mission, $this->otherFace('Fatou'));
        $summary = fn (): array => $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$mission->uuid}")
            ->assertOk()->json('data.summary.prestation_places');
        $this->assertSame(['filled' => 3, 'closed' => 0], $summary());

        // Renoncée avant la date limite : la place est rouverte, donc ni pourvue ni fermée.
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/candidatures/{$renounced->uuid}/renounce")->assertOk();
        $this->assertSame(['filled' => 2, 'closed' => 0], $summary());

        // Date limite passée (30 décembre au Bénin) : elle reste fermée.
        $this->travelTo('2026-12-29 23:00:00');
        $this->assertSame(['filled' => 2, 'closed' => 1], $summary());
    }

    public function test_a_product_mission_has_no_place_count(): void
    {
        $place = $this->makeReceivedDeal('product_mission');

        $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$place->mission->uuid}")
            ->assertOk()->assertJsonMissingPath('data.summary.prestation_places');
    }
}
