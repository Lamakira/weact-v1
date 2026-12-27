<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use App\Enums\PlaceClosedReason;
use App\Models\Candidature;
use App\Models\Mission;
use App\Services\MissionPaymentService;
use App\Services\MissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPaidUgcMissions;
use Tests\TestCase;

/**
 * Décision du 2026-12-17 (#289) : une mission que le Producteur a clôturée lui-même ne revient pas
 * en ligne quand une place se libère. Fermée parce qu'elle était complète, elle se rouvre toujours.
 */
class ProducerClosedMissionStaysClosedTest extends TestCase
{
    use BuildsPaidUgcMissions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProducer();
    }

    private function closeByProducer(Mission $mission): void
    {
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/missions/{$mission->uuid}/close")->assertOk();
    }

    public function test_closing_by_the_producer_is_remembered_until_the_mission_is_online_again(): void
    {
        $mission = $this->paidMission();
        $this->closeByProducer($mission);
        $this->assertNotNull($mission->fresh()->closed_by_producer_at);

        $this->postJson("/api/v1/producer/missions/{$mission->uuid}/reopen")->assertOk();
        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
        $this->assertNull($mission->fresh()->closed_by_producer_at);
    }

    public function test_adding_places_reopens_a_mission_closed_by_the_producer(): void
    {
        $mission = $this->paidMission();
        $this->closeByProducer($mission);

        $this->postJson("/api/v1/producer/missions/{$mission->uuid}/add-places", ['places' => 1])->assertOk();

        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
        $this->assertNull($mission->fresh()->closed_by_producer_at);
    }

    public function test_a_closure_by_the_system_is_not_a_choice_of_the_producer(): void
    {
        $mission = $this->paidMission();

        app(MissionService::class)->closeMission($mission);

        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
        $this->assertNull($mission->fresh()->closed_by_producer_at);
    }

    /** @return array<string, array{0: bool, 1: bool, 2: MissionStatus}> */
    public static function releases(): array
    {
        return [
            'payante, clôturée par le Producteur' => [true, true, MissionStatus::Closed],
            'produit seul, clôturée par le Producteur' => [false, true, MissionStatus::Closed],
            'payante, fermée car complète' => [true, false, MissionStatus::Published],
            'produit seul, fermée car complète' => [false, false, MissionStatus::Published],
        ];
    }

    #[DataProvider('releases')]
    public function test_a_freed_place_reopens_only_a_mission_closed_because_it_was_full(bool $paid, bool $byProducer, MissionStatus $expected): void
    {
        [$mission, $place] = $this->missionWithOnePlace($paid, $byProducer);

        $this->actingAs($this->producerUser);
        // La fenêtre n'annonce la réouverture que si elle a lieu.
        $this->getJson("/api/v1/producer/missions/{$mission->uuid}/candidatures")->assertOk()
            ->assertJsonPath('data.0.release.reopens_mission', $expected === MissionStatus::Published);
        $this->postJson("/api/v1/producer/candidatures/{$place->uuid}/release")->assertOk();

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertSame($expected, $mission->fresh()->status);
        $this->assertSame($paid ? 36000 : 0, $this->balance());
    }

    /** @return array<string, array{0: bool, 1: MissionStatus}> */
    public static function closures(): array
    {
        return [
            'clôturée par le Producteur' => [true, MissionStatus::Closed],
            'fermée car complète' => [false, MissionStatus::Published],
        ];
    }

    /** Même règle pour les départs sans action du Producteur : délai dépassé, litige. */
    #[DataProvider('closures')]
    public function test_a_place_freed_by_the_system_follows_the_same_rule(bool $byProducer, MissionStatus $expected): void
    {
        [$mission, $place] = $this->missionWithOnePlace(true, $byProducer);

        app(MissionPaymentService::class)->unwindUgcCandidatureSlot($place, PlaceClosedReason::ReconfirmExpired);

        $this->assertSame($expected, $mission->fresh()->status);
    }

    /** @return array{0: Mission, 1: Candidature} */
    private function missionWithOnePlace(bool $paid, bool $byProducer): array
    {
        $attributes = ['nombre_faces_voulu' => $byProducer ? 2 : 1];
        $mission = $paid ? $this->paidMission($attributes) : $this->productMission($attributes);
        $place = $this->place($mission, CandidatureStatus::Confirmed);
        if ($paid) {
            $this->entry($place);
        }
        $byProducer ? $this->closeByProducer($mission) : $mission->update(['status' => MissionStatus::Closed]);

        return [$mission, $place];
    }
}
