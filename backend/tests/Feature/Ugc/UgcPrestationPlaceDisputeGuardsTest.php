<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Models\Admin;
use App\Models\Candidature;
use App\Models\Notification;
use App\Models\UgcDispute;
use App\Models\WalletTransaction;
use App\Services\PlatformRevenueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\Feature\Ugc\Concerns\DispatchesFedapayWebhooks;
use Tests\Feature\Ugc\Concerns\WalksPrestationPlaces;
use Tests\TestCase;

/**
 * Ce qu'un litige ouvert retient sur une place prestation (#340) : paiement de la Face, renoncement,
 * libération, suppression de compte. Le parcours passe par les routes : 44 000 payés, 36 000 de séquestre,
 * 8 000 pour WeAct. L'absence est prouvée dans AdminUgcPrestationPlaceDisputeTest, le passage dans
 * UgcPrestationPlaceVisitTest.
 */
class UgcPrestationPlaceDisputeGuardsTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use DispatchesFedapayWebhooks;
    use RefreshDatabase;
    use WalksPrestationPlaces;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 10:00:00');
        Storage::fake('local');
        Storage::fake('public');
        Mail::fake();
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
        $this->subscribeFace();
        $this->producer->update(['agency_name' => 'Spa Lumière']);
    }

    // ---------------------------------------------------------------- Paiement de la Face

    /** Avis validé, Face payée 36 000 : le deal est fini, plus rien ne se signale ni ne se reprend. */
    public function test_a_false_visit_is_refused_once_the_face_is_paid(): void
    {
        $place = $this->placeWithBothVideosSent();
        $this->reviewVideo($this->video($place, 'avis'))->assertOk();
        $this->assertBalances(producer: 0, face: 36000);
        $this->assertSame(8000, $this->revenue());

        $this->falseVisit($place)
            ->assertUnprocessable()
            ->assertJsonPath('error.blocked_reason', 'deal_ended');

        $this->assertDatabaseCount('ugc_disputes', 0);
        $this->assertBalances(producer: 0, face: 36000);
        $this->assertSame([36000], $this->credits());
        $this->assertSame(8000, $this->revenue());
    }

    /** Première vidéo déjà validée : elle est retirée, 44 000 rendus une fois, la Face jamais payée. */
    public function test_a_false_visit_reported_after_a_validated_video_gives_the_money_back_once(): void
    {
        $place = $this->placeWithBothVideosSent();
        $this->falseVisit($place)->assertCreated();
        $this->reviewVideo($this->video($place, 'avis'))->assertUnprocessable();
        $this->assertSame([], $this->credits());

        $dispute = UgcDispute::query()->sole();
        $this->resolve($dispute, $this->option('favor_producer')['refund_amount'])->assertOk();
        $this->assertSame(44000, $dispute->fresh()->refunded_amount);
        $this->reviewVideo($this->video($place, 'avis'))->assertUnprocessable();
        $this->falseVisit($place)->assertUnprocessable();

        $this->assertSame([44000], $this->credits());
        $this->assertBalances(producer: 44000, face: 0);
        $this->assertSame(0, $this->revenue());
        $this->assertNotNull($place->deliverables()->where('kind', 'unboxing')->sole()->withdrawn_at);
    }

    /** La Face a raison : l'avis se valide de nouveau, elle est payée une fois et WeAct garde sa part. */
    public function test_the_face_is_paid_once_after_a_false_visit_she_won(): void
    {
        $place = $this->placeWithBothVideosSent();
        $this->falseVisit($place)->assertCreated();
        $this->resolve(UgcDispute::query()->sole(), 0, 'favor_face')->assertOk();

        $this->reviewVideo($this->video($place, 'avis'))->assertOk();
        $this->reviewVideo($this->video($place, 'avis'))->assertUnprocessable();

        $this->assertSame([36000], $this->credits());
        $this->assertBalances(producer: 0, face: 36000);
        $this->assertSame(8000, $this->revenue());
        $this->assertSame(CandidatureStatus::Completed, $place->fresh()->status);
    }

    // ---------------------------------------------------------------- Renoncement et libération

    #[DataProvider('prestationPlaceForms')]
    public function test_a_reported_place_is_neither_renounced_nor_released(string $form): void
    {
        $place = $this->confirmedPlace($form);
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/candidatures/{$place->uuid}/disputes/not-provided", [
            'reason' => 'producer_unreachable', 'message' => 'Trois créneaux proposés, sans réponse.',
        ])->assertCreated();

        $this->actingAs($this->faceUser)->postJson("/api/v1/face/candidatures/{$place->uuid}/renounce")
            ->assertUnprocessable()
            ->assertJsonPath('error.message', "Un litige est ouvert sur cette place\u{00A0}: vous ne pouvez pas y renoncer avant sa fin.");
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/release")
            ->assertStatus(400)
            ->assertJsonPath('error.message', "Un litige est ouvert sur cette place\u{00A0}: elle ne peut pas être libérée avant sa fin.");
        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);

        // Signalement retiré : les deux redeviennent possibles.
        $dispute = UgcDispute::query()->sole();
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/disputes/{$dispute->uuid}/withdraw")->assertOk();
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/candidatures/{$place->uuid}/renounce")->assertOk();
    }

    // ---------------------------------------------------------------- Suppression de compte

    #[DataProvider('reportsByAccount')]
    public function test_an_account_with_an_open_dispute_is_not_deleted_by_the_admin(string $account, UgcDisputeType $type): void
    {
        $place = $this->confirmedPlace();
        if ($type === UgcDisputeType::FalseVisitConfirmation) {
            $this->travelTo('2026-12-26 09:20:00');
            $this->confirmVisit($place)->assertOk();
        }
        $this->makeDispute($place, $type);

        $token = Admin::factory()->create()->createToken('admin-token', ['2fa'])->plainTextToken;
        $response = $this->withToken($token)->deleteJson($account === 'face'
            ? "/api/v1/admin/faces/{$this->face->uuid}"
            : "/api/v1/admin/producers/{$this->producer->uuid}")->assertConflict();

        $this->assertStringContainsString('Un litige UGC est ouvert', (string) $response->json('error.message'));
    }

    /** @return array<string, array{0: string, 1: UgcDisputeType}> */
    public static function reportsByAccount(): array
    {
        return [
            'Face, fausse confirmation' => ['face', UgcDisputeType::FalseVisitConfirmation],
            'Face, non assurée' => ['face', UgcDisputeType::PrestationNotProvided],
            'Producteur, fausse confirmation' => ['producer', UgcDisputeType::FalseVisitConfirmation],
            'Producteur, non assurée' => ['producer', UgcDisputeType::PrestationNotProvided],
        ];
    }

    /** Le Producteur ne supprime pas son compte pendant le litige : une Face doit encore venir. */
    public function test_the_producer_cannot_leave_during_a_dispute(): void
    {
        $this->makeDispute($this->confirmedPlace(), UgcDisputeType::PrestationNotProvided);

        $this->actingAs($this->producerUser)->deleteJson('/api/v1/user/account', ['password' => 'password'])->assertConflict();
    }

    /**
     * La Face supprime son compte pendant son signalement : la place attend la décision, l'admin et le Producteur
     * lisent ce qui va vraiment se passer, puis la place est libérée sans sanction.
     */
    public function test_a_face_who_left_during_her_report_leaves_the_place_to_the_decision(): void
    {
        Log::spy();
        $place = $this->confirmedPlace();
        $dispute = $this->makeDispute($place, UgcDisputeType::PrestationNotProvided);
        $this->actingAs($this->faceUser)->deleteJson('/api/v1/user/account', ['password' => 'password'])->assertOk();
        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);

        $option = $this->readable($this->option('favor_producer'));
        $this->assertSame(['closed', null, 'La place sera libérée : la Face a supprimé son compte'], $option['summary'][0]);
        $this->assertStringNotContainsString('suspendue', (string) json_encode($option, JSON_UNESCAPED_UNICODE));
        $this->resolve($dispute, 0)->assertOk();
        $this->assertStringContainsString(
            'La Face a supprimé son compte : la place sera libérée 48 h après la fin de la période de validité.',
            str_replace("\u{00A0}", ' ', Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'ugc_dispute_resolved')->sole()->data['message']),
        );

        $this->travelTo('2027-01-07 23:00:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertDatabaseCount('ugc_suspensions', 0);
        Log::shouldNotHaveReceived('error');
    }

    /** Après la décision, le nom d'une Face partie disparaît des messages du Producteur, prestation nommée ou non. */
    #[DataProvider('prestationNames')]
    public function test_the_name_of_a_deleted_face_leaves_the_dispute_messages(string $name, UgcDisputeType $type): void
    {
        $place = $this->confirmedPlace();
        if ($type === UgcDisputeType::FalseVisitConfirmation) {
            $this->travelTo('2026-12-26 09:20:00');
            $this->confirmVisit($place)->assertOk();
            $this->fakeVideoStorage();
            $this->sendVideo($place)->assertCreated();
            $this->reviewVideo($this->video($place, 'unboxing'))->assertOk();
        }
        $place->mission->update(['nom_produit' => $name]);
        $this->resolve($this->makeDispute($place, $type), 0)->assertOk();
        $messages = fn (): string => Notification::query()->where('user_id', $this->producerUser->id)
            ->whereIn('type', ['ugc_dispute_resolved', 'ugc_video_withdrawn'])->get()->pluck('data.message')->implode("\n");
        $this->assertStringContainsString('Aïcha', $messages());

        $this->actingAs($this->faceUser)->deleteJson('/api/v1/user/account', ['password' => 'password'])->assertOk();

        $this->assertStringNotContainsString('Aïcha', $messages());
        $this->assertStringContainsString('Utilisateur supprimé', $messages());
    }

    /** @return array<string, array{0: string, 1: UgcDisputeType}> */
    public static function prestationNames(): array
    {
        return [
            'nommée, vidéo retirée' => ['Soin visage éclat 60 min', UgcDisputeType::FalseVisitConfirmation],
            'sans nom, vidéo retirée' => ['', UgcDisputeType::FalseVisitConfirmation],
            'nommée, deal continue' => ['Soin visage éclat 60 min', UgcDisputeType::PrestationNotProvided],
            'sans nom, deal continue' => ['', UgcDisputeType::PrestationNotProvided],
        ];
    }

    // ================================================================
    // Aides
    // ================================================================

    /** Passage confirmé, vidéo sur place validée, avis à valider. */
    private function placeWithBothVideosSent(): Candidature
    {
        $place = $this->confirmedPlace('paid_prestation');
        $this->travelTo('2026-12-26 09:20:00');
        $this->confirmVisit($place)->assertOk();
        $this->fakeVideoStorage();
        $this->sendVideo($place)->assertCreated();
        $this->reviewVideo($this->video($place, 'unboxing'))->assertOk();
        $this->sendVideo($place)->assertCreated();
        $this->assertSame(UgcTunnelStatus::AvisInReview, $this->shipmentOf($place)->tunnel_status);

        return $place->refresh();
    }

    private function video(Candidature $place, string $kind): string
    {
        return (string) $place->deliverables()->where('kind', $kind)->sole()->uuid;
    }

    private function falseVisit(Candidature $place): TestResponse
    {
        return $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/disputes/false-visit", [
            'reason' => 'face_did_not_come', 'message' => 'Aucun rendez-vous à son nom.',
        ]);
    }

    /** @return list<int> */
    private function credits(): array
    {
        return WalletTransaction::query()->orderBy('id')->pluck('amount')->map(intval(...))->all();
    }

    private function revenue(): int
    {
        return app(PlatformRevenueService::class)->fromMissions();
    }
}
