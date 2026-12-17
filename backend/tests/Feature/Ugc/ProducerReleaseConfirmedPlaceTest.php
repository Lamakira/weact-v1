<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\CompensationType;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Models\Candidature;
use App\Services\PlatformRevenueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ImageContract\Concerns\BuildsImageContracts;
use Tests\Feature\Ugc\Concerns\BuildsPaidUgcMissions;
use Tests\TestCase;

/** « Libérer la place » reste possible jusqu'à l'envoi du produit, même après la confirmation de la Face (#299). */
class ProducerReleaseConfirmedPlaceTest extends TestCase
{
    use BuildsImageContracts;
    use BuildsPaidUgcMissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProducer();
    }

    public function test_a_confirmed_paid_place_gives_back_36000_once_and_weact_keeps_8000(): void
    {
        $mission = $this->paidMission(['nombre_faces_voulu' => 1, 'status' => MissionStatus::Closed]);
        $place = $this->place($mission, CandidatureStatus::Confirmed);
        $entry = $this->entry($place);

        $this->release($place)->assertOk()->assertJsonPath('data.candidature_status', 'cancelled');
        $this->release($place)->assertStatus(400);

        $this->assertSame(36000, $this->balance());
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertSame(EscrowStatus::Refunded, $entry->fresh()->escrow_status);
        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertNotNull($place->fresh()->confirmed_at, 'La confirmation reste tracée.');
        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
        $this->assertSame(8000, app(PlatformRevenueService::class)->fromMissions());
        $this->assertDatabaseHas('notifications', [
            'user_id' => $place->face->user->id, 'type' => 'mission_candidature_slot_released',
        ]);
    }

    public function test_a_confirmed_product_only_place_is_cancelled_without_any_money(): void
    {
        $mission = $this->productMission();
        $place = $this->place($mission, CandidatureStatus::Confirmed);

        $this->release($place)->assertOk();

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertSame(0, $this->balance());
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertNull($mission->fresh()->commission_refunded_at);
        $this->assertDatabaseHas('notifications', ['type' => 'mission_candidature_slot_released']);
    }

    /** @return array<string, array{0: CompensationType}> */
    public static function compensations(): array
    {
        return ['payante' => [CompensationType::Hybrid], 'produit seul' => [CompensationType::Product]];
    }

    #[DataProvider('compensations')]
    public function test_the_signed_image_contract_is_cancelled(CompensationType $compensation): void
    {
        $this->setUpParties();
        [, $candidature] = $this->ugcMissionWithAcceptedFace($compensation);
        $contract = $this->makeCandidatureContract($candidature);
        $candidature->update(['status' => CandidatureStatus::Confirmed, 'confirmed_at' => now()]);

        $this->release($candidature)->assertOk();

        $this->assertNotNull($contract->fresh()->voided_at);
        $this->assertNull($contract->fresh()->effective_at);
    }

    /** @return array<string, array{0: CandidatureStatus}> */
    public static function shippedStatuses(): array
    {
        return ['confirmée' => [CandidatureStatus::Confirmed], 'en cours' => [CandidatureStatus::InProgress]];
    }

    #[DataProvider('shippedStatuses')]
    public function test_a_place_whose_product_was_shipped_is_refused(CandidatureStatus $status): void
    {
        $place = $this->place($this->paidMission(), $status);
        $entry = $this->entry($place);
        $this->ship($place);

        $this->release($place)->assertStatus(400)->assertJsonPath('error.code', 'INVALID_STATUS');

        $this->assertSame($status, $place->fresh()->status);
        $this->assertSame(EscrowStatus::Locked, $entry->fresh()->escrow_status);
        $this->assertSame(0, $this->balance());
    }

    // --- Ce que la fenêtre annonce avant le clic ---

    public function test_the_amounts_shown_before_come_from_the_server(): void
    {
        $mission = $this->paidMission(['nombre_faces_voulu' => 1, 'status' => MissionStatus::Closed]);
        $this->entry($this->place($mission, CandidatureStatus::Confirmed));

        $this->assertSame([
            'reopens_mission' => true,
            'amounts' => ['paid' => 44000, 'refunded' => 36000, 'kept' => 8000],
        ], $this->announced($mission->uuid));
    }

    public function test_a_product_only_place_announces_no_amount(): void
    {
        $mission = $this->productMission();
        $this->place($mission, CandidatureStatus::Confirmed);

        $this->assertSame(['reopens_mission' => false, 'amounts' => null], $this->announced($mission->uuid));
    }

    public function test_a_full_mission_past_its_deadline_does_not_announce_a_reopening(): void
    {
        $mission = $this->productMission([
            'nombre_faces_voulu' => 1, 'status' => MissionStatus::Closed, 'date_limite_candidature' => now()->subDays(2),
        ]);
        $this->place($mission, CandidatureStatus::Accepted);

        $this->assertFalse($this->announced($mission->uuid)['reopens_mission']);
    }

    /** @return array<string, array{0: CandidatureStatus, 1: bool}> */
    public static function notReleasable(): array
    {
        return [
            'en attente' => [CandidatureStatus::Pending, false],
            'annulée' => [CandidatureStatus::Cancelled, false],
            'produit envoyé' => [CandidatureStatus::Confirmed, true],
        ];
    }

    #[DataProvider('notReleasable')]
    public function test_a_place_the_server_would_refuse_announces_nothing(CandidatureStatus $status, bool $shipped): void
    {
        $mission = $this->paidMission();
        $place = $this->place($mission, $status);
        if ($shipped) {
            $this->ship($place);
        }

        $this->assertNull($this->announced($mission->uuid));
    }

    public function test_the_candidatures_list_does_not_query_per_place(): void
    {
        $mission = $this->paidMission(['nombre_faces_voulu' => 10]);
        $this->entry($this->place($mission, CandidatureStatus::Confirmed));
        $count = function () use ($mission): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->announced($mission->uuid);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $small = $count();
        for ($i = 0; $i < 4; $i++) {
            $this->entry($this->place($mission, CandidatureStatus::Confirmed));
        }

        $this->assertSame($small, $count());
    }

    /** @return array<string, mixed>|null */
    private function announced(string $missionUuid): ?array
    {
        return $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/missions/{$missionUuid}/candidatures")
            ->assertOk()
            ->json('data.0.release');
    }

    private function release(Candidature $candidature): TestResponse
    {
        return $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$candidature->uuid}/release");
    }
}
