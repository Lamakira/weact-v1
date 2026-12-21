<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AdminRole;
use App\Enums\PriceProofKind;
use App\Enums\UgcTunnelStatus;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\ReliabilityReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Signalements de fiabilité côté admin (#317) : la liste (ouverts d'abord) avec la valeur déclarée,
 * la preuve de prix et les photos de réception, et le classement « écart prouvé » ou « non
 * prouvé », définitif.
 */
class AdminReliabilityReportTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Storage::fake('local');
        $this->setUpDisputeParties();
        $this->admin = Admin::factory()->create(['role' => AdminRole::Admin, 'name' => 'Afi Mensah']);
    }

    public function test_the_list_shows_open_reports_first_with_their_evidence(): void
    {
        $decided = $this->reportNo('paid_mission');
        $this->travel(1)->hours();
        $older = $this->reportNo('product_booking');
        $this->travel(1)->hours();
        $newer = $this->reportNo('paid_booking');
        $this->decide($decided, 'not_proven')->assertOk();

        $response = $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/reliability-reports')->assertOk();

        $this->assertSame(
            [$older->uuid, $newer->uuid, $decided->uuid],
            array_column($response->json('data'), 'id'),
        );
        $response
            ->assertJsonPath('meta.open', 2)
            ->assertJsonPath('data.0.status', 'open')
            ->assertJsonPath('data.0.status_label', 'À classer')
            ->assertJsonPath('data.0.declared_value', 60000)
            ->assertJsonPath('data.0.answer_label', 'Non')
            ->assertJsonPath('data.0.producer.display_name', 'Nala Cosmétiques')
            ->assertJsonPath('data.0.face.display_name', $this->face->display_name)
            ->assertJsonPath('data.0.deal.kind', 'booking')
            ->assertJsonPath('data.0.deal.product_name', 'Coffret karité')
            ->assertJsonPath('data.0.deal.commission', 3000)
            ->assertJsonPath('data.0.price_proofs.0.kind', 'link')
            ->assertJsonPath('data.0.price_proofs.0.url', 'https://nala.example/tarifs')
            ->assertJsonCount(1, 'data.0.reception_photos')
            ->assertJsonPath('data.2.deal.kind', 'mission')
            ->assertJsonPath('data.2.status', 'not_proven')
            ->assertJsonPath('data.2.decided_by_name', 'Afi Mensah');
    }

    public function test_the_admin_classifies_a_report_as_proven_with_a_note(): void
    {
        $report = $this->reportNo('product_booking');
        $this->travel(2)->hours();

        $this->decide($report, 'proven', '  La facture montre 30 000 F CFA.  ')
            ->assertOk()
            ->assertJsonPath('data.status', 'proven')
            ->assertJsonPath('data.status_label', 'Écart prouvé')
            ->assertJsonPath('data.admin_note', 'La facture montre 30 000 F CFA.')
            ->assertJsonPath('data.decided_at', now()->toIso8601String());

        $this->assertDatabaseHas('reliability_reports', [
            'id' => $report->id,
            'status' => 'proven',
            'decided_at' => now(),
            'decided_by' => $this->admin->id,
            'admin_note' => 'La facture montre 30 000 F CFA.',
        ]);
    }

    public function test_the_note_is_optional(): void
    {
        $report = $this->reportNo('paid_mission');

        $this->decide($report, 'not_proven')->assertOk()->assertJsonPath('data.admin_note', null);

        $this->assertDatabaseHas('reliability_reports', ['id' => $report->id, 'status' => 'not_proven', 'decided_by' => $this->admin->id]);
    }

    public function test_classifying_never_touches_the_deal(): void
    {
        /** @var Booking $deal */
        $deal = $this->makeNewRegimeShippedDeal('paid_booking');
        $report = $this->confirmNo($deal);

        $this->decide($report, 'proven')->assertOk();

        $deal->refresh();
        $this->assertSame(UgcTunnelStatus::Received, $deal->shipment->tunnel_status);
        $this->assertNull($deal->commission_refunded_at);
        $this->assertSame('locked', $deal->escrowTransaction->getRawOriginal('status'));
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
    }

    public function test_a_decision_is_final(): void
    {
        $report = $this->reportNo('product_booking');
        $this->decide($report, 'proven', 'Facture à 30 000 F CFA.')->assertOk();
        $other = Admin::factory()->create(['role' => AdminRole::SuperAdmin]);

        $this->actingAs($other)
            ->postJson("/api/v1/admin/ugc/reliability-reports/{$report->uuid}/decide", ['status' => 'not_proven'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'CONFLICT')
            ->assertJsonPath('error.message', 'Ce signalement est déjà classé « Écart prouvé » par Afi Mensah. Votre décision n\'a pas été enregistrée.');

        $this->assertDatabaseHas('reliability_reports', [
            'id' => $report->id,
            'status' => 'proven',
            'decided_by' => $this->admin->id,
            'admin_note' => 'Facture à 30 000 F CFA.',
        ]);
    }

    public function test_only_the_two_conclusions_are_accepted(): void
    {
        $report = $this->reportNo('product_booking');

        $this->decide($report, 'open')->assertStatus(422)->assertJsonValidationErrors(['status' => 'Choisissez « Écart prouvé » ou « Écart non prouvé ».']);
        $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/ugc/reliability-reports/{$report->uuid}/decide", ['status' => 'proven', 'note' => str_repeat('a', 1001)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['note']);

        $this->assertDatabaseHas('reliability_reports', ['id' => $report->id, 'status' => 'open']);
    }

    public function test_only_admins_reach_the_reports(): void
    {
        $report = $this->reportNo('product_booking');
        $editor = Admin::factory()->create(['role' => AdminRole::Editor]);

        foreach ([$editor, $this->producerUser, $this->faceUser] as $user) {
            $this->actingAs($user);
            $this->getJson('/api/v1/admin/ugc/reliability-reports')->assertForbidden();
            $this->postJson("/api/v1/admin/ugc/reliability-reports/{$report->uuid}/decide", ['status' => 'proven'])->assertForbidden();
        }

        $this->assertDatabaseHas('reliability_reports', ['id' => $report->id, 'status' => 'open']);
    }

    private function decide(ReliabilityReport $report, string $status, ?string $note = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->postJson(
            "/api/v1/admin/ugc/reliability-reports/{$report->uuid}/decide",
            [
                'status' => $status,
                // #318 : un écart prouvé porte la valeur réelle ; égale à la valeur déclarée, pas de complément.
                ...($status === 'proven' ? ['actual_value' => 60000] : []),
                ...($note === null ? [] : ['note' => $note]),
            ],
        );
    }

    /** Un deal du nouveau régime, avec une preuve de prix (lien), où la Face répond « Non ». */
    private function reportNo(string $form): ReliabilityReport
    {
        return $this->confirmNo($this->makeNewRegimeShippedDeal($form));
    }

    private function makeNewRegimeShippedDeal(string $form): Booking|Candidature
    {
        $deal = $this->makeShippedDeal($form);
        $owner = $deal instanceof Booking ? $deal : $deal->mission;
        $owner->update(['price_proof_required' => true]);
        $owner->priceProofs()->create(['kind' => PriceProofKind::Link, 'url' => 'https://nala.example/tarifs']);

        return $deal;
    }

    private function confirmNo(Booking|Candidature $deal): ReliabilityReport
    {
        $this->actingAs($this->faceUser)->post(
            "/api/v1/face/shipments/{$deal->shipment()->first()->uuid}/confirm-receipt",
            ['reception_photos' => [UploadedFile::fake()->image('coffret.jpg')], 'value_answer' => 'no'],
            ['Accept' => 'application/json'],
        )->assertOk();

        return ReliabilityReport::query()->where('owner_type', $deal::class)->where('owner_id', $deal->id)->sole();
    }
}
