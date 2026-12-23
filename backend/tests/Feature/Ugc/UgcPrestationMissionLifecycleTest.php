<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\AdminRole;
use App\Enums\MissionStatus;
use App\Enums\PriceReviewStatus;
use App\Enums\ReliabilityReportStatus;
use App\Events\MissionPublished;
use App\Jobs\SendWebPush;
use App\Listeners\Mission\NotifyFacesOfNewMission;
use App\Mail\NewMissionAvailableMail;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Mission;
use App\Models\Producer;
use App\Models\ReliabilityReport;
use App\Models\User;
use App\Services\Ugc\PriceReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Mission UGC prestation après sa création (#333) : preuve de prix et vérification de l'admin, blocage des
 * nouveaux UGC, borne de la clôture partout où la mission repart en ligne, et qui reçoit l'adresse exacte.
 *
 * Temps figé au mardi 22 décembre 2026, 10:00 UTC. Mission du trait : période du 24 décembre au 5 janvier,
 * clôture le 29 décembre, dernier jour possible.
 */
class UgcPrestationMissionLifecycleTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const ADDRESS = 'Villa Bougainvillier, portail 4471';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 10:00:00');
        Storage::fake('public');
        Storage::fake('local');
        Queue::fake();
        Mail::fake();
        $this->setUpDisputeParties();
        $this->face->update(['is_available' => true]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);
    }

    /**
     * Sans preuve de prix : la mission attend l'admin. Clôture au dernier jour possible, le 2 février.
     *
     * @param  array<string, mixed>  $extra
     */
    private function publish(array $extra = []): TestResponse
    {
        return $this->actingAs($this->producerUser)->postJson('/api/v1/producer/missions', [
            'titre' => 'Soin visage offert contre 2 vidéos',
            'description' => 'Nous cherchons 3 Faces pour filmer leur soin dans notre spa.',
            'profil_recherche' => 'Créatrices beauté à Cotonou',
            'date_limite_candidature' => '2027-02-02',
            'nombre_faces_voulu' => 3,
            'type_mission' => 'ugc',
            'genre_voulu' => 'tous',
            'type_compensation' => 'product',
            'ugc_nature' => 'prestation',
            'nom_produit' => 'Soin visage éclat 60 min',
            'valeur_produit' => 60000,
            'prestation_description' => 'Nettoyage, gommage, masque et massage du visage.',
            'prestation_location' => 'on_site',
            'lieu' => 'Cotonou, Haie Vive',
            'prestation_address' => self::ADDRESS,
            'validity_starts_on' => '2027-01-11',
            'validity_ends_on' => '2027-02-09',
            ...$extra,
        ]);
    }

    private function review(Mission $mission, string $decision, array $extra = []): void
    {
        $this->actingAs(Admin::factory()->create(['role' => AdminRole::Admin]))
            ->postJson("/api/v1/admin/ugc/price-reviews/missions/{$mission->uuid}/{$decision}", [
                'version' => PriceReviewService::versionOf($mission->fresh()),
                ...$extra,
            ])
            ->assertOk();
    }

    /** @param  array<string, mixed>  $data */
    private function resubmit(Mission $mission, array $data): TestResponse
    {
        return $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/missions/{$mission->uuid}/price-review/resubmit", $data);
    }

    // ===================================================================
    // Preuve de prix et vérification de l'admin
    // ===================================================================

    public function test_without_a_price_proof_the_mission_waits_for_the_admin(): void
    {
        $this->publish(['type_compensation' => 'hybrid', 'montant_remuneration' => 40000, 'nombre_videos' => 2])
            ->assertCreated()
            ->assertJsonPath('data.price_review_status', 'pending');
        $mission = Mission::query()->sole();
        $this->assertSame(MissionStatus::Draft, $mission->status);

        $this->review($mission, 'approve');

        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
    }

    public function test_a_refused_mission_is_resent_with_a_corrected_value_and_prestation_description(): void
    {
        $this->publish()->assertCreated();
        $mission = Mission::query()->sole();
        $this->review($mission, 'refuse', ['note' => 'Précisez la durée du soin.']);

        $this->resubmit($mission, [
            'valeur_produit' => 90000,
            'prestation_description' => 'Soin de 60 minutes : nettoyage, gommage et massage.',
            'price_proof_links' => ['https://spa-lumiere.example.com/carte'],
        ])
            ->assertOk()
            ->assertJsonPath('data.price_review_status', null)
            ->assertJsonPath('data.prestation_description', 'Soin de 60 minutes : nettoyage, gommage et massage.')
            // L'appel de la mission n'est pas touché.
            ->assertJsonPath('data.description', 'Nous cherchons 3 Faces pour filmer leur soin dans notre spa.')
            ->assertJsonPath('data.prestation_address', self::ADDRESS)
            // 5 % de 90 000 F = 4 500 F.
            ->assertJsonPath('data.commission_ugc', 4500);
    }

    public function test_the_corrected_texts_follow_the_rules_of_the_creation(): void
    {
        $this->publish()->assertCreated();
        $mission = Mission::query()->sole();

        $this->resubmit($mission, ['prestation_description' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['prestation_description' => 'La description de la prestation est obligatoire.']);
        $this->resubmit($mission, ['prestation_description' => str_repeat('a', 1001)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['prestation_description' => 'La description ne peut pas dépasser 1000 caractères.']);

        foreach (['prestation_description', 'description'] as $field) {
            $this->resubmit($mission, [$field => 'Appelez le 01 97 00 00 01.'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors([$field => 'Pour votre sécurité, ne partagez pas de coordonnées']);
        }
    }

    public function test_a_producer_blocked_from_new_ugc_cannot_publish_a_prestation(): void
    {
        foreach (['2026-03-01 09:00:00', '2026-12-01 09:00:00'] as $decidedAt) {
            /** @var Booking $deal */
            $deal = $this->makeReceivedDeal('product_booking');
            $report = new ReliabilityReport([
                'producer_user_id' => $this->producerUser->id,
                'declared_value' => 60000,
                'status' => ReliabilityReportStatus::Proven,
                'decided_at' => $decidedAt,
            ]);
            $report->owner()->associate($deal);
            $report->save();
        }

        $this->publish()->assertUnprocessable()->assertJsonPath('error.code', 'UGC_CREATION_BLOCKED');

        $this->assertSame(0, Mission::count());
    }

    // ===================================================================
    // Borne de la clôture, relue quand la mission repart en ligne
    // ===================================================================

    public function test_a_closed_mission_is_reopened_only_with_7_days_left_after_its_deadline(): void
    {
        $url = fn (Mission $mission): string => "/api/v1/producer/missions/{$mission->uuid}/reopen";
        $inTime = $this->makePrestationMission('prestation_only', $this->producer, ['status' => MissionStatus::Closed]);
        $tooLate = $this->makePrestationMission('prestation_only', $this->producer, ['status' => MissionStatus::Closed, 'date_limite_candidature' => '2026-12-30']);

        $this->actingAs($this->producerUser)->postJson($url($inTime))->assertOk();
        $this->postJson($url($tooLate))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'status' => "Les candidatures de cette mission se clôturent moins de 7\u{00A0}jours avant la fin de la période\u{00A0}: elle ne peut pas être rouverte.",
            ]);

        $this->assertSame(MissionStatus::Closed, $tooLate->fresh()->status);
        $this->getJson("/api/v1/producer/missions/{$tooLate->uuid}")
            ->assertJsonPath('data.can_reopen', false)
            ->assertJsonPath('data.can_add_places', false);
    }

    public function test_places_are_added_only_with_7_days_left_after_the_deadline(): void
    {
        $url = fn (Mission $mission): string => "/api/v1/producer/missions/{$mission->uuid}/add-places";
        $inTime = $this->makePrestationMission('paid_prestation', $this->producer);
        $tooLate = $this->makePrestationMission('paid_prestation', $this->producer, ['date_limite_candidature' => '2026-12-30']);

        $this->actingAs($this->producerUser)->postJson($url($inTime), ['places' => 2])->assertOk();
        $this->postJson($url($tooLate), ['places' => 2])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'mission' => "Les candidatures de cette mission se clôturent moins de 7\u{00A0}jours avant la fin de la période\u{00A0}: elle ne peut pas recevoir de nouvelles places.",
            ]);

        $this->assertSame(5, $inTime->fresh()->nombre_faces_voulu);
        $this->assertSame(3, $tooLate->fresh()->nombre_faces_voulu);
    }

    public function test_a_held_mission_is_resent_only_with_7_days_left_after_its_deadline(): void
    {
        $held = ['status' => MissionStatus::Draft, 'price_review_status' => PriceReviewStatus::Refused];
        $inTime = $this->makePrestationMission('paid_prestation', $this->producer, $held);
        $tooLate = $this->makePrestationMission('paid_prestation', $this->producer, [...$held, 'date_limite_candidature' => '2026-12-30']);
        $proof = ['price_proof_links' => ['https://spa-lumiere.example.com/carte']];

        $this->resubmit($inTime, $proof)->assertOk();
        $this->resubmit($tooLate, $proof)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'status' => "Les candidatures de cette mission se clôturent moins de 7\u{00A0}jours avant la fin de la période\u{00A0}: cette demande ne peut plus être renvoyée.",
            ]);

        $this->assertSame(PriceReviewStatus::Refused, $tooLate->fresh()->price_review_status);
    }

    // ===================================================================
    // Adresse exacte : le Producteur de la mission et l'admin, personne d'autre
    // ===================================================================

    /** Mission créée par l'API, publiée après l'accord de l'admin. */
    private function publishedMission(): Mission
    {
        $this->publish(['type_compensation' => 'hybrid', 'montant_remuneration' => 40000, 'nombre_videos' => 2])->assertCreated();
        $mission = Mission::query()->sole();
        $this->review($mission, 'approve');

        return $mission->fresh();
    }

    public function test_the_producer_reads_every_field_of_the_mission_again(): void
    {
        $mission = $this->publishedMission();

        foreach (["/api/v1/producer/missions/{$mission->uuid}" => 'data', '/api/v1/producer/missions' => 'data.0'] as $url => $path) {
            $this->actingAs($this->producerUser)->getJson($url)
                ->assertOk()
                ->assertJsonPath("{$path}.ugc_nature", 'prestation')
                ->assertJsonPath("{$path}.nom_produit", 'Soin visage éclat 60 min')
                ->assertJsonPath("{$path}.prestation_description", 'Nettoyage, gommage, masque et massage du visage.')
                ->assertJsonPath("{$path}.prestation_location", 'on_site')
                ->assertJsonPath("{$path}.lieu", 'Cotonou, Haie Vive')
                ->assertJsonPath("{$path}.prestation_address", self::ADDRESS)
                ->assertJsonPath("{$path}.validity_starts_on", '2027-01-11')
                ->assertJsonPath("{$path}.validity_ends_on", '2027-02-09');
        }
    }

    public function test_no_public_or_face_answer_carries_the_exact_address(): void
    {
        $mission = $this->publishedMission();

        // Le site public et la liste des missions standard ne montrent aucune mission UGC.
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/public/missions')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/public/missions/{$mission->slug}")->assertNotFound();
        $this->actingAs($this->faceUser)->getJson('/api/v1/face/missions')->assertOk()->assertJsonCount(0, 'data');

        $faceUrls = [
            "/api/v1/face/missions/{$mission->uuid}",
            '/api/v1/face/ugc/missions',
        ];
        foreach ($faceUrls as $url) {
            $this->assertCarriesNoAddress($this->actingAs($this->faceUser)->getJson($url)->assertOk(), $url);
        }
        $this->assertCarriesNoAddress(
            $this->actingAs($this->faceUser)->postJson("/api/v1/face/missions/{$mission->uuid}/apply", ['message_motivation' => 'Je suis disponible toute la période.'])->assertCreated(),
            'candidature',
        );
        $this->assertCarriesNoAddress($this->getJson('/api/v1/face/candidatures')->assertOk(), 'candidatures');
        $this->assertCarriesNoAddress($this->getJson("/api/v1/face/missions/{$mission->uuid}")->assertOk(), 'fiche après candidature');
    }

    public function test_a_locked_card_carries_no_address(): void
    {
        $mission = $this->publishedMission();
        $free = Face::factory()->create(['is_available' => true]);
        $freeUser = User::factory()->create(['userable_type' => Face::class, 'userable_id' => $free->id]);

        $answer = $this->actingAs($freeUser)->getJson('/api/v1/face/ugc/missions')->assertOk()->assertJsonPath('data.0.id', $mission->uuid);

        $this->assertCarriesNoAddress($answer, 'carte verrouillée');
    }

    public function test_the_announcement_of_a_new_mission_carries_no_address(): void
    {
        config(['webpush.vapid.public_key' => 'public-key-test', 'webpush.vapid.private_key' => 'private-key-test']);
        $this->faceUser->updatePushSubscription('https://fcm.googleapis.com/fcm/send/face', 'k', 'a');
        $mission = $this->publishedMission();

        app(NotifyFacesOfNewMission::class)->handle(new MissionPublished($mission));

        // Les deux envois sont bien partis : l'absence d'adresse prouve quelque chose.
        Queue::assertPushed(SendWebPush::class, function (SendWebPush $job): bool {
            $payload = (string) json_encode($job->payload, JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString('Cotonou, Haie Vive', $payload);

            return ! str_contains($payload, self::ADDRESS);
        });
        Mail::assertQueued(NewMissionAvailableMail::class, fn (NewMissionAvailableMail $mail): bool => str_contains($mail->render(), 'Soin visage')
            && ! str_contains($mail->render(), self::ADDRESS));
        $this->assertStringNotContainsString(self::ADDRESS, (string) json_encode(DB::table('notifications')->get(), JSON_UNESCAPED_UNICODE));
        // Le modèle déplié (charge d'un événement) la cache aussi.
        $this->assertStringNotContainsString(self::ADDRESS, (string) json_encode($mission, JSON_UNESCAPED_UNICODE));
    }

    public function test_another_producer_never_reads_the_mission(): void
    {
        $mission = $this->publishedMission();
        $other = User::factory()->create(['userable_type' => Producer::class, 'userable_id' => Producer::factory()->create()->id]);

        $this->assertStringNotContainsString(self::ADDRESS, (string) $this->actingAs($other)->getJson("/api/v1/producer/missions/{$mission->uuid}")->getContent());
    }

    private function assertCarriesNoAddress(TestResponse $response, string $where): void
    {
        $body = (string) $response->getContent();

        // La mission est bien dans la réponse : l'absence d'adresse prouve quelque chose.
        $this->assertStringContainsString('Soin visage', $body, $where);
        $this->assertStringNotContainsString(self::ADDRESS, $body, $where);
        $this->assertStringNotContainsString('prestation_address', $body, $where);
    }
}
