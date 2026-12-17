<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcRefundReason;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\User;
use App\Services\Account\ManualRefundLedger;
use App\Services\PlatformRevenueService;
use App\Services\Ugc\UgcRefundService;
use App\Support\CandidatureConfirmationBackfill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ImageContract\Concerns\BuildsImageContracts;
use Tests\Feature\Ugc\Concerns\BuildsPaidUgcMissions;
use Tests\TestCase;

/**
 * Commission de publication d'une mission produit seul (#299) : rendue à la date limite si aucune
 * Face n'a confirmé, que la mission soit publiée ou clôturée ; gardée dès qu'une Face a confirmé,
 * même si sa place est libérée ensuite.
 */
class UgcCommissionAfterClosureTest extends TestCase
{
    use BuildsImageContracts;
    use BuildsPaidUgcMissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->setUpProducer();
    }

    public function test_a_mission_closed_by_hand_gives_its_commission_back_once_at_the_deadline(): void
    {
        $mission = $this->productMission();
        $this->close($mission);

        $this->sweep();
        $this->assertKept($mission, MissionStatus::Closed);

        $this->travelPastDeadline();
        $this->sweep();
        $this->sweep();

        $this->assertGivenBack($mission);
    }

    public function test_a_mission_closed_then_reopened_waits_for_its_deadline(): void
    {
        $mission = $this->productMission();
        $this->close($mission);
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/missions/{$mission->uuid}/reopen")->assertOk();

        $this->sweep();
        $this->assertKept($mission, MissionStatus::Published);

        $this->travelPastDeadline();
        $this->sweep();
        $this->assertGivenBack($mission);
    }

    /** @return array<string, array{0: bool}> */
    public static function closures(): array
    {
        return ['mission ouverte' => [false], 'mission clôturée' => [true]];
    }

    #[DataProvider('closures')]
    public function test_a_confirmed_then_released_place_keeps_the_commission(bool $closed): void
    {
        $mission = $this->productMission();
        $place = $this->confirm($this->place($mission, CandidatureStatus::Accepted));
        $this->release($place);
        if ($closed) {
            $this->close($mission);
        }

        $this->travelPastDeadline();
        $this->sweep();

        $this->assertKept($mission, $closed ? MissionStatus::Closed : MissionStatus::Published);
        $this->assertFalse(app(UgcRefundService::class)->closeMissionPastDeadlineWithoutEngagement($mission), 'Relu sous verrou.');
    }

    #[DataProvider('closures')]
    public function test_a_place_released_before_any_confirmation_gives_the_commission_back(bool $closed): void
    {
        $mission = $this->productMission();
        $this->release($this->place($mission, CandidatureStatus::Accepted));
        if ($closed) {
            $this->close($mission);
        }

        $this->travelPastDeadline();
        $this->sweep();

        $this->assertGivenBack($mission);
    }

    public function test_a_full_mission_waits_for_its_accepted_faces_then_gives_the_commission_back(): void
    {
        $mission = $this->productMission(['nombre_faces_voulu' => 2, 'status' => MissionStatus::Closed]);
        $first = $this->place($mission, CandidatureStatus::Accepted, ['accepted_at' => now()->addDays(14)]);
        $second = $this->place($mission, CandidatureStatus::Accepted, ['accepted_at' => now()->addDays(14)]);

        $this->travelPastDeadline();
        $this->sweep();
        $this->assertKept($mission, MissionStatus::Closed);

        $this->travel(5)->days();
        $this->artisan('ugc:expire-unreconfirmed-candidatures')->assertSuccessful();
        $this->assertSame(CandidatureStatus::Cancelled, $first->fresh()->status);
        $this->assertSame(CandidatureStatus::Cancelled, $second->fresh()->status);
        $this->sweep();

        $this->assertGivenBack($mission);
    }

    public function test_a_closed_mission_whose_place_ended_in_a_dispute_keeps_its_commission(): void
    {
        $mission = $this->productMission(['status' => MissionStatus::Closed]);
        $this->ship($this->place($mission, CandidatureStatus::Cancelled), UgcTunnelStatus::ClosedByDispute);

        $this->travelPastDeadline();
        $this->sweep();

        $this->assertKept($mission, MissionStatus::Closed);
    }

    public function test_the_locked_check_refuses_a_closed_mission_before_its_deadline(): void
    {
        $mission = $this->productMission(['status' => MissionStatus::Closed]);

        $this->assertFalse(app(UgcRefundService::class)->closeMissionPastDeadlineWithoutEngagement($mission));
        $this->assertKept($mission, MissionStatus::Closed);
    }

    /** Une mission clôturée n'empêche pas de supprimer son compte : l'argent dû est noté pour l'admin. */
    public function test_a_deleted_producer_is_never_credited_and_the_admin_is_told_once(): void
    {
        $mission = $this->productMission(['status' => MissionStatus::Closed, 'fedapay_transaction_id' => 910]);
        $this->producerUser->update(['email' => User::anonymizedEmailFor($this->producerUser->id)]);
        $this->travelPastDeadline();
        $this->assertSame(2500, app(PlatformRevenueService::class)->fromMissions());
        Log::spy();

        $this->sweep();

        $this->assertSame(0, app(PlatformRevenueService::class)->fromMissions(), 'Argent à rendre, plus un revenu.');
        $this->assertNotNull($mission->fresh()->commission_refund_requested_at);
        $this->assertSame(UgcRefundReason::MissionDeadlineExpired, $mission->fresh()->commission_refund_reason);
        $this->artisan('ugc:expire-unaccepted-deals')->expectsOutputToContain('Found 0 UGC mission(s)')->assertSuccessful();

        $this->assertSame(0, $this->balance());
        $this->assertNull($mission->fresh()->commission_refunded_at);
        $due = FinancialEvent::query()->sole();
        $this->assertSame(['manual_refund_due', 2500, '910'], [$due->status, (int) $due->amount, $due->fedapay_ref]);
        Log::shouldHaveReceived('critical')->once();
    }

    /** Sans transaction FedaPay connue, l'alerte dit quoi rendre et la ligne se clôture quand même. */
    public function test_a_commission_due_without_a_known_transaction_can_still_be_settled(): void
    {
        $mission = $this->productMission(['status' => MissionStatus::Closed, 'fedapay_transaction_id' => null]);
        $this->producerUser->update(['email' => User::anonymizedEmailFor($this->producerUser->id)]);
        $this->travelPastDeadline();
        Log::spy();

        $this->sweep();

        $key = "mission-{$mission->id}";
        $this->assertSame($key, FinancialEvent::query()->sole()->fedapay_ref);
        Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'sans transaction FedaPay connue')
            && $context['ligne_a_cloturer'] === $key && $context['mission_id'] === $mission->id && ! array_key_exists('transaction_fedapay', $context));
        $this->assertTrue(app(ManualRefundLedger::class)->markRefunded($key));
        $this->assertSame(1, FinancialEvent::query()->where('status', 'manual_refund_done')->count());
    }

    /** Une mission clôturée reste en base : une anomalie ne doit pas alerter à chaque passage horaire. */
    public function test_a_closed_mission_without_a_creditable_commission_does_not_alert_every_hour(): void
    {
        $this->productMission(['status' => MissionStatus::Closed, 'commission_ugc' => 0]);
        $this->travelPastDeadline();
        Log::spy();

        $this->sweep();

        Log::shouldNotHaveReceived('critical');
    }

    // --- Ce que la fenêtre « Clôturer » annonce ---

    /** @return array<string, array{0: CandidatureStatus|null, 1: bool}> */
    public static function closingTexts(): array
    {
        return [
            'aucune Face' => [null, false],
            'acceptée, sans réponse' => [CandidatureStatus::Accepted, false],
            'confirmée' => [CandidatureStatus::Confirmed, true],
        ];
    }

    #[DataProvider('closingTexts')]
    public function test_the_closing_dialog_reads_the_commission_from_the_server(?CandidatureStatus $status, bool $confirmed): void
    {
        $mission = $this->productMission(['date_limite_candidature' => '2099-12-20']);
        if ($status !== null) {
            $this->place($mission, $status);
        }
        $expected = ['amount' => 2500, 'deadline' => '2099-12-20', 'face_confirmed' => $confirmed];

        $this->actingAs($this->producerUser)->getJson('/api/v1/producer/missions')->assertJsonPath('data.0.publication_commission', $expected);
        $this->getJson("/api/v1/producer/missions/{$mission->uuid}")->assertJsonPath('data.publication_commission', $expected);
    }

    public function test_a_confirmed_then_released_place_still_counts_as_a_confirmation(): void
    {
        $mission = $this->productMission();
        $this->place($mission, CandidatureStatus::Cancelled, ['confirmed_at' => now()]);

        $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$mission->uuid}")
            ->assertJsonPath('data.publication_commission.face_confirmed', true);
    }

    public function test_nothing_is_announced_without_a_commission_to_give_back(): void
    {
        foreach ([$this->paidMission(), $this->productMission(['commission_refunded_at' => now()]), $this->productMission(['date_limite_candidature' => now()->subDays(2)])] as $mission) {
            $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$mission->uuid}")
                ->assertJsonPath('data.publication_commission', null);
        }
    }

    // --- confirmed_at ---

    public function test_the_backfill_dates_every_proven_confirmation_and_can_be_replayed(): void
    {
        $this->setUpParties();
        $mission = $this->productMission(['nombre_faces_voulu' => 10]);
        $old = fn (CandidatureStatus $status): Candidature => $this->place($mission, $status, ['confirmed_at' => null]);

        $confirmed = $old(CandidatureStatus::Confirmed);
        $shipped = $old(CandidatureStatus::Cancelled);
        $this->ship($shipped)->update(['shipped_at' => '2026-11-03 09:00:00']);
        $signed = $old(CandidatureStatus::Cancelled);
        $this->ship($signed);
        $this->makeCandidatureContract($signed, ['face_signed_at' => '2026-11-02 08:00:00', 'voided_at' => now()]);
        $never = [$old(CandidatureStatus::Accepted), $old(CandidatureStatus::Cancelled), $old(CandidatureStatus::Pending)];
        $classic = Candidature::factory()->create([
            'mission_id' => Mission::factory()->create(['type_mission' => 'publicite'])->id, 'status' => CandidatureStatus::Confirmed,
        ]);
        DB::table('candidatures')->where('id', $confirmed->id)->update(['updated_at' => '2026-11-01 07:00:00']);

        $this->assertSame(3, CandidatureConfirmationBackfill::run(chunk: 2));
        $this->assertSame(0, CandidatureConfirmationBackfill::run());

        $this->assertSame('2026-11-01 07:00:00', $confirmed->fresh()->confirmed_at->toDateTimeString());
        $this->assertSame('2026-11-01 07:00:00', $confirmed->fresh()->updated_at->toDateTimeString());
        $this->assertSame('2026-11-03 09:00:00', $shipped->fresh()->confirmed_at->toDateTimeString());
        $this->assertSame('2026-11-02 08:00:00', $signed->fresh()->confirmed_at->toDateTimeString());
        foreach ([...$never, $classic] as $candidature) {
            $this->assertNull($candidature->fresh()->confirmed_at);
        }
    }

    private function confirm(Candidature $place): Candidature
    {
        config(['image_contracts.enabled' => false]);
        $this->actingAs($place->face->user)
            ->postJson("/api/v1/face/candidatures/{$place->uuid}/reconfirm")
            ->assertOk();
        $this->assertNotNull($place->fresh()->confirmed_at);

        return $place->fresh();
    }

    private function release(Candidature $place): void
    {
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/release")->assertOk();
    }

    private function close(Mission $mission): void
    {
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/missions/{$mission->uuid}/close")->assertOk();
    }

    private function travelPastDeadline(): void
    {
        $this->travel(16)->days();
    }

    private function sweep(): void
    {
        $this->artisan('ugc:expire-unaccepted-deals')->assertSuccessful();
    }

    private function assertKept(Mission $mission, MissionStatus $status): void
    {
        $this->assertSame($status, $mission->fresh()->status);
        $this->assertNull($mission->fresh()->commission_refunded_at);
        $this->assertSame(0, $this->balance());
    }

    private function assertGivenBack(Mission $mission): void
    {
        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
        $this->assertNotNull($mission->fresh()->commission_refunded_at);
        $this->assertSame(2500, $this->balance());
        $this->assertDatabaseCount('wallet_transactions', 1);
    }
}
