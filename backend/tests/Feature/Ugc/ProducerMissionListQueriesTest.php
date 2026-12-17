<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Ugc\Concerns\BuildsPaidUgcMissions;
use Tests\TestCase;

/** La liste du Producteur ne fait pas de requête par mission UGC dont le recrutement est fini. */
class ProducerMissionListQueriesTest extends TestCase
{
    use BuildsPaidUgcMissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProducer();
        $this->actingAs($this->producerUser);
    }

    public function test_more_finished_ugc_missions_do_not_add_queries(): void
    {
        $this->finishedMissions();
        $few = $this->countListQueries();

        $this->finishedMissions();
        $this->finishedMissions();

        $this->assertSame($few, $this->countListQueries());
    }

    /** Clôturée ou encore publiée après sa date limite, avec une livraison terminée, en cours, ou aucune Face. */
    private function finishedMissions(): void
    {
        foreach ([['status' => MissionStatus::Closed], ['date_limite_candidature' => now()->subDays(3)]] as $over) {
            foreach ([CandidatureStatus::Completed, CandidatureStatus::InProgress, null] as $status) {
                $mission = $this->productMission($over);
                $status !== null && $this->place($mission, $status);
            }
        }
    }

    private function countListQueries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $flags = $this->getJson('/api/v1/producer/missions')->assertOk()->json('data.*.can_complete');
        DB::disableQueryLog();
        // Une livraison terminée suffit, sauf tant qu'une Face est en cours : un tiers des missions.
        $this->assertCount(intdiv(count($flags), 3), array_filter($flags));

        return count(DB::getQueryLog());
    }
}
