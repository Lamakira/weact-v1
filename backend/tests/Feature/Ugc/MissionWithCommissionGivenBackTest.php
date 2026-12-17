<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use App\Models\FaceSubscription;
use App\Models\Mission;
use App\Services\MissionService;
use App\Support\CommissionGivenBackMissionsClosure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPaidUgcMissions;
use Tests\TestCase;

/**
 * Commission de publication rendue, ou en cours de remboursement : la mission ne recrute plus. Sans
 * cela, elle se rouvrirait gratuitement.
 */
class MissionWithCommissionGivenBackTest extends TestCase
{
    use BuildsPaidUgcMissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->setUpProducer();
    }

    /** @return array<string, array{0: array<string, string>}> */
    public static function givenBack(): array
    {
        $date = '2026-12-01 10:00:00';

        return [
            'rendue' => [['commission_refund_requested_at' => $date, 'commission_refunded_at' => $date]],
            'en cours de remboursement' => [['commission_refund_requested_at' => $date]],
        ];
    }

    /** @param  array<string, string>  $columns */
    #[DataProvider('givenBack')]
    public function test_it_cannot_be_reopened_and_the_screen_does_not_offer_it(array $columns): void
    {
        $mission = $this->productMission(['status' => MissionStatus::Closed, ...$columns]);
        $this->actingAs($this->producerUser);

        $this->getJson('/api/v1/producer/missions')->assertOk()->assertJsonPath('data.0.can_reopen', false);
        $this->getJson("/api/v1/producer/missions/{$mission->uuid}")->assertOk()->assertJsonPath('data.can_reopen', false);
        $this->postJson("/api/v1/producer/missions/{$mission->uuid}/reopen")
            ->assertUnprocessable()
            ->assertJsonPath('errors.status.0', Mission::COMMISSION_GIVEN_BACK_MESSAGE);

        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
    }

    /** La commission est rendue entre le contrôle de la requête et l'écriture. */
    public function test_the_rule_is_read_again_under_lock(): void
    {
        $mission = $this->productMission(['status' => MissionStatus::Closed]);
        DB::table('missions')->where('id', $mission->id)->update(['commission_refunded_at' => now()]);

        try {
            app(MissionService::class)->reopenMission($mission);
            $this->fail('La réouverture devait être refusée.');
        } catch (ValidationException $e) {
            $this->assertSame([Mission::COMMISSION_GIVEN_BACK_MESSAGE], $e->errors()['status']);
        }

        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
    }

    public function test_a_closed_mission_that_kept_its_commission_is_still_reopened(): void
    {
        $mission = $this->productMission(['status' => MissionStatus::Closed]);
        $this->actingAs($this->producerUser);

        $this->getJson('/api/v1/producer/missions')->assertOk()->assertJsonPath('data.0.can_reopen', true);
        $this->postJson("/api/v1/producer/missions/{$mission->uuid}/reopen")->assertOk()->assertJsonPath('data.can_reopen', false);

        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
    }

    /** @param  array<string, string>  $columns */
    #[DataProvider('givenBack')]
    public function test_no_place_is_added_to_it(array $columns): void
    {
        $mission = $this->productMission(['status' => MissionStatus::Closed, ...$columns]);

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/missions/{$mission->uuid}/add-places", ['places' => 1])
            ->assertUnprocessable();

        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
    }

    /** @param  array<string, string>  $columns */
    #[DataProvider('givenBack')]
    public function test_no_face_is_accepted_on_it(array $columns): void
    {
        $this->actingAs($this->producerUser);

        foreach ([$this->productMission($columns), $this->paidMission($columns)] as $mission) {
            $place = $this->place($mission, CandidatureStatus::Pending);
            FaceSubscription::factory()->pro()->active()->create(['face_id' => $place->face_id]);

            $this->postJson("/api/v1/producer/candidatures/{$place->uuid}/accept")
                ->assertUnprocessable()
                ->assertJsonPath('error.message', Mission::COMMISSION_GIVEN_BACK_ACCEPT_MESSAGE);

            $this->assertSame(CandidatureStatus::Pending, $place->fresh()->status);
            $this->assertNull($place->paymentEntry()->first());
        }
    }

    /** @param  array<string, string>  $columns */
    #[DataProvider('givenBack')]
    public function test_a_freed_place_does_not_put_it_back_online(array $columns): void
    {
        $mission = $this->productMission(['status' => MissionStatus::Closed, 'nombre_faces_voulu' => 1, ...$columns]);

        $this->assertNull($mission->freePlaceOpenUntil());
    }

    public function test_the_missions_reopened_for_free_are_closed_again_and_the_repair_can_be_replayed(): void
    {
        $date = now()->subDay();
        $reopened = $this->productMission(['commission_refund_requested_at' => $date, 'commission_refunded_at' => $date, 'date_limite_candidature' => now()->subWeek()]);
        $requested = $this->productMission(['commission_refund_requested_at' => $date]);
        $untouched = [$this->productMission(), $this->paidMission()];
        $completed = $this->productMission(['status' => MissionStatus::Completed, 'commission_refunded_at' => $date]);

        $this->assertSame(2, CommissionGivenBackMissionsClosure::run());
        $this->assertSame(0, CommissionGivenBackMissionsClosure::run());

        $this->assertSame(MissionStatus::Closed, $reopened->fresh()->status);
        $this->assertSame(MissionStatus::Closed, $requested->fresh()->status);
        $this->assertNull($reopened->fresh()->closed_by_producer_at);
        $this->assertSame(0, $this->balance());
        foreach ($untouched as $mission) {
            $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
        }
        $this->assertSame(MissionStatus::Completed, $completed->fresh()->status);
    }
}
