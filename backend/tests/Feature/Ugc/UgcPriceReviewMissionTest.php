<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\AdminRole;
use App\Enums\MissionStatus;
use App\Enums\PriceReviewStatus;
use App\Enums\ReliabilityReportStatus;
use App\Models\Admin;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\ReliabilityReport;
use App\Models\User;
use App\Services\FedapayService;
use App\Services\Ugc\PriceReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\DispatchesFedapayWebhooks;
use Tests\TestCase;

/**
 * Vérification par l'admin d'une mission UGC sans preuve de prix (#316, contrat C9) : jamais publiée
 * ni visible d'une Face avant la validation, commission impayable tant qu'elle attend.
 */
class UgcPriceReviewMissionTest extends TestCase
{
    use DispatchesFedapayWebhooks;
    use RefreshDatabase;

    private User $producerUser;

    private User $faceUser;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Queue::fake();
        Mail::fake();
        $this->travelTo('2026-12-18 10:00:00');

        $producer = Producer::factory()->create();
        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $producer->id,
        ]);

        $face = Face::factory()->create(['is_available' => true]);
        $this->faceUser = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
        ]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $face->id]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function missionData(array $extra = []): array
    {
        return [
            'titre' => 'Unboxing du coffret Karité',
            'description' => 'Nous cherchons des Faces pour un unboxing et un avis.',
            'profil_recherche' => 'Faces lifestyle, lumière naturelle',
            'date_limite_candidature' => '2027-01-15',
            'nombre_faces_voulu' => 3,
            'type_mission' => 'ugc',
            'genre_voulu' => 'femme',
            'type_compensation' => 'hybrid',
            'nombre_videos' => 2,
            'montant_remuneration' => 15000,
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 35000,
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
            ...$extra,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createMission(array $data): TestResponse
    {
        return $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions', $data, ['Accept' => 'application/json']);
    }

    private function admin(): Admin
    {
        return Admin::factory()->create(['role' => AdminRole::Admin]);
    }

    /**
     * @return list<string>
     */
    private function missionsSeenByTheFace(): array
    {
        return array_column($this->actingAs($this->faceUser)->getJson('/api/v1/face/ugc/missions')->assertOk()->json('data'), 'id');
    }

    public function test_a_hybrid_mission_without_proof_stays_unpublished_and_invisible_until_approved(): void
    {
        $this->createMission($this->missionData())
            ->assertCreated()
            ->assertJsonPath('data.price_review_status', 'pending');
        $mission = Mission::firstOrFail();
        $this->assertSame(MissionStatus::Draft, $mission->status);

        $this->assertSame([], $this->missionsSeenByTheFace());
        $this->actingAs($this->faceUser)->getJson('/api/v1/face/missions/'.$mission->uuid)->assertNotFound();

        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid.'/approve', ['version' => PriceReviewService::versionOf($mission->fresh())])
            ->assertOk();

        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
        $this->assertSame([$mission->uuid], $this->missionsSeenByTheFace());
        $this->assertSame(1, Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'ugc_price_review_approved')->count());
    }

    public function test_the_to_process_filter_shows_only_a_refused_or_payable_mission(): void
    {
        $this->createMission($this->missionData(['type_compensation' => 'product', 'nombre_videos' => null, 'montant_remuneration' => null]))->assertCreated();
        $this->createMission($this->missionData(['titre' => 'Avis du savon noir']))->assertCreated();
        [$product, $hybrid] = Mission::query()->orderBy('id')->get()->all();
        $toProcess = fn () => array_column($this->actingAs($this->producerUser)
            ->getJson('/api/v1/producer/missions?status=to_process')
            ->assertOk()
            ->json('data'), 'id');

        // En attente de l'admin : ni commission à régler, ni correction.
        $this->assertSame([], $toProcess());

        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$hybrid->uuid.'/refuse', ['version' => PriceReviewService::versionOf($hybrid->fresh()), 'note' => 'La valeur ne correspond pas aux tarifs publiés.'])
            ->assertOk();
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$product->uuid.'/approve', ['version' => PriceReviewService::versionOf($product->fresh())])
            ->assertOk();

        $this->assertEqualsCanonicalizing([$product->uuid, $hybrid->uuid], $toProcess());
    }

    public function test_the_producer_can_cancel_a_held_mission_by_deleting_it(): void
    {
        $this->createMission($this->missionData(['type_compensation' => 'product', 'nombre_videos' => null, 'montant_remuneration' => null]))->assertCreated();
        $this->createMission($this->missionData(['titre' => 'Avis du savon noir']))->assertCreated();
        [$product, $hybrid] = Mission::query()->orderBy('id')->get()->all();
        $this->assertSame(MissionStatus::PendingPayment, $product->status);
        $this->assertSame(MissionStatus::Draft, $hybrid->status);

        $this->actingAs($this->producerUser)->getJson('/api/v1/producer/missions/'.$product->uuid)
            ->assertOk()
            ->assertJsonPath('data.can_delete', true)
            ->assertJsonPath('data.summary.can_edit', false);

        $this->actingAs($this->producerUser)->deleteJson('/api/v1/producer/missions/'.$product->uuid)->assertOk();
        $this->actingAs($this->producerUser)->deleteJson('/api/v1/producer/missions/'.$hybrid->uuid)->assertOk();
        $this->assertSame(0, Mission::query()->count());
    }

    public function test_an_approved_product_mission_waiting_for_its_commission_still_cannot_be_deleted(): void
    {
        $this->createMission($this->missionData(['type_compensation' => 'product', 'nombre_videos' => null, 'montant_remuneration' => null]))->assertCreated();
        $mission = Mission::firstOrFail();
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid.'/approve', ['version' => PriceReviewService::versionOf($mission->fresh())])
            ->assertOk();

        $this->actingAs($this->producerUser)->deleteJson('/api/v1/producer/missions/'.$mission->uuid)->assertStatus(422);
        $this->assertNotNull($mission->fresh());
    }

    public function test_a_hybrid_mission_with_a_proof_is_published_at_once(): void
    {
        $this->createMission($this->missionData(['price_proof_links' => ['https://boutique.example.com/karite']]))
            ->assertCreated()
            ->assertJsonPath('data.price_review_status', null);

        $this->assertSame(MissionStatus::Published, Mission::firstOrFail()->status);
    }

    public function test_a_product_mission_without_proof_cannot_be_paid_before_the_approval(): void
    {
        $this->createMission($this->missionData(['type_compensation' => 'product', 'nombre_videos' => null, 'montant_remuneration' => null]))
            ->assertCreated()
            ->assertJsonPath('data.price_review_status', 'pending');
        $mission = Mission::firstOrFail();
        $this->assertSame(MissionStatus::PendingPayment, $mission->status);

        $this->mock(FedapayService::class, fn ($mock) => $mock->shouldNotReceive('initiatePaymentForUgcMission'));
        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions/'.$mission->uuid.'/pay-commission')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRICE_REVIEW_PENDING');

        // Un paiement qui arriverait quand même ne publie rien et ne lève jamais d'exception.
        $mission->forceFill(['fedapay_transaction_id' => 5151])->saveQuietly();
        $this->dispatchWebhook('transaction.approved', 5151, 'ref-held-mission');
        $this->assertSame(MissionStatus::PendingPayment, $mission->fresh()->status);
        $this->assertNull($mission->fresh()->commission_paid_at);
        $this->assertSame([], $this->missionsSeenByTheFace());
    }

    // --- Date limite de candidature passée (correctif de revue, point 23) ---
    // Date limite le vendredi 15 janvier 2027 : au Bénin (UTC+1), ce jour finit le 15 à 22:59:59 UTC.

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function heldMissionForms(): array
    {
        return [
            'mission produit seul' => [['type_compensation' => 'product', 'nombre_videos' => null, 'montant_remuneration' => null]],
            'mission hybride' => [[]],
        ];
    }

    /**
     * @param  array<string, mixed>  $form
     */
    #[DataProvider('heldMissionForms')]
    public function test_the_admin_approves_a_held_mission_on_the_last_day_of_its_deadline(array $form): void
    {
        $this->createMission($this->missionData($form))->assertCreated();
        $mission = Mission::firstOrFail();

        $this->travelTo('2027-01-15 22:59:59');
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid.'/approve', ['version' => PriceReviewService::versionOf($mission->fresh())])
            ->assertOk();
        $this->assertSame(PriceReviewStatus::Approved, $mission->fresh()->price_review_status);
    }

    /**
     * @param  array<string, mixed>  $form
     */
    #[DataProvider('heldMissionForms')]
    public function test_the_admin_cannot_approve_a_held_mission_the_day_after_its_deadline(array $form): void
    {
        $this->createMission($this->missionData($form))->assertCreated();
        $mission = Mission::firstOrFail();
        $before = $mission->status;

        $this->travelTo('2027-01-15 23:00:00');
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid.'/approve', ['version' => PriceReviewService::versionOf($mission->fresh())])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'MISSION_DEADLINE_PASSED')
            ->assertJsonPath('errors.status.0', "La date limite de candidature de cette mission est passée\u{00A0}: refusez cette demande.");

        $fresh = $mission->fresh();
        $this->assertSame(PriceReviewStatus::Pending, $fresh->price_review_status);
        $this->assertSame($before, $fresh->status);
        $this->assertSame([], $this->missionsSeenByTheFace());
    }

    public function test_a_product_mission_commission_is_paid_on_the_last_day_of_its_deadline(): void
    {
        $mission = $this->approvedProductMission();

        $this->travelTo('2027-01-15 22:59:59');
        $this->mock(FedapayService::class, fn ($mock) => $mock->shouldReceive('initiatePaymentForUgcMission')
            ->once()
            ->andReturn(['fedapay_transaction_id' => 6262, 'checkout_url' => 'https://fedapay.test/m']));
        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions/'.$mission->uuid.'/pay-commission')
            ->assertOk();
    }

    public function test_a_product_mission_commission_cannot_be_paid_the_day_after_its_deadline(): void
    {
        $mission = $this->approvedProductMission();

        $this->travelTo('2027-01-15 23:00:00');
        $this->mock(FedapayService::class, fn ($mock) => $mock->shouldNotReceive('initiatePaymentForUgcMission'));
        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions/'.$mission->uuid.'/pay-commission')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'MISSION_DEADLINE_PASSED')
            ->assertJsonPath('errors.status.0', "La date limite de candidature de cette mission est passée\u{00A0}: la commission ne peut plus être réglée.");

        $this->assertNull($mission->fresh()->fedapay_transaction_id);
    }

    private function approvedProductMission(): Mission
    {
        $this->createMission($this->missionData(['type_compensation' => 'product', 'nombre_videos' => null, 'montant_remuneration' => null]))->assertCreated();
        $mission = Mission::firstOrFail();
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid.'/approve', ['version' => PriceReviewService::versionOf($mission->fresh())])
            ->assertOk();

        return $mission->fresh();
    }

    public function test_an_approved_product_mission_is_published_once_its_commission_is_paid(): void
    {
        $this->createMission($this->missionData(['type_compensation' => 'product', 'nombre_videos' => null, 'montant_remuneration' => null]))
            ->assertCreated();
        $mission = Mission::firstOrFail();

        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid.'/approve', ['version' => PriceReviewService::versionOf($mission->fresh())])
            ->assertOk();
        $this->assertSame(MissionStatus::PendingPayment, $mission->fresh()->status);
        $this->assertSame([], $this->missionsSeenByTheFace());

        $this->mock(FedapayService::class, fn ($mock) => $mock->shouldReceive('initiatePaymentForUgcMission')
            ->once()
            ->andReturn(['fedapay_transaction_id' => 6161, 'checkout_url' => 'https://fedapay.test/m']));
        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions/'.$mission->uuid.'/pay-commission')
            ->assertOk();
        $this->dispatchWebhook('transaction.approved', 6161, 'ref-mission');

        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
        $this->assertSame([$mission->uuid], $this->missionsSeenByTheFace());
    }

    public function test_a_refused_mission_resent_with_a_proof_gets_its_new_commission(): void
    {
        $this->createMission($this->missionData(['type_compensation' => 'product', 'nombre_videos' => null, 'montant_remuneration' => null]))
            ->assertCreated();
        $mission = Mission::firstOrFail();
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid.'/refuse', ['version' => PriceReviewService::versionOf($mission->fresh()), 'note' => 'Le coffret est vendu 90 000 F CFA en boutique.'])
            ->assertOk();

        $this->actingAs($this->producerUser)
            ->getJson('/api/v1/producer/missions/'.$mission->uuid)
            ->assertJsonPath('data.price_review_status', 'refused')
            ->assertJsonPath('data.price_review_note', 'Le coffret est vendu 90 000 F CFA en boutique.');

        $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions/'.$mission->uuid.'/price-review/resubmit', [
                'valeur_produit' => 90000,
                'price_proof_links' => ['https://boutique.example.com/karite'],
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.price_review_status', null);

        $fresh = $mission->fresh();
        // max(2 500, 5 % de 90 000 = 4 500) = 4 500 F CFA.
        $this->assertSame(4500, $fresh->commission_ugc);
        $this->assertSame(MissionStatus::PendingPayment, $fresh->status);
    }

    /**
     * @param  array<string, mixed>  $form
     */
    #[DataProvider('heldMissionForms')]
    public function test_the_producer_resends_a_refused_mission_on_the_last_day_of_its_deadline(array $form): void
    {
        $mission = $this->refusedMission($form);

        $this->travelTo('2027-01-15 22:59:59');
        $this->resendWithProof($mission)->assertOk();

        $this->assertNull($mission->fresh()->price_review_status);
        $this->assertSame(90000, $mission->fresh()->valeur_produit);
    }

    /**
     * @param  array<string, mixed>  $form
     */
    #[DataProvider('heldMissionForms')]
    public function test_the_producer_cannot_resend_a_refused_mission_the_day_after_its_deadline(array $form): void
    {
        $mission = $this->refusedMission($form);
        $before = $mission->status;

        $this->travelTo('2027-01-15 23:00:00');
        $this->resendWithProof($mission)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'MISSION_DEADLINE_PASSED')
            ->assertJsonPath('errors.status.0', "La date limite de candidature de cette mission est passée\u{00A0}: cette demande ne peut plus être renvoyée.");

        $fresh = $mission->fresh();
        $this->assertSame(PriceReviewStatus::Refused, $fresh->price_review_status);
        $this->assertSame($before, $fresh->status);
        $this->assertSame(35000, $fresh->valeur_produit);
        $this->assertSame(0, $fresh->priceProofs()->count());
        $this->assertSame([], $this->missionsSeenByTheFace());
    }

    /**
     * @param  array<string, mixed>  $form
     */
    private function refusedMission(array $form): Mission
    {
        $this->createMission($this->missionData($form))->assertCreated();
        $mission = Mission::firstOrFail();
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid.'/refuse', ['version' => PriceReviewService::versionOf($mission->fresh()), 'note' => 'Le coffret est vendu 90 000 F CFA en boutique.'])
            ->assertOk();

        return $mission->fresh();
    }

    private function resendWithProof(Mission $mission): TestResponse
    {
        return $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions/'.$mission->uuid.'/price-review/resubmit', [
                'valeur_produit' => 90000,
                'price_proof_links' => ['https://boutique.example.com/karite'],
            ], ['Accept' => 'application/json']);
    }

    public function test_the_resent_mission_is_answered_as_on_its_page(): void
    {
        $this->createMission($this->missionData())->assertCreated();
        $mission = Mission::firstOrFail();
        $page = $this->actingAs($this->producerUser)->getJson('/api/v1/producer/missions/'.$mission->uuid)->assertOk()->json('data');

        $answer = $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions/'.$mission->uuid.'/price-review/resubmit', ['valeur_produit' => 90000], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.price_review_status', 'pending')
            ->json('data');

        $this->assertSame([], array_values(array_diff(array_keys($page), array_keys($answer))));
        $this->assertSame($page['producer'], $answer['producer']);
        $this->assertSame($page['summary']['step'], $answer['summary']['step']);
    }

    public function test_a_blocked_producer_cannot_resend_a_refused_mission(): void
    {
        $this->createMission($this->missionData())->assertCreated();
        $mission = Mission::firstOrFail();
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid.'/refuse', ['version' => PriceReviewService::versionOf($mission->fresh()), 'note' => 'Le coffret est vendu 90 000 F CFA en boutique.'])
            ->assertOk();
        // #318 : deux écarts prouvés en 12 mois bloquent tout nouvel UGC, renvoi compris.
        foreach (['2026-03-01 10:00:00', '2026-12-01 10:00:00'] as $decidedAt) {
            (new ReliabilityReport)->forceFill([
                'uuid' => (string) Str::uuid(),
                'owner_type' => Mission::class,
                'owner_id' => $mission->id,
                'producer_user_id' => $this->producerUser->id,
                'status' => ReliabilityReportStatus::Proven,
                'decided_at' => $decidedAt,
            ])->save();
        }

        $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions/'.$mission->uuid.'/price-review/resubmit', [
                'valeur_produit' => 90000,
                'price_proof_links' => ['https://boutique.example.com/karite'],
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'UGC_CREATION_BLOCKED')
            ->assertJsonPath('errors.ugc.0', "Vous ne pouvez plus proposer d'UGC\u{00A0}: 2\u{00A0}écarts de valeur ont été prouvés en 12\u{00A0}mois. Vous pourrez de nouveau en proposer le 1er mars 2027. Vos deals en cours continuent normalement.");

        $fresh = $mission->fresh();
        $this->assertSame(PriceReviewStatus::Refused, $fresh->price_review_status);
        $this->assertSame(MissionStatus::Draft, $fresh->status);
        $this->assertSame(35000, $fresh->valeur_produit);
        $this->assertSame(0, $fresh->priceProofs()->count());
    }

    public function test_a_refused_hybrid_mission_resent_without_proof_waits_again_then_resent_with_one_is_published(): void
    {
        $this->createMission($this->missionData())->assertCreated();
        $mission = Mission::firstOrFail();
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid.'/refuse', ['version' => PriceReviewService::versionOf($mission->fresh()), 'note' => 'Valeur à justifier.'])
            ->assertOk();

        $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions/'.$mission->uuid.'/price-review/resubmit', ['description' => 'Coffret de 6 beurres de karité.'], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.price_review_status', 'pending');
        $this->assertSame(MissionStatus::Draft, $mission->fresh()->status);
        $this->assertSame('Coffret de 6 beurres de karité.', $mission->fresh()->description);
        $this->assertSame([], $this->missionsSeenByTheFace());

        $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions/'.$mission->uuid.'/price-review/resubmit', [
                'price_proof_links' => ['https://boutique.example.com/karite'],
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $this->assertNull($mission->fresh()->price_review_status);
        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
        $this->assertSame([$mission->uuid], $this->missionsSeenByTheFace());
    }

    public function test_a_mission_resubmission_with_an_emptied_description_is_refused_as_at_the_creation(): void
    {
        $this->createMission($this->missionData())->assertCreated();
        $mission = Mission::firstOrFail();

        $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions/'.$mission->uuid.'/price-review/resubmit', ['description' => ''], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['description' => 'La description est obligatoire.']);
    }

    /** L'admin décide sur la description qu'il a lue : une autre, envoyée entre-temps, se relit. */
    public function test_a_decision_on_a_mission_description_changed_since_is_refused(): void
    {
        $this->createMission($this->missionData())->assertCreated();
        $mission = Mission::firstOrFail();
        $shown = $this->actingAs($this->admin())->getJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid)->assertOk()->json('data.version');

        $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions/'.$mission->uuid.'/price-review/resubmit', ['description' => 'Un seul beurre de karité.'], ['Accept' => 'application/json'])
            ->assertOk();

        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid.'/approve', ['version' => $shown])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'PRICE_REVIEW_STALE');
        $this->assertSame(MissionStatus::Draft, $mission->fresh()->status);
    }

    public function test_a_mission_from_before_the_rule_is_never_held(): void
    {
        $mission = Mission::factory()->create([
            'producer_id' => $this->producerUser->userable_id,
            'type_mission' => 'ugc',
            'type_compensation' => 'product',
            'status' => MissionStatus::PendingPayment,
            'valeur_produit' => 35000,
            'commission_ugc' => 2500,
            'price_proof_required' => false,
        ]);
        $this->assertNull($mission->price_review_status);

        $this->mock(FedapayService::class, fn ($mock) => $mock->shouldReceive('initiatePaymentForUgcMission')
            ->once()
            ->andReturn(['fedapay_transaction_id' => 7171, 'checkout_url' => 'https://fedapay.test/old']));
        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions/'.$mission->uuid.'/pay-commission')
            ->assertOk();
        $this->assertNotSame(PriceReviewStatus::Pending, $mission->fresh()->price_review_status);
    }
}
