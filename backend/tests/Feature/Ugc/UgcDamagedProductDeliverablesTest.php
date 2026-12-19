<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\UgcDispute;
use App\Services\Ugc\UgcDeliverableService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Livrables pendant un signalement « produit abîmé » (#314) : délais arrêtés, aucune action sur les
 * vidéos du deal. Valider l'Avis terminerait le deal et verserait la part de la Face, alors qu'une
 * décision pour la Face doit la rendre au Producteur.
 *
 * Calendrier (UTC) : réception le 18 décembre à 10:00, vidéo déposée le 19 à 04:00 (revue due le 21
 * à 04:00), signalement le 19 à 10:00.
 */
class UgcDamagedProductDeliverablesTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2026-12-19 10:00:00');
        $this->setUpDisputeParties();
    }

    // --- Face : envoi d'une vidéo ---

    #[DataProvider('ugcDealForms')]
    public function test_the_face_cannot_send_a_video_while_her_report_is_open(string $form): void
    {
        $this->fakeVideoStorage();
        $deal = $this->makeReceivedDeal($form, ['recu_le' => now()->subDay()]);
        $this->reportDamagedProduct($deal)->assertCreated();

        $this->assertPaused($this->uploadVideo($deal), "Un signalement est en cours\u{00A0}: l'envoi de votre vidéo attend la décision de l'administrateur.");
        $this->assertDatabaseCount('deliverables', 0);
        $this->assertSame(UgcTunnelStatus::Received, $deal->shipment->fresh()->tunnel_status);
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_face_sends_her_video_again_once_the_report_is_withdrawn(string $form): void
    {
        $this->fakeVideoStorage();
        $deal = $this->makeReceivedDeal($form, ['recu_le' => now()->subDay()]);
        $this->reportDamagedProduct($deal)->assertCreated();
        $this->withdraw($deal)->assertOk();

        $this->uploadVideo($deal)->assertCreated()->assertJsonPath('data.kind', 'unboxing');
    }

    // --- Producteur : valider, refuser, demander une retouche ---

    /** @return array<string, array{0: string, 1: string}> */
    public static function decisionsOnAVideo(): array
    {
        $cases = [];
        foreach (self::ugcDealForms() as $name => [$form]) {
            foreach (['validate', 'reject', 'request-retouche'] as $action) {
                $cases["{$name}, {$action}"] = [$form, $action];
            }
        }

        return $cases;
    }

    #[DataProvider('decisionsOnAVideo')]
    public function test_the_producer_cannot_decide_on_a_video_while_the_report_is_open(string $form, string $action): void
    {
        [$deal, $avis] = $this->dealWithAvisToReview($form);
        $this->reportDamagedProduct($deal)->assertCreated();

        $this->assertPaused(
            $this->decide($avis, $action),
            "Un signalement est en cours\u{00A0}: la décision sur cette vidéo attend celle de l'administrateur.",
        );

        // Rien n'a bougé : ni la vidéo, ni le tunnel, ni le deal, ni l'argent.
        $this->assertSame(DeliverableValidationStatus::InReview, $avis->fresh()->validation_status);
        $this->assertSame(UgcTunnelStatus::AvisInReview, $deal->shipment->fresh()->tunnel_status);
        $this->assertSame(
            $deal instanceof Booking ? BookingStatus::Accepted : CandidatureStatus::Confirmed,
            $deal->fresh()->status,
        );
        $this->assertSame(0, (int) $this->faceUser->fresh()->balance);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('financial_events', 0);
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_producer_validates_again_once_the_report_is_withdrawn(string $form): void
    {
        [$deal, $avis] = $this->dealWithAvisToReview($form);
        $this->reportDamagedProduct($deal)->assertCreated();
        $this->withdraw($deal)->assertOk();

        $this->decide($avis, 'validate')->assertOk()->assertJsonPath('data.validation_status', 'validated');
    }

    // --- Inbox de validation et tableau de bord : rien à faire pendant la pause ---

    public function test_the_inbox_says_why_nothing_can_be_done_and_shows_no_review_deadline(): void
    {
        [$deal] = $this->dealWithAvisToReview('paid_booking');
        $this->reportDamagedProduct($deal)->assertCreated();

        $item = $this->actingAs($this->producerUser)->getJson('/api/v1/producer/deliverables')->assertOk()->json('data.0');

        $this->assertTrue($item['review_paused']);
        $this->assertNull($item['review_due_at']);
        $this->assertSame('product_damaged', $item['validation_block']['reason']);
        $this->assertSame('Décision en attente du litige', $item['validation_block']['title']);
        $this->assertSame(
            "Un signalement est en cours\u{00A0}: la décision sur cette vidéo attend celle de l'administrateur.",
            $item['validation_block']['message'],
        );
    }

    public function test_the_producer_dashboard_does_not_ask_to_validate_during_the_pause(): void
    {
        [$deal] = $this->dealWithAvisToReview('paid_mission');
        $this->assertContains('ugc_deliverable_review', $this->producerTodoTypes());

        $this->reportDamagedProduct($deal)->assertCreated();

        $this->assertNotContains('ugc_deliverable_review', $this->producerTodoTypes());
    }

    // --- Échéance de revue : décalée du temps de la pause ---

    public function test_the_review_deadline_moves_by_the_time_of_the_pause(): void
    {
        [$deal, $avis] = $this->dealWithAvisToReview('paid_booking');
        $this->assertSame('2026-12-21T04:00:00+00:00', $this->reviewDueAt());

        $this->reportDamagedProduct($deal)->assertCreated();
        $this->travelTo('2026-12-20 16:30:00'); // 30 h 30 de pause
        $this->withdraw($deal)->assertOk();

        $this->assertSame('2026-12-22T10:30:00+00:00', $this->reviewDueAt());
        $this->assertSame(109800, $avis->fresh()->review_paused_seconds);
    }

    public function test_a_new_submission_starts_a_fresh_review_deadline(): void
    {
        $this->fakeVideoStorage();
        [$deal, $avis] = $this->dealWithAvisToReview('paid_booking');
        $this->reportDamagedProduct($deal)->assertCreated();
        $this->travelTo('2026-12-20 16:30:00');
        $this->withdraw($deal)->assertOk();

        $this->decide($avis, 'reject')->assertOk();
        $this->uploadVideo($deal)->assertCreated()->assertJsonPath('data.kind', 'avis');

        $this->assertSame(0, $avis->fresh()->review_paused_seconds);
        $this->assertSame('2026-12-22T16:30:00+00:00', $this->reviewDueAt());
    }

    // --- Outils ---

    private function assertPaused(TestResponse $response, string $message): void
    {
        $response->assertUnprocessable()->assertJsonPath('error.code', 'UGC_DEADLINES_PAUSED');
        $this->assertSame($message, $response->json('error.message'));
    }

    /**
     * Deal reçu la veille, Unboxing validé, Avis déposé ce matin à 04:00 et en attente du Producteur.
     *
     * @return array{0: Booking|Candidature, 1: Deliverable}
     */
    private function dealWithAvisToReview(string $form): array
    {
        $deal = $this->makeReceivedDeal($form, ['tunnel_status' => UgcTunnelStatus::AvisInReview, 'recu_le' => now()->subDay()]);
        $this->makeVideo($deal, DeliverableKind::Unboxing, DeliverableValidationStatus::Validated);

        return [$deal, $this->makeVideo($deal, DeliverableKind::Avis)];
    }

    private function makeVideo(
        Booking|Candidature $deal,
        DeliverableKind $kind,
        DeliverableValidationStatus $status = DeliverableValidationStatus::InReview,
    ): Deliverable {
        return $deal->deliverables()->create([
            'kind' => $kind,
            'validation_status' => $status,
            'chrono_started_at' => now()->subHours(20),
            'deadline_at' => now()->addDays(6),
            'submitted_at' => now()->subHours(6),
            'validated_at' => $status === DeliverableValidationStatus::Validated ? now()->subHours(5) : null,
            'video_path' => "ugc/deliverables/{$kind->value}/{$deal->uuid}.mp4",
            'duree_seconds' => 42,
        ]);
    }

    private function fakeVideoStorage(): void
    {
        $this->partialMock(UgcDeliverableService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getVideoDuration')->andReturn(42.0);
            $mock->shouldReceive('storeMedia')->andReturnUsing(fn (UploadedFile $video, DeliverableKind $kind): array => [
                'video_path' => "ugc/deliverables/{$kind->value}/video.mp4",
                'thumbnail_path' => "ugc/deliverables/{$kind->value}/thumbnails/video.jpg",
                'duree_seconds' => 42,
            ]);
        });
    }

    private function uploadVideo(Booking|Candidature $deal): TestResponse
    {
        return $this->actingAs($this->faceUser)->postJson(
            "/api/v1/face/shipments/{$deal->shipment->uuid}/deliverables",
            ['video' => UploadedFile::fake()->create('video.mp4', 5 * 1024, 'video/mp4')],
        );
    }

    private function decide(Deliverable $video, string $action): TestResponse
    {
        return $this->actingAs($this->producerUser)->postJson(
            "/api/v1/producer/deliverables/{$video->uuid}/{$action}",
            $action === 'validate' ? [] : ['review_note' => 'Montrez le coffret fermé.'],
        );
    }

    private function withdraw(Booking|Candidature $deal): TestResponse
    {
        $dispute = UgcDispute::query()->where('owner_type', $deal->getMorphClass())->where('owner_id', $deal->id)->sole();

        return $this->actingAs($this->faceUser)->postJson("/api/v1/face/disputes/{$dispute->uuid}/withdraw");
    }

    private function reviewDueAt(): ?string
    {
        return $this->actingAs($this->producerUser)->getJson('/api/v1/producer/deliverables')->assertOk()->json('data.0.review_due_at');
    }

    /** @return list<string> */
    private function producerTodoTypes(): array
    {
        return array_column($this->actingAs($this->producerUser)->getJson('/api/v1/producer/dashboard/todo')->assertOk()->json('data'), 'type');
    }
}
