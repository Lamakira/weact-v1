<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Pendant un signalement « produit abîmé » ou « prestation non assurée », la Face n'a rien à faire : la
 * liste « À traiter », les compteurs et la file « À faire » se taisent ensemble, et reparlent ensemble
 * une fois le signalement retiré.
 */
class UgcFaceNothingToDoDuringDisputeTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2026-12-27 10:00:00');
        $this->setUpDisputeParties();
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_damaged_product_report_leaves_no_video_to_send(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $this->assertFaceHasToAct($deal, videos: 1, dashboard: 1);

        $this->reportDamagedProduct($deal)->assertCreated();
        $this->assertFaceHasToAct($deal, videos: 0, dashboard: 0);

        $dispute = $deal->ugcDisputes()->sole();
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/disputes/{$dispute->uuid}/withdraw")->assertOk();
        $this->assertFaceHasToAct($deal, videos: 1, dashboard: 1);
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_report_about_the_avis_stage_leaves_no_video_to_send_either(string $form): void
    {
        $deal = $this->makeReceivedDeal($form, ['tunnel_status' => UgcTunnelStatus::AvisPending, 'deadlines_paused_at' => now()]);

        $this->assertFaceHasToAct($deal, videos: 0, dashboard: 0);
    }

    public function test_an_unprovided_prestation_report_leaves_no_visit_to_confirm(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $this->assertFaceHasToAct($deal, videos: 0, dashboard: 0, toProcess: 1);

        $dispute = $this->makeDispute($deal, UgcDisputeType::PrestationNotProvided);
        $this->assertFaceHasToAct($deal, videos: 0, dashboard: 0, toProcess: 0);

        $dispute->update(['status' => UgcDisputeStatus::Withdrawn]);
        $this->assertFaceHasToAct($deal, videos: 0, dashboard: 0, toProcess: 1);
    }

    /**
     * Les quatre lecteurs de la même règle : filtre de la liste, drapeau de la ligne, compteurs, file « À faire ».
     */
    private function assertFaceHasToAct(Booking|Candidature $deal, int $videos, int $dashboard, ?int $toProcess = null): void
    {
        $toProcess ??= $videos;
        $isBooking = $deal instanceof Booking;
        $this->actingAs($this->faceUser);

        $this->getJson($isBooking ? '/api/v1/bookings?status=to_process' : '/api/v1/face/candidatures?status=to_process')
            ->assertOk()
            ->assertJsonCount($toProcess, 'data');
        if ($isBooking) {
            $this->getJson('/api/v1/bookings')->assertOk()->assertJsonPath('data.0.requires_my_action', $toProcess === 1);
        }
        $this->getJson('/api/v1/me/action-counts')
            ->assertOk()
            ->assertJsonPath('data.livrables', $videos)
            ->assertJsonPath('data.'.($isBooking ? 'bookings' : 'candidatures'), $toProcess);

        $todo = $this->getJson('/api/v1/face/dashboard/todo')->assertOk()->json('data');
        $this->assertCount($dashboard, array_filter($todo, fn (array $item): bool => $item['type'] === 'ugc_deliverable'));
    }
}
