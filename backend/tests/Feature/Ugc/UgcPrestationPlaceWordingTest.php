<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\EscrowStatus;
use App\Enums\FaceSubscriptionPlan;
use App\Enums\MissionStatus;
use App\Enums\PriceReviewStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcSuspensionAppealStatus;
use App\Enums\UgcSuspensionReason;
use App\Enums\UgcTunnelStatus;
use App\Events\DeliverableRejected;
use App\Events\DeliverableRetoucheRequested;
use App\Events\DeliverableUploaded;
use App\Events\DeliverableValidated;
use App\Mail\NewMissionAvailableMail;
use App\Mail\UgcDeliverableRetoucheRequestedMail;
use App\Models\Admin;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\Face;
use App\Models\Mission;
use App\Models\MissionImageTerms;
use App\Models\Notification;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Services\ImageContract\ImageContractService;
use App\Services\Ugc\PriceReviewService;
use App\Services\Ugc\UgcDisputeAmounts;
use App\Services\Ugc\UgcDisputeEligibility;
use App\Support\MissionAnnouncement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Textes, libellés et délais d'une place de mission prestation (#332) : les mêmes que pour un booking
 * prestation, sans requête par ligne dans les listes. Une place produit garde les siens.
 *
 * Passage confirmé le 26 décembre 2026 à 09:20 UTC : vidéo sur place due le 29 à 09:20 (3 jours). Vidéo
 * sur place validée le 28 à 10:00 : avis dû le 4 janvier 2027 à 10:00 (7 jours).
 */
class UgcPrestationPlaceWordingTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-28 10:00:00');
        Mail::fake();
        $this->setUpDisputeParties();
    }

    private function visitedPlace(): Candidature
    {
        return $this->makeVisitedPrestationPlace('prestation_only', $this->producer, $this->face);
    }

    /** @param  array<string, mixed>  $attributes */
    private function onSiteVideo(Candidature $place, array $attributes = []): Deliverable
    {
        return $place->deliverables()->create([
            'kind' => DeliverableKind::Unboxing,
            'validation_status' => DeliverableValidationStatus::InReview,
            'video_path' => 'ugc/deliverables/sur-place.mp4',
            'chrono_started_at' => '2026-12-26 09:20:00',
            'deadline_at' => '2026-12-29 09:20:00',
            'submitted_at' => '2026-12-28 09:00:00',
            ...$attributes,
        ]);
    }

    private function admin(): Admin
    {
        return Admin::factory()->create();
    }

    private function queriesOf(\Closure $read): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $read();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    // ===================================================================
    // Pages de la Face et du Producteur
    // ===================================================================

    public function test_the_face_reads_the_words_and_the_delays_of_a_prestation(): void
    {
        $place = $this->visitedPlace();
        $this->onSiteVideo($place, ['validation_status' => DeliverableValidationStatus::RetoucheRequested]);

        $row = $this->actingAs($this->faceUser)->getJson('/api/v1/face/candidatures')->assertOk()->json('data.0');

        $this->assertSame('Passage confirmé', $row['shipment']['tunnel_status_label']);
        $this->assertSame('2026-12-29T09:20:00+00:00', $row['shipment']['unboxing_deadline_at']);
        $this->assertSame('Vidéo sur place', $row['deliverables'][0]['kind_label']);

        $page = $this->getJson("/api/v1/face/missions/{$place->mission?->uuid}")->assertOk();
        $page->assertJsonPath('candidature.shipment.tunnel_status_label', 'Passage confirmé')
            ->assertJsonPath('candidature.deliverables.0.kind_label', 'Vidéo sur place')
            ->assertJsonPath('data.type_compensation_label', 'UGC prestation seule');
    }

    /** Une place se confirme : « reconfirmer » reste un mot des missions produit (#330). */
    public function test_a_place_that_cannot_be_confirmed_is_refused_in_its_own_words(): void
    {
        $prestation = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $prestation->update(['status' => CandidatureStatus::Pending]);
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/candidatures/{$prestation->uuid}/reconfirm")
            ->assertUnprocessable()
            ->assertJsonPath('error.message', 'Seule une place acceptée peut être confirmée.');

        $prestation->mission->update(['ugc_nature' => 'product']);
        $this->postJson("/api/v1/face/candidatures/{$prestation->uuid}/reconfirm")
            ->assertUnprocessable()
            ->assertJsonPath('error.message', 'Seules les candidatures acceptées peuvent être reconfirmées.');
    }

    public function test_the_avis_of_a_prestation_place_is_due_seven_days_after_the_validated_video(): void
    {
        $place = $this->makeVisitedPrestationPlace('prestation_only', $this->producer, $this->face, ['tunnel_status' => UgcTunnelStatus::AvisPending]);
        $this->onSiteVideo($place, ['validation_status' => DeliverableValidationStatus::Validated, 'validated_at' => '2026-12-28 10:00:00']);

        $this->actingAs($this->faceUser)->getJson('/api/v1/face/candidatures')->assertOk()
            ->assertJsonPath('data.0.shipment.avis_deadline_at', '2027-01-04T10:00:00+00:00');
    }

    public function test_the_producer_reads_the_words_of_a_prestation(): void
    {
        $place = $this->visitedPlace();
        $this->onSiteVideo($place);

        $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/missions/{$place->mission?->uuid}/candidatures")->assertOk()
            ->assertJsonPath('data.0.shipment.tunnel_status_label', 'Passage confirmé')
            ->assertJsonPath('data.0.deliverables.0.kind_label', 'Vidéo sur place');
    }

    /** Place produit : mêmes mots et mêmes délais qu'avant (réception la veille, 27 décembre à 10:00). */
    public function test_a_product_place_keeps_its_words_and_delays(): void
    {
        $place = $this->makeReceivedDeal('product_mission');
        $this->assertInstanceOf(Candidature::class, $place);
        $this->onSiteVideo($place);

        $row = $this->actingAs($this->faceUser)->getJson('/api/v1/face/candidatures')->assertOk()->json('data.0');

        $this->assertNotSame('Passage confirmé', $row['shipment']['tunnel_status_label']);
        $this->assertSame('2027-01-03T10:00:00+00:00', $row['shipment']['unboxing_deadline_at']);
        $this->assertSame('Unboxing', $row['deliverables'][0]['kind_label']);
        $this->getJson("/api/v1/face/missions/{$place->mission?->uuid}")->assertOk()
            ->assertJsonPath('data.type_compensation_label', 'Produit seul');
    }

    public function test_the_face_todo_asks_for_the_on_site_video_in_three_days(): void
    {
        $this->visitedPlace();

        $entry = collect($this->actingAs($this->faceUser)->getJson('/api/v1/face/dashboard/todo')->assertOk()->json('data'))
            ->firstWhere('type', 'ugc_deliverable');

        $this->assertSame('Livrer la vidéo sur place', $entry['title']);
        // Due le 29 à 09:20 UTC, 10:20 au Bénin, lue le 28 (un Unboxing laisserait 5 jours). Phrase de F6 (#341).
        $this->assertSame('Avant le 29 décembre à 10:20', $entry['urgent_meta']);
    }

    /** Rien n'est expédié : la conversation ne demande pas d'adresse de livraison à la Face. */
    public function test_the_conversation_of_a_prestation_place_asks_for_no_delivery_address(): void
    {
        $asks = function (Mission $mission): bool {
            $candidature = $mission->candidatures()->create([
                'face_id' => $this->face->id, 'status' => CandidatureStatus::Confirmed, 'accepted_at' => now(), 'confirmed_at' => now(),
            ]);
            $conversation = $candidature->conversation()->create();

            return $this->actingAs($this->faceUser)->getJson("/api/v1/face/conversations/{$conversation->uuid}")
                ->assertOk()->json('data.context.awaiting_delivery_address');
        };

        $this->assertFalse($asks($this->makePrestationMission('prestation_only', $this->producer)));
        $this->assertTrue($asks($this->makePrestationMission('prestation_only', $this->producer, ['ugc_nature' => 'product'])));
    }

    // ===================================================================
    // Listes : aucune requête par ligne
    // ===================================================================

    public function test_more_places_add_no_query_to_the_lists(): void
    {
        $mission = $this->visitedPlace()->mission;
        $this->assertInstanceOf(Mission::class, $mission);
        $this->onSiteVideo($mission->candidatures()->sole());

        $lists = [
            'candidatures de la Face' => [$this->faceUser, '/api/v1/face/candidatures'],
            'choses à faire de la Face' => [$this->faceUser, '/api/v1/face/dashboard/todo'],
            'places du Producteur' => [$this->producerUser, "/api/v1/producer/missions/{$mission->uuid}/candidatures"],
            'vidéos à valider' => [$this->producerUser, '/api/v1/producer/deliverables'],
        ];
        $count = fn (User $user, string $url): int => $this->queriesOf(fn () => $this->actingAs($user)->getJson($url)->assertOk());

        // Une première lecture remplit les caches : seul l'écart entre 1 et 3 places est mesuré.
        $before = [];
        foreach ($lists as $name => [$user, $url]) {
            $count($user, $url);
            $before[$name] = $count($user, $url);
        }

        foreach ([1, 2] as $_) {
            // Une place de plus pour cette Face (autre mission) et une place de plus sur cette mission.
            $this->onSiteVideo($this->visitedPlace());
            $other = Face::factory()->create();
            User::factory()->create(['userable_type' => Face::class, 'userable_id' => $other->id]);
            $this->onSiteVideo($this->addPrestationPlace($mission, $other, [
                'tunnel_status' => UgcTunnelStatus::Received, 'recu_le' => '2026-12-26 09:20:00',
            ]));
        }

        foreach ($lists as $name => [$user, $url]) {
            $this->assertSame($before[$name], $count($user, $url), $name);
        }
    }

    public function test_more_places_add_no_query_to_the_admin_lists(): void
    {
        $admin = $this->admin();
        $add = function (): void {
            $face = Face::factory()->create();
            User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);
            $place = $this->makeVisitedPrestationPlace('prestation_only', $this->producer, $face);
            $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation);
            UgcSuspension::create([
                'face_id' => $face->id,
                'shipment_id' => $place->shipment?->id,
                'reason' => UgcSuspensionReason::UnboxingDeadlineMissed,
                'appeal_status' => UgcSuspensionAppealStatus::Pending,
                'suspended_at' => now(),
            ]);
        };
        $count = fn (string $url): int => $this->queriesOf(fn () => $this->actingAs($admin, 'admin')->getJson($url)->assertOk());

        $add();
        $before = [];
        foreach (['/api/v1/admin/ugc/suspensions', '/api/v1/admin/ugc/disputes/history', '/api/v1/admin/ugc/disputes'] as $url) {
            $count($url);
            $before[$url] = $count($url);
        }
        $add();
        $add();

        foreach ($before as $url => $queries) {
            $this->assertSame($queries, $count($url), $url);
        }
    }

    public function test_more_places_add_no_query_to_the_deadline_task(): void
    {
        $run = fn (): int => $this->queriesOf(fn () => $this->artisan('ugc:process-deadlines')->assertSuccessful());

        // Passage confirmé il y a 40 minutes : aucun palier atteint, la tâche ne fait que lire.
        $shipment = ['recu_le' => '2026-12-28 09:20:00'];
        $this->makeVisitedPrestationPlace('prestation_only', $this->producer, $this->face, $shipment);
        $one = $run();
        $this->makeVisitedPrestationPlace('prestation_only', $this->producer, $this->face, $shipment);
        $this->makeVisitedPrestationPlace('prestation_only', $this->producer, $this->face, $shipment);

        $this->assertSame($one, $run());
    }

    // ===================================================================
    // Notifications et e-mails
    // ===================================================================

    public function test_the_notifications_about_a_video_speak_of_the_on_site_video(): void
    {
        $video = $this->onSiteVideo($this->visitedPlace(), ['review_note' => 'le lieu est trop sombre']);

        event(new DeliverableUploaded($video));
        event(new DeliverableValidated($video));
        event(new DeliverableRejected($video));
        event(new DeliverableRetoucheRequested($video));

        $messages = Notification::query()->pluck('data', 'type')->map(fn (array $data): string => $data['message']);
        $this->assertSame(
            "Une nouvelle vidéo sur place a été déposée pour « Soin visage éclat 60 min »\u{00A0}: à valider sous 48\u{00A0}h",
            $messages['ugc_deliverable_uploaded'],
        );
        $this->assertSame(
            "Votre vidéo sur place « Soin visage éclat 60 min » est validée\u{00A0}: vous pouvez maintenant déposer votre Avis (7\u{00A0}jours).",
            $messages['ugc_deliverable_validated'],
        );
        $this->assertSame(
            "Votre vidéo sur place a été refusée\u{00A0}: le lieu est trop sombre. Déposez une nouvelle version.",
            $messages['ugc_deliverable_rejected'],
        );
        $this->assertStringContainsString('Vidéo sur place', (string) $messages->first(fn (string $m): bool => str_starts_with($m, 'Retouche demandée')));
    }

    public function test_the_email_about_a_video_names_the_on_site_video(): void
    {
        $video = $this->onSiteVideo($this->visitedPlace(), ['review_note' => 'le lieu est trop sombre']);

        $html = (new UgcDeliverableRetoucheRequestedMail($video, 'Aïcha', 'Soin visage éclat 60 min', 'https://weact.bj'))->render();

        $this->assertStringContainsString('Vidéo sur place', $html);
        $this->assertStringNotContainsString('Unboxing', $html);
    }

    // ===================================================================
    // Annonce d'une nouvelle mission aux Faces
    // ===================================================================

    /** Push et e-mail d'annonce : la contrepartie est une prestation, jamais « Produit offert ». */
    public function test_the_announcement_of_a_prestation_mission_never_speaks_of_a_product(): void
    {
        $only = $this->makePrestationMission('prestation_only', $this->producer);
        $paid = $this->makePrestationMission('paid_prestation', $this->producer);

        $this->assertStringEndsWith('Haie Vive, Cotonou · Prestation offerte', MissionAnnouncement::pushBody($only));
        $this->assertStringEndsWith('Prestation + '.MissionAnnouncement::money(40000), MissionAnnouncement::pushBody($paid));
        $html = (new NewMissionAvailableMail($only, $this->face, FaceSubscriptionPlan::Pro))->render();
        $this->assertStringContainsString('Prestation offerte', $html);
        $this->assertStringNotContainsString('Produit offert', $html);

        $product = $this->makeReceivedDeal('product_mission')->mission;
        $this->assertStringEndsWith('Produit offert', MissionAnnouncement::pushBody($product));
    }

    // ===================================================================
    // Argent de la place de test, lu par le code des litiges
    // ===================================================================

    public function test_the_paid_test_place_reads_the_amounts_of_the_spec(): void
    {
        $amounts = app(UgcDisputeAmounts::class);
        $paid = $this->makeVisitedPrestationPlace('paid_prestation', $this->producer, $this->face);

        $this->assertSame(44000, $amounts->paid($paid));
        $this->assertSame(0, $amounts->returned($paid));
        $this->assertSame(36000, $amounts->escrow($paid)['amount'] ?? null);
        $this->assertSame(EscrowStatus::Locked, $amounts->escrow($paid)['status'] ?? null);
        $this->assertNull($amounts->escrow($this->makeVisitedPrestationPlace('prestation_only', $this->producer, $this->face)));
    }

    // ===================================================================
    // Litiges qui supposent un produit
    // ===================================================================

    /** Il n'y a pas de produit : ni réception à contester, ni produit abîmé, même passage confirmé la veille. */
    public function test_a_prestation_place_has_no_product_to_dispute(): void
    {
        $visited = ['recu_le' => '2026-12-27 10:00:00'];
        $prestation = $this->makeVisitedPrestationPlace('paid_prestation', $this->producer, $this->face, $visited);
        $product = $this->makeReceivedDeal('paid_mission', $visited);
        $eligibility = app(UgcDisputeEligibility::class);

        $this->assertSame(UgcDisputeEligibility::NO_PRODUCT, $eligibility->contest($prestation)['blocked_reason']);
        $this->assertSame(UgcDisputeEligibility::NO_PRODUCT, $eligibility->damage($prestation)['blocked_reason']);
        $this->reportDamagedProduct($prestation)->assertUnprocessable();
        $this->assertDatabaseCount('ugc_disputes', 0);

        $this->assertTrue($eligibility->contest($product)['allowed']);
        $this->assertTrue($eligibility->damage($product)['allowed']);
    }

    // ===================================================================
    // Contrat d'image
    // ===================================================================

    public function test_the_image_contract_of_a_place_names_the_prestation_and_starts_at_the_visit(): void
    {
        $terms = new MissionImageTerms([
            'finalite' => 'Promouvoir le soin', 'supports' => ['social'], 'territoire' => 'benin', 'duree_annees' => 1,
        ]);
        $summary = fn (Candidature $place): array => app(ImageContractService::class)->guardianSummaryForCandidature($place, $terms);

        $only = $summary($this->visitedPlace());
        $this->assertStringStartsWith('Prestation offerte : Soin visage éclat 60 min', $only['contrepartie'][0]);
        $this->assertSame('à la confirmation du passage de la Face', $only['prise_effet']);

        // Une rémunération fait démarrer les droits après le paiement, prestation ou produit.
        $paid = $summary($this->makePrestationPlace('paid_prestation', $this->producer, $this->face));
        $this->assertStringStartsWith('Prestation offerte : ', $paid['contrepartie'][0]);
        $this->assertSame('après le paiement de la Face', $paid['prise_effet']);

        $product = $this->makeReceivedDeal('product_mission');
        $this->assertInstanceOf(Candidature::class, $product);
        $this->assertStringStartsWith('Produit remis : Coffret karité', $summary($product)['contrepartie'][0]);
        $this->assertSame('à la réception du produit par la Face', $summary($product)['prise_effet']);
    }

    // ===================================================================
    // Écrans admin et suspension
    // ===================================================================

    public function test_a_suspension_names_the_nature_and_the_missed_day_of_the_place(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        UgcSuspension::create([
            'face_id' => $this->face->id,
            'shipment_id' => $place->shipment?->id,
            'reason' => UgcSuspensionReason::VisitNotConfirmed,
            'appeal_status' => UgcSuspensionAppealStatus::Pending,
            'suspended_at' => '2027-01-07 23:00:00',
        ]);

        // Échéance manquée : la fin de la période de validité, le 5 janvier à minuit au Bénin.
        $this->actingAs($this->faceUser)->getJson('/api/v1/face/ugc/suspension')->assertOk()
            ->assertJsonPath('data.suspension.deal.missed_deadline_at', '2027-01-05T23:00:00+00:00');

        $this->actingAs($this->admin(), 'admin')->getJson('/api/v1/admin/ugc/suspensions')->assertOk()
            ->assertJsonPath('data.0.deal.owner_kind', 'candidature')
            ->assertJsonPath('data.0.deal.nature', 'prestation');
    }

    public function test_the_admin_reads_the_nature_and_the_period_of_a_place_in_dispute(): void
    {
        $this->makeDispute($this->visitedPlace(), UgcDisputeType::FalseVisitConfirmation);

        $this->actingAs($this->admin(), 'admin')->getJson('/api/v1/admin/ugc/disputes')->assertOk()
            ->assertJsonPath('data.0.deal.kind', 'mission')
            ->assertJsonPath('data.0.deal.formula_label', 'UGC prestation seule')
            ->assertJsonPath('data.0.deal.nature', 'prestation')
            ->assertJsonPath('data.0.deal.validity_starts_on', '2026-12-24')
            ->assertJsonPath('data.0.deal.validity_ends_on', '2027-01-05')
            ->assertJsonPath('data.0.shipment.step_label', 'Vidéo sur place attendue');
    }

    public function test_the_admin_reads_the_prestation_of_a_mission_to_verify(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer, [
            'status' => MissionStatus::PendingPayment,
            'commission_paid_at' => null,
            'price_proof_required' => true,
            'price_review_status' => PriceReviewStatus::Pending,
        ]);

        $this->actingAs($this->admin(), 'admin')->getJson("/api/v1/admin/ugc/price-reviews/missions/{$mission->uuid}")->assertOk()
            ->assertJsonPath('data.nature', 'prestation')
            ->assertJsonPath('data.prestation', [
                'description' => 'Nettoyage, gommage, masque et massage du visage.',
                'location' => 'on_site',
                'location_label' => 'Sur place',
                'address' => 'Rue 12.104, Haie Vive, Cotonou',
                'validity_starts_on' => '2026-12-24',
                'validity_ends_on' => '2027-01-05',
            ]);
    }

    /** L'admin décide sur ce qu'il a lu : toute correction de la prestation change la version. */
    public function test_the_version_read_by_the_admin_follows_the_prestation_of_a_mission(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        $versions = [PriceReviewService::versionOf($mission)];

        foreach ([
            ['prestation_description' => 'Soin raccourci à 30 minutes.'],
            ['prestation_address' => 'Rue 5, Akpakpa, Cotonou'],
            ['prestation_location' => 'at_face_home'],
            ['validity_starts_on' => '2026-12-26'],
            ['validity_ends_on' => '2027-01-10'],
        ] as $change) {
            $mission->update($change);
            $versions[] = PriceReviewService::versionOf($mission->refresh());
        }

        $this->assertCount(6, array_unique($versions));
    }
}
