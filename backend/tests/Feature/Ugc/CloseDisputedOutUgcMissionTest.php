<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\Mission;
use App\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPaidUgcMissions;
use Tests\TestCase;

/**
 * Décision du 2026-12-17 (#290) : date limite passée et toutes les places engagées closes par
 * litige, la mission UGC passe à `closed` (jamais `completed`) et quitte les missions en cours.
 */
class CloseDisputedOutUgcMissionTest extends TestCase
{
    use BuildsPaidUgcMissions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProducer();
    }

    private function past(bool $paid): Mission
    {
        $attributes = ['date_limite_candidature' => now()->subDays(3)];

        return $paid ? $this->paidMission($attributes) : $this->productMission($attributes);
    }

    /** Place close par litige : deal annulé, argent rendu. */
    private function disputedPlace(Mission $mission): Candidature
    {
        $place = $this->place($mission, CandidatureStatus::Cancelled, ['confirmed_at' => now()->subDays(9)]);
        if ($mission->commission_ugc === null) {
            $this->entry($place, EscrowStatus::Refunded);
        }
        $this->ship($place, UgcTunnelStatus::ClosedByDispute);

        return $place;
    }

    private function complete(): void
    {
        $this->artisan('missions:complete-finished-ugc')->assertSuccessful();
    }

    /** @return array<string, array{0: bool}> */
    public static function forms(): array
    {
        return ['payante' => [true], 'produit seul' => [false]];
    }

    #[DataProvider('forms')]
    public function test_a_mission_whose_places_all_ended_in_dispute_is_closed_and_leaves_the_active_ones(bool $paid): void
    {
        $mission = $this->past($paid);
        $this->disputedPlace($mission);
        $this->disputedPlace($mission);
        $waiting = $this->place($mission, CandidatureStatus::Pending);

        $this->complete();

        $mission->refresh();
        $this->assertSame(MissionStatus::Closed, $mission->status);
        $this->assertNull($mission->closed_by_producer_at);

        // Les Faces en attente sont prévenues une fois, sans dire que le Producteur l'a fait.
        $this->complete();
        $notice = Notification::query()->where('type', 'mission_closed_pending_candidature')->sole();
        $this->assertSame($waiting->face->user->id, $notice->user_id);
        $this->assertSame('La mission « Appel UGC : coffret karité » est clôturée.', $notice->data['message']);

        $this->actingAs($this->producerUser);
        $this->assertSame([], $this->getJson('/api/v1/producer/dashboard/active-missions')->assertOk()->json('data'));
        $this->assertSame([], $this->getJson('/api/v1/producer/missions?status=active')->assertOk()->json('data'));
        $this->getJson("/api/v1/producer/missions/{$mission->uuid}")->assertOk()
            ->assertJsonPath('data.display_status', 'closed')
            ->assertJsonPath('data.display_status_label', 'Clôturée')
            ->assertJsonPath('data.summary.step', 'closed');
        $this->getJson('/api/v1/producer/missions')->assertOk()->assertJsonPath('data.0.display_status', 'closed');
    }

    /** Les deux commandes du planificateur, dans l'ordre : une place en litige avait confirmé. */
    public function test_the_publication_commission_stays_consumed(): void
    {
        $mission = $this->past(paid: false);
        $this->disputedPlace($mission);

        $this->complete();
        $this->artisan('ugc:expire-unaccepted-deals')->assertSuccessful();

        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
        $this->assertNull($mission->fresh()->commission_refunded_at);
        $this->assertSame(0, $this->balance());
    }

    /** @return array<string, array{0: \Closure(self, Mission): void}> */
    public static function stillOpen(): array
    {
        return [
            'date limite pas passée' => [function (self $t, Mission $m): void {
                $t->disputedPlace($m);
                $m->update(['date_limite_candidature' => now()->addDay()]);
            }],
            'dernier jour de candidature' => [function (self $t, Mission $m): void {
                $t->disputedPlace($m);
                $m->update(['date_limite_candidature' => Mission::businessToday()]);
            }],
            'une Face encore acceptée' => [function (self $t, Mission $m): void {
                $t->disputedPlace($m);
                $t->place($m, CandidatureStatus::Accepted);
            }],
            'un deal en cours' => [function (self $t, Mission $m): void {
                $t->disputedPlace($m);
                $t->place($m, CandidatureStatus::InProgress);
            }],
            'aucune place en litige' => [function (self $t, Mission $m): void {
                $t->place($m, CandidatureStatus::Cancelled);
            }],
        ];
    }

    /** @param  \Closure(self, Mission): void  $arrange */
    #[DataProvider('stillOpen')]
    public function test_any_other_mission_stays_published(\Closure $arrange): void
    {
        $mission = $this->past(paid: true);
        $arrange($this, $mission);

        $this->complete();

        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
    }

    public function test_a_mission_with_a_finished_deal_is_completed_not_closed(): void
    {
        $mission = $this->past(paid: true);
        $this->disputedPlace($mission);
        $done = $this->place($mission, CandidatureStatus::Completed);
        $this->entry($done, EscrowStatus::Released);
        $this->ship($done, UgcTunnelStatus::Completed);

        $this->complete();

        $this->assertSame(MissionStatus::Completed, $mission->fresh()->status);
    }

    public function test_a_closed_mission_with_a_living_deal_is_still_shown_as_in_progress(): void
    {
        $mission = $this->paidMission(['status' => MissionStatus::Closed]);
        $this->entry($this->place($mission, CandidatureStatus::Confirmed));

        $this->actingAs($this->producerUser);
        $this->getJson("/api/v1/producer/missions/{$mission->uuid}")->assertOk()
            ->assertJsonPath('data.display_status', 'in_progress')
            ->assertJsonPath('data.summary.step', 'tunnel');
        $this->getJson('/api/v1/producer/missions?status=active')->assertOk()->assertJsonCount(1, 'data');
    }
}
