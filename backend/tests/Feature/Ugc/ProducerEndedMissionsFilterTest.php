<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use App\Models\Mission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPaidUgcMissions;
use Tests\TestCase;

/**
 * Décision du 2026-12-17 : une mission UGC clôturée sans Face engagée se range dans « Terminées » avec
 * son badge « Clôturée ». Une mission est toujours dans un seul des deux filtres.
 */
class ProducerEndedMissionsFilterTest extends TestCase
{
    use BuildsPaidUgcMissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProducer();
        $this->actingAs($this->producerUser);
    }

    /** @return array<string, array{0: bool, 1: MissionStatus, 2: CandidatureStatus|null, 3: string}> */
    public static function missions(): array
    {
        return [
            'UGC clôturée sans candidature' => [true, MissionStatus::Closed, null, 'completed'],
            'UGC clôturée, Face partie' => [true, MissionStatus::Closed, CandidatureStatus::Cancelled, 'completed'],
            'UGC clôturée, candidature en attente' => [true, MissionStatus::Closed, CandidatureStatus::Pending, 'completed'],
            'UGC clôturée, Face confirmée' => [true, MissionStatus::Closed, CandidatureStatus::Confirmed, 'active'],
            'UGC clôturée, livraison terminée' => [true, MissionStatus::Closed, CandidatureStatus::Completed, 'active'],
            'UGC publiée' => [true, MissionStatus::Published, null, 'active'],
            'UGC terminée' => [true, MissionStatus::Completed, CandidatureStatus::Completed, 'completed'],
            'classique clôturée sans Face' => [false, MissionStatus::Closed, null, 'active'],
            'classique terminée' => [false, MissionStatus::Completed, CandidatureStatus::Completed, 'completed'],
        ];
    }

    #[DataProvider('missions')]
    public function test_a_mission_is_in_exactly_one_of_the_two_filters(bool $ugc, MissionStatus $status, ?CandidatureStatus $face, string $filter): void
    {
        $mission = $ugc ? $this->productMission() : Mission::factory()->create(['producer_id' => $this->producerUser->userable_id, 'type_mission' => 'publicite']);
        Mission::query()->whereKey($mission->id)->update(['status' => $status]);
        $face !== null && $this->place($mission, $face);

        foreach (['active', 'completed'] as $asked) {
            $page = $this->getJson("/api/v1/producer/missions?status={$asked}&page=1")->assertOk();
            $this->assertSame($asked === $filter ? [$mission->uuid] : [], $page->json('data.*.id'), $asked);
            $this->assertSame($asked === $filter ? 1 : 0, $page->json('meta.total'), $asked);
        }
    }

    public function test_the_closed_mission_keeps_its_badge_and_stays_with_its_producer(): void
    {
        $this->productMission(['status' => MissionStatus::Closed]);
        $mine = $this->producerUser;
        $this->setUpProducer();
        $this->productMission(['status' => MissionStatus::Closed]);

        $this->actingAs($mine)->getJson('/api/v1/producer/missions?status=completed')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.display_status', 'closed')
            ->assertJsonPath('data.0.display_status_label', 'Clôturée');
    }
}
