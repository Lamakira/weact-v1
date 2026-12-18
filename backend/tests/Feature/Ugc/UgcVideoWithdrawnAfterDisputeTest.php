<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\UgcTunnelStatus;
use App\Mail\UgcDisputeMail;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Vidéo retirée au Producteur quand un litige clôt le deal (#313, décision 3 du 2026-12-17) :
 * elle sort de sa bibliothèque et ses anciens liens signés ne servent plus rien. Le fichier reste.
 */
class UgcVideoWithdrawnAfterDisputeTest extends TestCase
{
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    private const VIDEO = 'ugc/deliverables/unboxing/coffret.mp4';

    private const THUMBNAIL = 'ugc/deliverables/unboxing/thumbnails/coffret.jpg';

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();

        Storage::fake('local');
        Storage::disk('local')->put(self::VIDEO, 'video-unboxing');
        Storage::disk('local')->put(self::THUMBNAIL, 'miniature-unboxing');
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_contested_reception_decided_for_the_producer_takes_the_video_out_of_his_library(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $this->validatedUnboxing($deal);
        $this->assertCount(1, $this->library());

        $this->decide($deal);

        $this->assertSame([], $this->library());
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_library_shows_the_withdrawn_video_as_no_longer_available_without_any_link(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $video = $this->validatedUnboxing($deal);

        $this->decide($deal);

        $this->actingAs($this->producerUser)
            ->getJson('/api/v1/producer/deliverables/library')
            ->assertOk()
            ->assertExactJson([
                'data' => [],
                'withdrawn' => [[
                    'id' => $video->uuid,
                    'kind_label' => 'Unboxing',
                    'face_name' => 'Aïcha Dossou',
                    'product_name' => 'Coffret karité',
                    'withdrawn_at' => now()->toIso8601String(),
                    'notice' => "Le litige sur « Coffret karité » a clos le deal. La vidéo Unboxing d'Aïcha Dossou vous est retirée\u{00A0}: "
                        ."ne l'utilisez plus et supprimez toute copie que vous avez téléchargée.",
                ]],
            ]);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function mediaLinks(): array
    {
        $links = ['vidéo' => 'video_url', 'miniature' => 'thumbnail_url', 'téléchargement' => 'download_url'];
        $forms = ['booking' => 'paid_booking', 'mission' => 'paid_mission'];
        $cases = [];
        foreach ($links as $linkName => $link) {
            foreach ($forms as $formName => $form) {
                $cases["{$linkName}, {$formName}"] = [$link, $form];
            }
        }

        return $cases;
    }

    #[DataProvider('mediaLinks')]
    public function test_a_signed_link_issued_before_the_withdrawal_no_longer_serves_the_video(string $link, string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $this->validatedUnboxing($deal);
        $url = (string) $this->library()[0][$link];
        $this->get($url)->assertOk();

        $this->decide($deal);

        $this->get($url)
            ->assertStatus(410)
            ->assertExactJson(['error' => [
                'message' => 'Cette vidéo n\'est plus disponible.',
                'code' => 'VIDEO_WITHDRAWN',
            ]]);
        // Une marque : le fichier reste sur le disque.
        Storage::disk('local')->assertExists([self::VIDEO, self::THUMBNAIL]);
    }

    // --- Avertissement de l'admin ---

    public function test_before_confirming_the_admin_reads_which_video_will_be_withdrawn(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->validatedUnboxing($deal, validatedAt: '2026-12-08 09:00:00');
        $this->makeDispute($deal);

        $this->assertSame([
            'title' => 'Cette décision retire une vidéo',
            'text' => "La vidéo Unboxing d'Aïcha Dossou, validée le 8 décembre, sera retirée à Nala Cosmétiques. "
                .'Il ne pourra plus la voir ni la télécharger. Vous la verrez toujours.',
        ], $this->producerOption()['confirm']['warning']);
        // Le choix qui laisse le deal continuer ne retire rien.
        $this->assertArrayNotHasKey('warning', $this->option('favor_face')['confirm']);
    }

    public function test_without_a_validated_video_the_admin_reads_no_warning(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->validatedUnboxing($deal)->update(['validation_status' => DeliverableValidationStatus::InReview, 'validated_at' => null]);
        $this->makeDispute($deal);

        $this->assertArrayNotHasKey('warning', $this->producerOption()['confirm']);
    }

    // --- L'admin garde la vidéo (user story 74) ---

    #[DataProvider('ugcDealForms')]
    public function test_the_admin_still_reads_the_withdrawn_video_and_its_thumbnail_in_the_dispute(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $video = $this->validatedUnboxing($deal);
        $dispute = $this->makeDispute($deal);

        $listed = $this->resolve($dispute, expectedRefund: $this->producerOption($dispute)['refund_amount'])
            ->assertOk()
            ->json('data.videos');

        $this->assertCount(1, $listed);
        $this->assertSame([
            'id' => $video->uuid,
            'kind_label' => 'Unboxing',
            'validation_status_label' => 'Validée',
            'withdrawn_at' => now()->toIso8601String(),
        ], array_intersect_key($listed[0], array_flip(['id', 'kind_label', 'validation_status_label', 'withdrawn_at'])));
        $this->assertSame('video-unboxing', $this->get($listed[0]['video_url'])->assertOk()->streamedContent());
        $this->assertSame('miniature-unboxing', $this->get($listed[0]['thumbnail_url'])->assertOk()->streamedContent());
    }

    public function test_the_admin_video_routes_refuse_anyone_without_the_admin_link(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $video = $this->validatedUnboxing($deal);
        $producerLink = (string) $this->library()[0]['video_url'];
        $stranger = User::factory()->create();

        foreach (['video', 'thumbnail'] as $media) {
            foreach ([$this->producerUser, $this->faceUser, $stranger] as $user) {
                $this->actingAs($user)->get("/api/v1/admin/ugc/deliverables/{$video->uuid}/{$media}")->assertForbidden();
            }
        }
        // Le lien signé du Producteur ne vaut rien sur la route de l'admin.
        $this->get(str_replace('/api/v1/producer/', '/api/v1/admin/ugc/', $producerLink))->assertForbidden();
    }

    // --- Avis aux deux parties ---

    #[DataProvider('ugcDealForms')]
    public function test_the_producer_is_told_in_the_app_and_by_email_and_the_face_in_the_app(string $form): void
    {
        Mail::fake();
        $deal = $this->makeReceivedDeal($form);
        $this->validatedUnboxing($deal);

        $dispute = $this->decide($deal);

        $this->assertSame(
            "Le litige sur « Coffret karité » a clos le deal. La vidéo Unboxing d'Aïcha Dossou vous est retirée\u{00A0}: "
                ."ne l'utilisez plus et supprimez toute copie que vous avez téléchargée.",
            $this->withdrawalNotice($this->producerUser)->data['message'],
        );
        $this->assertSame(
            "Le litige sur « Coffret karité » a clos le deal. Votre vidéo Unboxing a été retirée à Nala Cosmétiques\u{00A0}: "
                .'il ne peut plus la voir ni la télécharger.',
            $this->withdrawalNotice($this->faceUser)->data['message'],
        );
        $this->assertSame($dispute->uuid, $this->withdrawalNotice($this->faceUser)->data['ugc_dispute_id']);

        Mail::assertQueued(UgcDisputeMail::class, fn (UgcDisputeMail $mail): bool => $mail->hasTo($this->producerUser->email)
            && $mail->notice->subject === 'Vidéo retirée'
            && str_contains($mail->notice->text, 'supprimez toute copie'));
        Mail::assertNotQueued(UgcDisputeMail::class, fn (UgcDisputeMail $mail): bool => $mail->hasTo($this->faceUser->email)
            && str_contains($mail->notice->text, 'retirée'));
    }

    // --- Rien n'est retiré ---

    public function test_a_contested_reception_decided_for_the_face_withdraws_nothing(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->validatedUnboxing($deal);
        $urls = $this->library()[0];

        $this->decide($deal, outcome: 'favor_face');

        $this->assertNothingWithdrawn($urls);
    }

    public function test_a_decision_on_a_deal_already_finished_withdraws_nothing(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', ['tunnel_status' => UgcTunnelStatus::Completed]);
        $this->validatedUnboxing($deal);
        $urls = $this->library()[0];

        $dispute = $this->decide($deal);

        $this->assertSame(0, $dispute->fresh()->refunded_amount);
        $this->assertNothingWithdrawn($urls);
    }

    public function test_a_face_suspended_for_missing_her_deadline_withdraws_nothing(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', ['tunnel_status' => UgcTunnelStatus::AvisPending]);
        $this->validatedUnboxing($deal, validatedAt: now()->subDays(15)->toDateTimeString());
        $urls = $this->library()[0];

        $this->artisan('ugc:process-deadlines')->assertSuccessful();

        $this->assertSame(UgcTunnelStatus::Suspended, $deal->shipment()->first()->tunnel_status);
        $this->assertNothingWithdrawn($urls);
    }

    private function validatedUnboxing(Booking|Candidature $deal, ?string $validatedAt = null): Deliverable
    {
        return $deal->deliverables()->create([
            'kind' => DeliverableKind::Unboxing,
            'validation_status' => DeliverableValidationStatus::Validated,
            'chrono_started_at' => now()->subDay(),
            'deadline_at' => now()->subDay()->addDays(7),
            'submitted_at' => now()->subHours(20),
            'validated_at' => $validatedAt ?? now()->subHours(12),
            'video_path' => self::VIDEO,
            'thumbnail_path' => self::THUMBNAIL,
            'duree_seconds' => 42,
        ]);
    }

    /**
     * La bibliothèque liste encore la vidéo, ses liens d'avant la décision servent encore, et
     * personne n'a reçu d'avis de retrait.
     *
     * @param  array<string, mixed>  $before  La vidéo telle que la bibliothèque la listait avant
     */
    private function assertNothingWithdrawn(array $before): void
    {
        $this->assertSame([$before['id']], array_column($this->library(), 'id'));
        foreach (['video_url', 'thumbnail_url', 'download_url'] as $link) {
            $this->get((string) $before[$link])->assertOk();
        }
        $this->assertDatabaseMissing('notifications', ['type' => 'ugc_video_withdrawn']);
    }

    private function withdrawalNotice(User $user): Notification
    {
        return Notification::query()->where('user_id', $user->id)->where('type', 'ugc_video_withdrawn')->sole();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function library(): array
    {
        return $this->actingAs($this->producerUser)
            ->getJson('/api/v1/producer/deliverables/library')
            ->assertOk()
            ->json('data');
    }
}
