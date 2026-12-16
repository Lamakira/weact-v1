<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\AdminRole;
use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcTunnelStatus;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\Face;
use App\Models\Mission;
use App\Services\Ugc\UgcDeliverableService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Litige UGC (#268) : tant que le Producteur conteste la réception, l'avis ne peut pas être
 * validé (cette validation verse le séquestre à la Face). Le reste du tunnel continue.
 */
class UgcAvisValidationDuringDisputeTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->setUpDisputeParties();
    }

    /**
     * Montant attendu dans l'explication, et solde de la Face une fois l'avis validé.
     *
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    public static function dealsWithTheirExplanation(): array
    {
        $paid = "Valider cette vidéo verserait 36\u{202F}000\u{00A0}F\u{00A0}CFA à Aïcha. Attendez la décision de l'administrateur, ou retirez votre contestation.";
        $productOnly = "Valider cette vidéo terminerait le deal. Attendez la décision de l'administrateur, ou retirez votre contestation.";

        return [
            'booking produit seul' => ['product_booking', $productOnly, 0],
            'booking payant' => ['paid_booking', $paid, 36000],
            'mission produit seul' => ['product_mission', $productOnly, 0],
            'mission payante' => ['paid_mission', $paid, 36000],
        ];
    }

    #[DataProvider('dealsWithTheirExplanation')]
    public function test_the_avis_cannot_be_validated_while_the_reception_is_contested(string $form, string $explanation): void
    {
        [$deal, $avis] = $this->makeDealWithAvisToReview($form);
        $this->makeDispute($deal);

        $this->validateVideo($avis)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.blocked_reason', 'reception_contested')
            ->assertJsonPath('error.message', "Validation en attente du litige. {$explanation}");

        $this->assertNothingMoved($deal, $avis);
    }

    #[DataProvider('dealsWithTheirExplanation')]
    public function test_the_avis_is_validated_after_the_withdrawal(string $form, string $explanation, int $faceCredit): void
    {
        [$deal, $avis] = $this->makeDealWithAvisToReview($form);
        $dispute = $this->makeDispute($deal);
        $this->validateVideo($avis)->assertJsonPath('error.blocked_reason', 'reception_contested');

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw")
            ->assertOk();

        $this->validateVideo($avis)->assertOk();
        $this->assertDealCompleted($deal, $faceCredit);
    }

    #[DataProvider('dealsWithTheirExplanation')]
    public function test_the_avis_is_validated_after_a_decision_in_favor_of_the_face(string $form, string $explanation, int $faceCredit): void
    {
        [$deal, $avis] = $this->makeDealWithAvisToReview($form);
        $dispute = $this->makeDispute($deal);
        $this->validateVideo($avis)->assertJsonPath('error.blocked_reason', 'reception_contested');

        $this->actingAs(Admin::factory()->create(['role' => AdminRole::Admin]))
            ->postJson("/api/v1/admin/ugc/disputes/{$dispute->uuid}/resolve", [
                'outcome' => 'favor_face',
                'notes' => 'Les photos montrent bien le coffret.',
            ])
            ->assertOk();

        $this->validateVideo($avis)->assertOk();
        $this->assertDealCompleted($deal, $faceCredit);
    }

    /**
     * Séquestre déjà rendu par une suspension, deal repris en retard : rien ne serait versé,
     * mais valider terminerait le deal avant la décision.
     */
    public function test_a_deal_resumed_after_a_suspension_is_blocked_too(): void
    {
        [$deal, $avis] = $this->makeDealWithAvisToReview('paid_booking');
        $deal->escrowTransaction()->update(['status' => EscrowStatus::Refunded->value, 'refunded_at' => now()]);
        $this->makeDispute($deal);

        $this->validateVideo($avis)
            ->assertUnprocessable()
            ->assertJsonPath('error.blocked_reason', 'reception_contested')
            ->assertJsonPath('error.message', "Validation en attente du litige. Valider cette vidéo terminerait le deal. Attendez la décision de l'administrateur, ou retirez votre contestation.");
        $this->assertSame(BookingStatus::Accepted, $deal->fresh()->status);
    }

    // --- Ce que la contestation ne bloque pas ---

    #[DataProvider('ugcDealForms')]
    public function test_the_unboxing_is_validated_during_the_contest(string $form): void
    {
        $deal = $this->makeReceivedDeal($form, ['tunnel_status' => UgcTunnelStatus::UnboxingInReview]);
        $unboxing = $this->makeVideo($deal, DeliverableKind::Unboxing);
        $this->makeDispute($deal);

        $this->validateVideo($unboxing)->assertOk();

        $this->assertSame(UgcTunnelStatus::AvisPending, $deal->shipment->fresh()->tunnel_status);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function otherDecisionsOnTheAvis(): array
    {
        $cases = [];
        foreach (self::ugcDealForms() as $name => [$form]) {
            $cases["{$name}, rejet"] = [$form, 'reject', 'rejected'];
            $cases["{$name}, retouche"] = [$form, 'request-retouche', 'retouche_requested'];
        }

        return $cases;
    }

    #[DataProvider('otherDecisionsOnTheAvis')]
    public function test_the_avis_is_rejected_or_sent_back_during_the_contest(string $form, string $action, string $expected): void
    {
        [$deal, $avis] = $this->makeDealWithAvisToReview($form);
        $this->makeDispute($deal);

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/deliverables/{$avis->uuid}/{$action}", ['review_note' => 'Montrez le coffret fermé.'])
            ->assertOk()
            ->assertJsonPath('data.validation_status', $expected);

        $this->assertSame(UgcTunnelStatus::AvisPending, $deal->shipment->fresh()->tunnel_status);
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_face_keeps_sending_videos_during_the_contest(string $form): void
    {
        Storage::fake('local');
        $this->partialMock(UgcDeliverableService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getVideoDuration')->andReturn(42.0);
            $mock->shouldReceive('storeMedia')->andReturnUsing(fn (UploadedFile $video, DeliverableKind $kind): array => [
                'video_path' => "ugc/deliverables/{$kind->value}/video.mp4",
                'thumbnail_path' => "ugc/deliverables/{$kind->value}/thumbnails/video.jpg",
                'duree_seconds' => 42,
            ]);
        });
        $deal = $this->makeReceivedDeal($form);
        $this->makeDispute($deal);

        $this->uploadVideo($deal)->assertCreated()->assertJsonPath('data.kind', 'unboxing');
        $this->validateVideo($deal->deliverables()->sole())->assertOk();
        $this->uploadVideo($deal)->assertCreated()->assertJsonPath('data.kind', 'avis');

        $this->assertSame(UgcTunnelStatus::AvisInReview, $deal->shipment->fresh()->tunnel_status);
    }

    // --- Inbox de validation : l'API dit quelle vidéo est bloquée ---

    #[DataProvider('dealsWithTheirExplanation')]
    public function test_the_inbox_says_which_video_is_blocked_and_why(string $form, string $explanation): void
    {
        [$deal] = $this->makeDealWithAvisToReview($form);
        $this->makeDispute($deal);

        $video = $this->inbox()->assertJsonCount(1, 'data')->json('data.0');

        $this->assertSame([
            'reason' => 'reception_contested',
            'title' => 'Validation en attente du litige',
            'message' => $explanation,
        ], $video['validation_block']);
        $this->assertSame($deal->uuid, $video['owner_id']);
        $this->assertSame($deal instanceof Candidature ? $deal->mission->uuid : null, $video['mission_id']);
    }

    public function test_the_inbox_does_not_block_the_other_videos(): void
    {
        $this->makeDealWithAvisToReview('paid_booking');

        [$withdrawn] = $this->makeDealWithAvisToReview('paid_mission');
        $this->makeDispute($withdrawn, attributes: ['status' => UgcDisputeStatus::Withdrawn, 'withdrawn_at' => now()]);

        $unboxing = $this->makeReceivedDeal('product_booking', ['tunnel_status' => UgcTunnelStatus::UnboxingInReview]);
        $this->makeVideo($unboxing, DeliverableKind::Unboxing);
        $this->makeDispute($unboxing);

        $this->assertSame([null, null, null], $this->inbox()->json('data.*.validation_block'));
    }

    public function test_the_inbox_costs_the_same_number_of_queries_for_one_or_several_blocked_videos(): void
    {
        $add = function (): void {
            foreach (['paid_booking', 'paid_mission'] as $form) {
                $this->makeDispute($this->makeDealWithAvisToReview($form)[0]);
            }
        };
        $add();
        $this->inbox();
        $before = $this->countQueries(fn () => $this->inbox());
        $add();
        $after = $this->countQueries(fn () => $this->inbox());

        $this->assertSame($before, $after);
    }

    private function countQueries(\Closure $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function inbox(): TestResponse
    {
        return $this->actingAs($this->producerUser)->getJson('/api/v1/producer/deliverables')->assertOk();
    }

    // --- Commandes automatiques ---

    #[DataProvider('ugcDealForms')]
    public function test_the_face_is_still_reminded_of_the_deadline_during_the_contest(string $form): void
    {
        $deal = $this->makeReceivedDeal($form, ['recu_le' => now()->subDays(3)]);
        $this->makeDispute($deal);

        $this->artisan('ugc:process-deadlines')->assertSuccessful();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->faceUser->id,
            'type' => 'ugc_deliverable_deadline_approaching',
        ]);
        $this->assertSame(UgcTunnelStatus::Received, $deal->shipment->fresh()->tunnel_status);
    }

    #[DataProvider('dealsWithTheirExplanation')]
    public function test_the_face_is_still_suspended_when_late_during_the_contest(string $form, string $explanation, int $escrow): void
    {
        $deal = $this->makeReceivedDeal($form, ['recu_le' => now()->subDays(8)]);
        $dispute = $this->makeDispute($deal, attributes: ['opened_at' => now()->subDays(6)]);

        $this->artisan('ugc:process-deadlines')->assertSuccessful();

        $this->assertDatabaseHas('ugc_suspensions', ['face_id' => $this->face->id, 'reactivated_at' => null]);
        $this->assertSame(UgcTunnelStatus::Suspended, $deal->shipment->fresh()->tunnel_status);
        $this->assertSame($escrow, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, (int) $this->faceUser->fresh()->balance);
        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
    }

    /**
     * Une autre livraison de la mission est terminée et le recrutement est clos : la mission
     * attend quand même la fin du litige.
     */
    #[DataProvider('missionForms')]
    public function test_the_mission_is_not_completed_automatically_during_the_contest(string $form): void
    {
        [$deal, $avis] = $this->makeDealWithAvisToReview($form);
        $this->makeDispute($deal);
        $deal->mission->update(['status' => MissionStatus::Closed]);
        Candidature::create([
            'face_id' => Face::factory()->create()->id,
            'mission_id' => $deal->mission_id,
            'status' => CandidatureStatus::Completed,
        ]);

        $this->artisan('missions:complete-finished-ugc')->assertSuccessful();
        $this->artisan('missions:auto-release-funds')->assertSuccessful();

        $this->assertSame(MissionStatus::Closed, $deal->mission->fresh()->status);
        $this->assertNothingMoved($deal, $avis);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function missionForms(): array
    {
        return [
            'mission produit seul' => ['product_mission'],
            'mission payante' => ['paid_mission'],
        ];
    }

    /**
     * Supprimer la mission rendrait le séquestre au Producteur et effacerait le deal avant la
     * décision de l'admin. Retirer la contestation n'y change rien : le produit est déjà parti.
     */
    #[DataProvider('missionForms')]
    public function test_the_mission_is_not_deleted_during_a_dispute_nor_after_its_withdrawal(string $form): void
    {
        [$deal, $avis] = $this->makeDealWithAvisToReview($form);
        $dispute = $this->makeDispute($deal);

        $this->deleteMission($deal)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mission' => Mission::PRODUCT_SHIPPED_MESSAGE]);
        $this->assertNothingMoved($deal, $avis);

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw")
            ->assertOk();
        $this->deleteMission($deal)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mission' => Mission::PRODUCT_SHIPPED_MESSAGE]);
        $this->assertModelExists($deal->mission);
        $this->assertModelExists($deal);
    }

    /**
     * L'envoi d'une candidature qui n'est plus active ne retient pas la mission, un litige encore
     * ouvert si : l'admin doit pouvoir le trancher avec ses preuves.
     */
    public function test_an_open_dispute_holds_the_mission_even_when_the_candidature_is_no_longer_active(): void
    {
        [$deal] = $this->makeDealWithAvisToReview('product_mission');
        $dispute = $this->makeDispute($deal);
        $deal->update(['status' => CandidatureStatus::Cancelled]);

        $this->deleteMission($deal)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mission' => "Un litige UGC est en cours sur cette mission\u{00A0}: elle ne peut pas être supprimée avant sa fin."]);

        $this->assertModelExists($deal->mission);
        $this->assertModelExists($deal->shipment);
        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
    }

    private function deleteMission(Candidature $deal): TestResponse
    {
        return $this->actingAs($this->producerUser)->deleteJson("/api/v1/producer/missions/{$deal->mission->uuid}");
    }

    private function uploadVideo(Booking|Candidature $deal): TestResponse
    {
        return $this->actingAs($this->faceUser)->postJson(
            "/api/v1/face/shipments/{$deal->shipment->uuid}/deliverables",
            ['video' => UploadedFile::fake()->create('video.mp4', 5 * 1024, 'video/mp4')],
        );
    }

    private function assertDealCompleted(Booking|Candidature $deal, int $faceCredit): void
    {
        $this->assertSame(UgcTunnelStatus::Completed, $deal->shipment->fresh()->tunnel_status);
        $this->assertSame(
            $deal instanceof Booking ? BookingStatus::Completed : CandidatureStatus::Completed,
            $deal->fresh()->status,
        );
        $this->assertSame($faceCredit, (int) $this->faceUser->fresh()->balance);
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
        $this->assertSame($faceCredit > 0 ? 'released' : null, $this->escrowStatus($deal));
    }

    private function assertNothingMoved(Booking|Candidature $deal, Deliverable $avis): void
    {
        $this->assertSame(DeliverableValidationStatus::InReview, $avis->fresh()->validation_status);
        $this->assertSame(UgcTunnelStatus::AvisInReview, $deal->shipment->fresh()->tunnel_status);
        $this->assertSame(
            $deal instanceof Booking ? BookingStatus::Accepted : CandidatureStatus::Confirmed,
            $deal->fresh()->status,
        );
        $this->assertSame(0, (int) $this->faceUser->fresh()->balance);
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('financial_events', 0);
        $this->assertNotContains($this->escrowStatus($deal), ['released', 'refunded']);
    }

    private function escrowStatus(Booking|Candidature $deal): ?string
    {
        return $deal instanceof Booking
            ? $deal->escrowTransaction()->first()?->status
            : $deal->paymentEntry()->first()?->escrow_status->value;
    }

    /**
     * Deal reçu la veille, Unboxing validé, vidéo Avis déposée et en attente du Producteur.
     *
     * @return array{0: Booking|Candidature, 1: Deliverable}
     */
    private function makeDealWithAvisToReview(string $form): array
    {
        $deal = $this->makeReceivedDeal($form, ['tunnel_status' => UgcTunnelStatus::AvisInReview]);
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

    private function validateVideo(Deliverable $video): TestResponse
    {
        return $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/deliverables/{$video->uuid}/validate");
    }
}
