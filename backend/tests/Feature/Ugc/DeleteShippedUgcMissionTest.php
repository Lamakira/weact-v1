<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\Mission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsDeletableUgcMissions;
use Tests\Feature\Ugc\Concerns\BuildsUgcShipments;
use Tests\TestCase;

/**
 * Dès l'envoi du produit, le Producteur ne peut plus supprimer sa mission UGC : la suppression lui
 * rendait le séquestre de la Face et effaçait le deal en cours. Avant l'envoi, rien ne change.
 */
class DeleteShippedUgcMissionTest extends TestCase
{
    use BuildsDeletableUgcMissions, BuildsUgcShipments, RefreshDatabase;

    private User $producerUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->producerUser = $this->makeProducerUser();
    }

    /** @return array<string, array{0: UgcTunnelStatus}> */
    public static function tunnelStatuses(): array
    {
        return [
            'produit expédié' => [UgcTunnelStatus::Shipped],
            'produit reçu' => [UgcTunnelStatus::Received],
            'vidéo déposée' => [UgcTunnelStatus::UnboxingInReview],
        ];
    }

    #[DataProvider('tunnelStatuses')]
    public function test_hybrid_mission_is_not_deletable_once_the_product_is_shipped(UgcTunnelStatus $tunnelStatus): void
    {
        $mission = $this->makeHybridMission($this->producerUser);
        $candidature = $this->makeConfirmedCandidature($mission);
        $this->lockEscrow($candidature);
        $this->makeShippedShipment($candidature)->update(['tunnel_status' => $tunnelStatus]);

        $response = $this->deleteMission($mission);

        $this->assertEscrowUntouched($candidature);
        $this->assertDeletionRefused($response, $mission, $candidature);
    }

    public function test_full_mission_reopened_by_adding_places_is_not_deletable_once_shipped(): void
    {
        $mission = $this->makeHybridMission($this->producerUser, [
            'status' => MissionStatus::Closed,
            'nombre_faces_voulu' => 1,
        ]);
        $candidature = $this->makeConfirmedCandidature($mission);
        $this->lockEscrow($candidature);
        $this->makeShippedShipment($candidature);

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/missions/{$mission->uuid}/add-places", ['places' => 1])
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        $response = $this->deleteMission($mission);

        $this->assertEscrowUntouched($candidature);
        $this->assertDeletionRefused($response, $mission, $candidature);
    }

    public function test_closed_mission_reopened_by_the_producer_is_not_deletable_once_shipped(): void
    {
        $mission = $this->makeHybridMission($this->producerUser, ['status' => MissionStatus::Closed]);
        $candidature = $this->makeConfirmedCandidature($mission);
        $this->lockEscrow($candidature);
        $this->makeShippedShipment($candidature);

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/missions/{$mission->uuid}/reopen")
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        $response = $this->deleteMission($mission);

        $this->assertEscrowUntouched($candidature);
        $this->assertDeletionRefused($response, $mission, $candidature);
    }

    public function test_product_only_mission_is_not_deletable_once_the_product_is_shipped(): void
    {
        $mission = $this->makeProductOnlyMission($this->producerUser);
        $candidature = $this->makeConfirmedCandidature($mission);
        $this->makeShippedShipment($candidature);

        $this->assertDeletionRefused($this->deleteMission($mission), $mission, $candidature);
    }

    public function test_hybrid_mission_stays_deletable_and_refunded_before_any_shipment(): void
    {
        $mission = $this->makeHybridMission($this->producerUser);
        $candidature = $this->makeConfirmedCandidature($mission);
        $this->lockEscrow($candidature);
        $before = (int) $this->producerUser->fresh()->balance;

        $this->deleteMission($mission)->assertOk();

        $this->assertDatabaseMissing('missions', ['id' => $mission->id]);
        $this->assertDatabaseMissing('candidatures', ['id' => $candidature->id]);
        $this->assertSame($before + self::ESCROW_NET, (int) $this->producerUser->fresh()->balance);
    }

    public function test_shipment_of_a_cancelled_candidature_does_not_block_the_deletion(): void
    {
        $mission = $this->makeProductOnlyMission($this->producerUser);
        $candidature = $this->makeConfirmedCandidature($mission);
        $this->makeShippedShipment($candidature);
        $candidature->update(['status' => CandidatureStatus::Cancelled]);

        $this->deleteMission($mission)->assertOk();

        $this->assertDatabaseMissing('missions', ['id' => $mission->id]);
        $this->assertDatabaseCount('shipments', 0);
    }

    private function deleteMission(Mission $mission): TestResponse
    {
        return $this->actingAs($this->producerUser)->deleteJson("/api/v1/producer/missions/{$mission->uuid}");
    }

    private function assertDeletionRefused(TestResponse $response, Mission $mission, Candidature $candidature): void
    {
        $response->assertStatus(422)
            ->assertJsonPath('error.details.mission.0', self::REFUSAL)
            // Message générique : c'est ce qui fait afficher le détail par le front (formatApiError).
            ->assertJsonPath('error.message', 'Les données fournies ne sont pas valides');

        $this->assertDatabaseHas('missions', ['id' => $mission->id, 'status' => MissionStatus::Published->value]);
        $this->assertDatabaseHas('candidatures', ['id' => $candidature->id, 'status' => CandidatureStatus::Confirmed->value]);
        $this->assertDatabaseHas('shipments', ['owner_type' => Candidature::class, 'owner_id' => $candidature->id]);
        $this->assertDatabaseMissing('notifications', ['type' => 'mission_deleted_candidature_cancelled']);
    }

    private function assertEscrowUntouched(Candidature $candidature): void
    {
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance, 'Le séquestre de la Face a été rendu au Producteur.');
        $this->assertDatabaseHas('mission_payment_candidatures', [
            'candidature_id' => $candidature->id,
            'escrow_status' => EscrowStatus::Locked->value,
        ]);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }
}
