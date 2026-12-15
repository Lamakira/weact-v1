<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\EscrowStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\MissionPaymentCandidature;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Litige UGC vu depuis la page mission du Producteur (#273) : plusieurs Faces sur la même
 * mission, et le lien d'un litige qui doit mener à sa candidature dans une liste paginée.
 */
class UgcDisputeOnMissionTest extends TestCase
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
     * @return array<string, array{0: string}>
     */
    public static function missionForms(): array
    {
        return [
            'mission produit seul' => ['product_mission'],
            'mission payante' => ['paid_mission'],
        ];
    }

    #[DataProvider('missionForms')]
    public function test_the_dispute_of_a_face_leaves_the_other_candidature_untouched(string $form): void
    {
        $contested = $this->makeReceivedDeal($form);
        $other = $this->otherPlace($contested);
        $before = $this->candidature($contested, $other);

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/candidatures/{$contested->uuid}/disputes", ['reason' => 'different_product', 'message' => 'Tube en plastique.'])
            ->assertCreated();

        $this->assertSame('open', $this->candidature($contested, $contested)['ugc_dispute']['disputes'][0]['status']);
        $this->assertSame($before, $this->candidature($contested, $other));
        $this->assertTrue($before['ugc_dispute']['contest']['allowed']);

        // L'autre réception reste contestable, puis retirable, pour elle seule.
        $dispute = $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/candidatures/{$other->uuid}/disputes", ['reason' => 'other', 'message' => 'Bocal cassé.'])
            ->assertCreated()
            ->json('data.disputes.0');
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/disputes/{$dispute['id']}/withdraw")->assertOk();

        $this->assertSame('withdrawn', $this->candidature($contested, $other)['ugc_dispute']['disputes'][0]['status']);
        $this->assertSame('open', $this->candidature($contested, $contested)['ugc_dispute']['disputes'][0]['status']);
    }

    /** Réponse que lit la page mission de la Face : le motif et sa date limite, jamais le message. */
    #[DataProvider('missionForms')]
    public function test_the_mission_page_of_the_face_gives_the_reason_and_her_deadline_never_the_message(string $form): void
    {
        $deal = $this->makeReceivedDeal($form, ['unboxing_deadline_at' => now()->addDays(6)]);
        $message = $this->makeDispute($deal)->message;

        $response = $this->actingAs($this->faceUser)
            ->getJson("/api/v1/face/missions/{$deal->mission->uuid}")
            ->assertOk()
            ->assertJsonPath('candidature.id', $deal->uuid)
            ->assertJsonPath('candidature.ugc_dispute.contest', null)
            ->assertJsonPath('candidature.ugc_dispute.disputes.0.status', 'open')
            ->assertJsonPath('candidature.ugc_dispute.disputes.0.is_author', false)
            ->assertJsonPath('candidature.ugc_dispute.disputes.0.reason_label', 'Le produit est différent de celui envoyé')
            ->assertJsonPath('candidature.shipment.tunnel_status', 'received')
            ->assertJsonPath('candidature.shipment.unboxing_deadline_at', now()->addDays(6)->toIso8601String())
            ->assertJsonPath('candidature.deliverables', []);

        $this->assertArrayNotHasKey('message', $response->json('candidature.ugc_dispute.disputes.0'));
        $this->assertStringNotContainsString('tube en plastique', json_encode($response->json(), JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('tube en plastique', $message);
    }

    public function test_the_list_runs_as_many_queries_for_four_places_as_for_one_whatever_their_dispute(): void
    {
        $contestable = $this->makeReceivedDeal('paid_mission');
        $one = $this->countQueries($contestable);

        $this->makeDispute($this->otherPlace($contestable));
        $this->makeDispute($this->otherPlace($contestable), attributes: ['status' => UgcDisputeStatus::Withdrawn, 'withdrawn_at' => now()]);
        $this->otherPlace($contestable);

        $this->assertSame($one, $this->countQueries($contestable));
    }

    public function test_the_list_of_the_face_runs_as_many_queries_for_four_deals_as_for_one(): void
    {
        $list = fn () => $this->actingAs($this->faceUser)->getJson('/api/v1/face/candidatures')->assertOk();
        $this->makeReceivedDeal('paid_mission');
        $one = $this->queriesOf($list);

        $this->makeDispute($this->makeReceivedDeal('paid_mission'));
        $this->makeDispute($this->makeReceivedDeal('product_mission'));
        $this->makeReceivedDeal('paid_mission', ['tunnel_status' => UgcTunnelStatus::AvisPending]);

        $this->assertSame($one, $this->queriesOf($list));
    }

    /** L'échéance de la vidéo Avis est la même, lue sur les livrables chargés avec la liste ou en base. */
    public function test_the_lists_keep_the_deadline_of_the_avis_video(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission', ['tunnel_status' => UgcTunnelStatus::AvisPending]);
        $deal->deliverables()->create([
            'kind' => DeliverableKind::Unboxing,
            'video_path' => 'ugc/unboxing.mp4',
            'validation_status' => DeliverableValidationStatus::Validated,
            'chrono_started_at' => now()->subDays(2),
            'deadline_at' => now()->addDays(5),
            'submitted_at' => now()->subDay(),
            'validated_at' => now(),
        ]);
        $expected = now()->addDays(14)->toIso8601String();

        $this->assertSame($expected, $this->candidature($deal, $deal)['shipment']['avis_deadline_at']);
        $this->actingAs($this->faceUser)->getJson('/api/v1/face/candidatures')
            ->assertOk()
            ->assertJsonPath('data.0.shipment.avis_deadline_at', $expected);
        $this->actingAs($this->faceUser)->getJson("/api/v1/face/missions/{$deal->mission->uuid}")
            ->assertOk()
            ->assertJsonPath('candidature.shipment.avis_deadline_at', $expected);
    }

    public function test_a_designated_candidature_is_found_on_its_page(): void
    {
        $designated = $this->makeReceivedDeal('product_mission');
        $this->makeDispute($designated);
        // Toutes créées à la même seconde : seul l'identifiant les départage.
        foreach (range(1, 31) as $ignored) {
            $this->pendingCandidature($designated);
        }

        $response = $this->list($designated, "?candidature={$designated->uuid}");

        $this->assertSame(3, $response['meta']['current_page']);
        $this->assertContains($designated->uuid, array_column($response['data'], 'id'));

        $first = $this->list($designated)['data'][0]['id'];
        $this->assertSame(1, $this->list($designated, "?candidature={$first}")['meta']['current_page']);
    }

    public function test_every_candidature_appears_once_across_the_pages(): void
    {
        $candidature = $this->makeReceivedDeal('product_mission');
        foreach (range(1, 20) as $ignored) {
            $this->pendingCandidature($candidature);
        }

        $ids = [
            ...array_column($this->list($candidature, '?page=1')['data'], 'id'),
            ...array_column($this->list($candidature, '?page=2')['data'], 'id'),
        ];

        $this->assertCount(21, array_unique($ids));
    }

    public function test_a_designated_candidature_hidden_by_the_filter_leads_to_the_first_page(): void
    {
        $designated = $this->makeReceivedDeal('product_mission');
        foreach (range(1, 16) as $ignored) {
            $this->pendingCandidature($designated);
        }

        $response = $this->list($designated, "?candidature={$designated->uuid}&status=pending");

        $this->assertSame(1, $response['meta']['current_page']);
        $this->assertNotContains($designated->uuid, array_column($response['data'], 'id'));
    }

    /** Pastille « En cours » de la page mission : c'est sous elle que vivent les litiges ouverts. */
    public function test_the_producer_filters_the_candidatures_in_progress(): void
    {
        $disputed = $this->makeReceivedDeal('product_mission');
        $this->makeDispute($disputed);
        $this->pendingCandidature($disputed);

        $this->assertSame([$disputed->uuid], array_column($this->list($disputed, '?status=active')['data'], 'id'));
    }

    public function test_a_candidature_of_another_mission_reveals_nothing(): void
    {
        $mine = $this->makeReceivedDeal('product_mission');
        $elsewhere = $this->makeReceivedDeal('product_mission');

        foreach ([$elsewhere->uuid, '00000000-0000-4000-8000-000000000000'] as $uuid) {
            $response = $this->list($mine, "?candidature={$uuid}");
            $this->assertSame(1, $response['meta']['current_page']);
            $this->assertSame([$mine->uuid], array_column($response['data'], 'id'));
        }

        $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/missions/{$mine->mission->uuid}/candidatures?candidature=abc")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('candidature');
    }

    /** Une deuxième Face dont le colis est reçu, sur la même mission. */
    private function otherPlace(Candidature $first): Candidature
    {
        $face = Face::factory()->create();
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);
        $candidature = Candidature::create([
            'face_id' => $face->id,
            'mission_id' => $first->mission_id,
            'status' => CandidatureStatus::Confirmed,
            'accepted_at' => now()->subDays(9),
        ]);
        if ($first->mission->type_compensation->value === 'hybrid') {
            MissionPaymentCandidature::create([
                'mission_payment_id' => null,
                'candidature_id' => $candidature->id,
                'face_id' => $face->id,
                'montant_face_recoit' => 36000,
                'escrow_status' => EscrowStatus::Locked,
                'locked_at' => now()->subDays(9),
                'fedapay_transaction_id' => '98'.$candidature->id,
            ]);
        }
        $candidature->shipment()->create([
            'transporteur' => 'Yango',
            'numero_suivi' => 'YG-'.$candidature->id,
            'tunnel_status' => UgcTunnelStatus::Received,
            'shipped_at' => now()->subDays(7),
            'recu_le' => now()->subDay(),
            'destinataire_nom' => 'Mariam Koné',
            'destinataire_ville' => 'Cotonou',
            'destinataire_pays' => 'Bénin',
        ]);

        return $candidature;
    }

    private function pendingCandidature(Candidature $first): Candidature
    {
        return Candidature::create([
            'face_id' => Face::factory()->create()->id,
            'mission_id' => $first->mission_id,
            'status' => CandidatureStatus::Pending,
        ]);
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    private function list(Candidature $candidature, string $query = ''): array
    {
        return $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/missions/{$candidature->mission->uuid}/candidatures{$query}")
            ->assertOk()
            ->json();
    }

    /**
     * @return array<string, mixed>
     */
    private function candidature(Candidature $mission, Candidature $wanted): array
    {
        return collect($this->list($mission)['data'])->firstOrFail('id', $wanted->uuid);
    }

    private function countQueries(Candidature $candidature): int
    {
        $candidature->loadMissing('mission');

        return $this->queriesOf(fn () => $this->list($candidature));
    }

    private function queriesOf(callable $call): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $call();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
