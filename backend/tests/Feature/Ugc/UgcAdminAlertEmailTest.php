<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\AdminRole;
use App\Mail\AdminReliabilityReportCreatedMail;
use App\Mail\AdminUgcPriceReviewRequestedMail;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\FaceSubscription;
use App\Models\Mission;
use App\Models\ReliabilityReport;
use App\Services\Ugc\PriceReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * L'admin est prévenu par e-mail d'une demande UGC à vérifier et d'un signalement de fiabilité, et les
 * deux files ont leur compteur (revue du 2026-12-19, constat 4).
 */
class UgcAdminAlertEmailTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const PROOF = ['price_proof_links' => ['https://boutique.example.com/karite']];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        $this->travelTo('2026-12-26 09:00:00');
        $this->setUpDisputeParties();
        $this->face->update(['is_available' => true]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);
        config([
            'alerts.critical.recipients' => ['afi@weact.test', 'yao@weact.test'],
            'app.frontend_url' => 'https://weact.test',
        ]);
    }

    // --- Demande à vérifier ---

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
    public static function requests(): array
    {
        return [
            'booking' => ['booking', 'Coffret Karité', "20\u{202F}000", 'Booking UGC'],
            'mission' => ['mission', 'Unboxing du coffret Karité', "35\u{202F}000", 'Mission UGC'],
        ];
    }

    #[DataProvider('requests')]
    public function test_every_alert_address_receives_a_request_without_proof(string $kind, string $title, string $value, string $label): void
    {
        Mail::fake();

        $owner = $this->create($kind);

        Mail::assertQueued(AdminUgcPriceReviewRequestedMail::class, 2);
        foreach (['afi@weact.test', 'yao@weact.test'] as $address) {
            Mail::assertQueued(AdminUgcPriceReviewRequestedMail::class, fn (AdminUgcPriceReviewRequestedMail $mail): bool => $mail->hasTo($address));
        }
        Mail::assertQueued(AdminUgcPriceReviewRequestedMail::class, function (AdminUgcPriceReviewRequestedMail $mail) use ($owner, $kind, $title, $value, $label): bool {
            $mail->assertHasSubject("Demande UGC à vérifier\u{00A0}: {$title}");
            $mail->assertSeeInHtml('Nala Cosmétiques');
            $mail->assertSeeInHtml($value);
            $mail->assertSeeInHtml($label);
            $mail->assertSeeInHtml("https://weact.test/admin/ugc/price-reviews?demande={$owner->uuid}&type={$kind}");

            return true;
        });
    }

    #[DataProvider('requests')]
    public function test_a_request_with_a_proof_alerts_nobody(string $kind): void
    {
        Mail::fake();

        $this->create($kind, self::PROOF);

        Mail::assertNotQueued(AdminUgcPriceReviewRequestedMail::class);
    }

    #[DataProvider('requests')]
    public function test_a_resubmission_alerts_again_only_when_it_still_has_no_proof(string $kind): void
    {
        Mail::fake();
        $owner = $this->create($kind);
        $this->actingAs($this->admin())->postJson("/api/v1/admin/ugc/price-reviews/{$kind}s/{$owner->uuid}/refuse", [
            'version' => PriceReviewService::versionOf($owner->fresh()),
            'note' => 'Valeur à justifier.',
        ])->assertOk();
        Mail::assertQueued(AdminUgcPriceReviewRequestedMail::class, 2);

        $this->resend($owner, ['valeur_produit' => 30000])->assertOk();
        Mail::assertQueued(AdminUgcPriceReviewRequestedMail::class, 4);

        $this->resend($owner, self::PROOF)->assertOk();
        Mail::assertQueued(AdminUgcPriceReviewRequestedMail::class, 4);
    }

    #[DataProvider('requests')]
    public function test_a_mail_failure_does_not_cancel_the_request(string $kind): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('file indisponible'));

        $owner = $this->create($kind);

        $this->assertTrue($owner->isHeldForPriceReview());
    }

    public function test_without_alert_address_nothing_is_sent(): void
    {
        config(['alerts.critical.recipients' => []]);
        Mail::fake();

        $this->create('booking');
        $this->reportNo('paid_booking');

        Mail::assertNotQueued(AdminUgcPriceReviewRequestedMail::class);
        Mail::assertNotQueued(AdminReliabilityReportCreatedMail::class);
    }

    // --- Signalement de fiabilité ---

    #[DataProvider('ugcDealForms')]
    public function test_every_alert_address_receives_a_reliability_report(string $form): void
    {
        Mail::fake();

        $report = $this->reportNo($form);

        $this->assertReportMail($report, 'Coffret karité');
    }

    public function test_a_no_on_a_visit_alerts_too(): void
    {
        Mail::fake();
        $booking = $this->makePrestationDeal('prestation_only');
        $booking->update(['price_proof_required' => true]);

        $this->actingAs($this->faceUser)->post("/api/v1/face/shipments/{$booking->shipment->uuid}/confirm-visit", [
            'visit_photos' => [UploadedFile::fake()->image('cabine.jpg', 800, 600)],
            'value_answer' => 'no',
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertReportMail(ReliabilityReport::sole(), 'Soin visage éclat 60 min');
    }

    public function test_another_answer_alerts_nobody(): void
    {
        Mail::fake();

        $this->receive('paid_booking', 'yes');
        $this->receive('product_mission', 'unknown');

        Mail::assertNotQueued(AdminReliabilityReportCreatedMail::class);
    }

    public function test_a_mail_failure_does_not_cancel_the_report(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('file indisponible'));

        $this->reportNo('paid_booking');

        $this->assertDatabaseCount('reliability_reports', 1);
    }

    // --- Compteurs ---

    public function test_the_count_of_requests_is_the_one_of_the_list(): void
    {
        $this->actingAs($this->admin())->getJson('/api/v1/admin/ugc/price-reviews/count')->assertOk()->assertExactJson(['data' => ['open' => 0]]);

        $this->create('booking');
        $this->create('mission');
        $this->create('mission', self::PROOF);
        $cancelled = $this->create('booking');
        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/bookings/'.$cancelled->uuid.'/cancel', ['cancellation_reason' => 'other', 'custom_cancellation_reason' => 'Plus besoin.'])
            ->assertOk();

        $admin = $this->admin();
        $this->actingAs($admin)->getJson('/api/v1/admin/ugc/price-reviews')->assertOk()->assertJsonCount(2, 'data');
        $this->actingAs($admin)->getJson('/api/v1/admin/ugc/price-reviews/count')->assertOk()->assertExactJson(['data' => ['open' => 2]]);
    }

    public function test_the_count_of_reports_is_the_one_of_the_open_ones(): void
    {
        $first = $this->reportNo('paid_booking');
        $this->reportNo('product_mission');
        $admin = $this->admin();
        $this->actingAs($admin)->postJson("/api/v1/admin/ugc/reliability-reports/{$first->uuid}/decide", ['status' => 'not_proven'])->assertOk();

        $this->actingAs($admin)->getJson('/api/v1/admin/ugc/reliability-reports')->assertOk()->assertJsonPath('meta.open', 1);
        $this->actingAs($admin)->getJson('/api/v1/admin/ugc/reliability-reports/count')->assertOk()->assertExactJson(['data' => ['open' => 1]]);
    }

    public function test_the_counts_are_for_admins_only(): void
    {
        $editor = Admin::factory()->create(['role' => AdminRole::Editor]);

        foreach ([$editor, $this->producerUser, $this->faceUser] as $user) {
            $this->actingAs($user)->getJson('/api/v1/admin/ugc/price-reviews/count')->assertForbidden();
            $this->actingAs($user)->getJson('/api/v1/admin/ugc/reliability-reports/count')->assertForbidden();
        }
    }

    // ---------------------------------------------------------------- Aides

    private function assertReportMail(ReliabilityReport $report, string $product): void
    {
        Mail::assertQueued(AdminReliabilityReportCreatedMail::class, 2);
        Mail::assertQueued(AdminReliabilityReportCreatedMail::class, function (AdminReliabilityReportCreatedMail $mail) use ($report, $product): bool {
            $mail->assertHasSubject("Signalement de fiabilité à classer\u{00A0}: Nala Cosmétiques");
            $mail->assertSeeInHtml('Aïcha Dossou');
            $mail->assertSeeInHtml($product);
            $mail->assertSeeInHtml("60\u{202F}000");
            $mail->assertSeeInHtml("https://weact.test/admin/ugc/reliability-reports?signalement={$report->uuid}");

            return $mail->hasTo('afi@weact.test') || $mail->hasTo('yao@weact.test');
        });
    }

    private function admin(): Admin
    {
        return Admin::factory()->create(['role' => AdminRole::Admin]);
    }

    /** @param  array<string, mixed>  $extra */
    private function create(string $kind, array $extra = []): Booking|Mission
    {
        $product = [
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret Karité',
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
            ...$extra,
        ];
        $this->actingAs($this->producerUser);

        if ($kind === 'booking') {
            $this->post('/api/v1/bookings', [
                'face_id' => $this->face->uuid,
                'type_contenu' => 'UGC',
                'valeur_produit' => 20000,
                ...$product,
            ], ['Accept' => 'application/json'])->assertCreated();

            return Booking::query()->latest('id')->firstOrFail();
        }

        $this->post('/api/v1/producer/missions', [
            'titre' => 'Unboxing du coffret Karité',
            'description' => 'Un unboxing et un avis sur notre coffret.',
            'profil_recherche' => 'Faces lifestyle',
            'date_limite_candidature' => '2027-01-15',
            'nombre_faces_voulu' => 3,
            'type_mission' => 'ugc',
            'genre_voulu' => 'femme',
            'valeur_produit' => 35000,
            ...$product,
        ], ['Accept' => 'application/json'])->assertCreated();

        return Mission::query()->latest('id')->firstOrFail();
    }

    /** @param  array<string, mixed>  $data */
    private function resend(Booking|Mission $owner, array $data): TestResponse
    {
        $path = $owner instanceof Booking ? "bookings/{$owner->uuid}" : "producer/missions/{$owner->uuid}";

        return $this->actingAs($this->producerUser)->post("/api/v1/{$path}/price-review/resubmit", $data, ['Accept' => 'application/json']);
    }

    private function reportNo(string $form): ReliabilityReport
    {
        $this->receive($form, 'no');

        return ReliabilityReport::query()->latest('id')->firstOrFail();
    }

    private function receive(string $form, string $answer): void
    {
        $deal = $this->makeShippedDeal($form);
        ($deal instanceof Candidature ? $deal->mission : $deal)->update(['price_proof_required' => true]);

        $this->actingAs($this->faceUser)->post("/api/v1/face/shipments/{$deal->shipment()->first()->uuid}/confirm-receipt", [
            'reception_photos' => [UploadedFile::fake()->image('coffret.jpg')],
            'value_answer' => $answer,
        ], ['Accept' => 'application/json'])->assertOk();
    }
}
