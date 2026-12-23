<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use App\Models\Candidature;
use App\Models\MissionPayment;
use App\Services\FedapayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * La sélection payée d'une mission à tournage ne s'ouvre pas sur une mission UGC : ses places se paient une
 * par une et ne deviennent jamais « en cours », un statut que l'adresse, l'absence et le passage ignorent.
 */
class UgcMissionCashSelectionTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function ugcMissions(): array
    {
        $product = ['ugc_nature' => 'product', 'prestation_location' => null, 'prestation_address' => null, 'validity_starts_on' => null, 'validity_ends_on' => null];

        return [
            'prestation seule' => ['prestation_only', []],
            'prestation payante' => ['paid_prestation', []],
            'produit seul' => ['prestation_only', $product],
            'produit payant' => ['paid_prestation', $product],
        ];
    }

    /** @param  array<string, mixed>  $columns */
    #[DataProvider('ugcMissions')]
    public function test_a_ugc_mission_never_opens_the_paid_selection_of_a_shooting(string $form, array $columns): void
    {
        $this->travelTo('2026-12-22 10:00:00');
        $this->setUpDisputeParties();
        $this->mock(FedapayService::class)->shouldNotReceive('initiatePaymentForMission');
        $mission = $this->makePrestationMission($form, $this->producer, $columns);
        $candidature = Candidature::create(['face_id' => $this->face->id, 'mission_id' => $mission->id, 'status' => CandidatureStatus::Pending]);

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/missions/{$mission->uuid}/confirm-selection", ['candidature_ids' => [$candidature->uuid]])
            ->assertUnprocessable();

        $this->assertSame(MissionStatus::Published, $mission->refresh()->status);
        $this->assertSame(CandidatureStatus::Pending, $candidature->refresh()->status);
        $this->assertSame(0, MissionPayment::count());
    }
}
