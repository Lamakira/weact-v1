<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\DisputeResolutionOutcome;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcSuspensionAppealStatus;
use App\Enums\UgcSuspensionReason;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\UgcSuspension;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Bloc `ugc_dispute` (#266) exposé aux deux parties d'un deal UGC expédié, dans toutes les
 * réponses qui portent déjà l'envoi.
 */
class UgcDisputeContextTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const MESSAGE = 'Les photos montrent un tube en plastique d’une autre marque.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->setUpDisputeParties();
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_producer_sees_until_when_the_reception_is_contestable(string $form): void
    {
        $receivedAt = now()->subDay();
        $deal = $this->makeReceivedDeal($form, ['recu_le' => $receivedAt]);

        foreach ($this->payloads($deal, $this->producerUser) as $surface => $block) {
            $this->assertSame([
                'allowed' => true,
                'deadline_at' => $receivedAt->copy()->addHours(72)->toIso8601String(),
                'blocked_reason' => null,
            ], $block['contest'], $surface);
            $this->assertSame([], $block['disputes'], $surface);
        }
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_face_gets_the_reason_but_never_the_message(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $dispute = $this->makeDispute($deal);

        $expected = [
            'id' => $dispute->uuid,
            'type' => 'reception_contested',
            'type_label' => 'Réception contestée',
            'status' => 'open',
            'status_label' => 'Litige ouvert',
            'opened_by' => 'producer',
            'is_author' => false,
            'reason' => 'different_product',
            'reason_label' => 'Le produit est différent de celui envoyé',
            'opened_at' => now()->toIso8601String(),
            'withdrawn_at' => null,
            'resolved_at' => null,
            'outcome' => null,
            'admin_note' => null,
            'amounts' => null,
            'place' => null,
        ];

        foreach ($this->payloads($deal, $this->faceUser) as $surface => $block) {
            $this->assertNull($block['contest'], $surface);
            $this->assertSame([$expected], $block['disputes'], $surface);
        }
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_author_reads_the_message_again(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $this->makeDispute($deal);

        foreach ($this->payloads($deal, $this->producerUser) as $surface => $block) {
            $this->assertTrue($block['disputes'][0]['is_author'], $surface);
            $this->assertSame(self::MESSAGE, $block['disputes'][0]['message'], $surface);
            $this->assertSame('already_used', $block['contest']['blocked_reason'], $surface);
        }
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_producer_never_gets_the_message_of_the_face(string $form): void
    {
        $deal = $this->makeReceivedDeal($form, ['recu_le' => null, 'tunnel_status' => UgcTunnelStatus::Shipped]);
        $this->makeDispute($deal, UgcDisputeType::ProductNotReceived);

        foreach ($this->payloads($deal, $this->producerUser) as $surface => $block) {
            $this->assertArrayNotHasKey('message', $block['disputes'][0], $surface);
            $this->assertNull($block['disputes'][0]['reason'], $surface);
            $this->assertSame('Produit non reçu', $block['disputes'][0]['reason_label'], $surface);
            $this->assertSame('face', $block['disputes'][0]['opened_by'], $surface);
        }
    }

    /** Un autre deal peut avoir suspendu la Face : elle seule le sait, jamais le Producteur. */
    #[DataProvider('ugcDealForms')]
    public function test_only_the_face_is_told_whether_its_account_is_suspended(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);

        foreach ($this->payloads($deal, $this->faceUser) as $surface => $block) {
            $this->assertFalse($block['is_suspended'], $surface);
        }

        $suspension = UgcSuspension::create([
            'face_id' => $this->face->id,
            'shipment_id' => null,
            'reason' => UgcSuspensionReason::UnboxingDeadlineMissed,
            'appeal_status' => UgcSuspensionAppealStatus::None,
            'suspended_at' => now()->subDay(),
        ]);
        foreach ($this->payloads($deal, $this->faceUser->fresh()) as $surface => $block) {
            $this->assertTrue($block['is_suspended'], $surface);
        }
        foreach ($this->payloads($deal, $this->producerUser) as $surface => $block) {
            $this->assertArrayNotHasKey('is_suspended', $block, $surface);
        }

        $suspension->update(['reactivated_at' => now()]);
        foreach ($this->payloads($deal, $this->faceUser->fresh()) as $surface => $block) {
            $this->assertFalse($block['is_suspended'], $surface);
        }
    }

    public function test_the_disputes_of_a_deal_come_from_the_newest_to_the_oldest(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->makeDispute($deal, UgcDisputeType::ProductNotReceived, [
            'status' => UgcDisputeStatus::Withdrawn,
            'opened_at' => now()->subDays(2),
            'withdrawn_at' => now()->subDay(),
        ]);
        $this->makeDispute($deal);

        $types = array_column($this->bookingBlock($deal, $this->faceUser)['disputes'], 'type');

        $this->assertSame(['reception_contested', 'product_not_received'], $types);
    }

    public function test_both_parties_read_the_decision_and_its_reason(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->makeDispute($deal, attributes: [
            'status' => UgcDisputeStatus::Resolved,
            'outcome' => DisputeResolutionOutcome::FavorFace,
            'admin_note' => 'Les photos montrent bien le coffret.',
            'resolved_at' => now(),
        ]);

        foreach ([$this->producerUser, $this->faceUser] as $party) {
            $dispute = $this->bookingBlock($deal, $party)['disputes'][0];
            $this->assertSame('resolved', $dispute['status']);
            $this->assertSame('favor_face', $dispute['outcome']);
            $this->assertSame('Les photos montrent bien le coffret.', $dispute['admin_note']);
        }
    }

    public function test_a_deal_without_shipment_has_no_dispute_block(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $deal->shipment->delete();

        $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonMissingPath('data.ugc_dispute');
    }

    public function test_the_contest_answer_carries_the_updated_block(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/bookings/{$deal->uuid}/disputes", ['reason' => 'other', 'message' => 'Bocal cassé.'])
            ->assertCreated()
            ->assertJsonPath('data.contest.blocked_reason', 'already_used')
            ->assertJsonPath('data.disputes.0.reason_label', 'Autre')
            ->assertJsonPath('data.disputes.0.message', 'Bocal cassé.');
    }

    /**
     * Une seule requête de litiges par page, quel que soit le nombre de deals.
     */
    public function test_the_lists_load_the_disputes_in_one_query(): void
    {
        foreach (range(1, 3) as $ignored) {
            $this->makeDispute($this->makeReceivedDeal('paid_booking'));
            $candidature = $this->makeReceivedDeal('paid_mission');
            $this->makeDispute($candidature);
        }
        $missionUuid = $candidature->mission->uuid;

        $lists = [
            [$this->producerUser, '/api/v1/bookings'],
            [$this->faceUser, '/api/v1/bookings'],
            [$this->faceUser, '/api/v1/face/candidatures'],
            [$this->producerUser, "/api/v1/producer/missions/{$missionUuid}/candidatures"],
        ];

        foreach ($lists as [$user, $url]) {
            $this->actingAs($user);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url)->assertOk()->assertJsonPath('data.0.ugc_dispute.disputes.0.status', 'open');
            // Chargements seulement : le filtre « à traiter » de la Face lit aussi la table, en sous-requête de la liste.
            $queries = array_filter(DB::getQueryLog(), fn (array $q): bool => str_starts_with($q['query'], 'select * from `ugc_disputes`'));
            $suspensions = count(array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], '`ugc_suspensions`')));
            DB::disableQueryLog();

            $this->assertCount(1, $queries, "{$user->userable_type} {$url}");
            $this->assertLessThanOrEqual(1, $suspensions, "Suspension lue par ligne : {$user->userable_type} {$url}");
        }
    }

    /**
     * Le bloc tel que le reçoit une partie, sur chaque écran qui porte l'envoi.
     *
     * @return array<string, array<string, mixed>>
     */
    private function payloads(Booking|Candidature $deal, User $viewer): array
    {
        if ($deal instanceof Booking) {
            return [
                'détail du booking' => $this->bookingBlock($deal, $viewer),
                'liste des bookings' => $this->block($viewer, '/api/v1/bookings', 'data.0.ugc_dispute'),
            ];
        }

        $mission = $deal->mission;

        return $viewer->is($this->producerUser)
            ? ['candidatures de la mission' => $this->block($viewer, "/api/v1/producer/missions/{$mission->uuid}/candidatures", 'data.0.ugc_dispute')]
            : [
                'mission de la Face' => $this->block($viewer, "/api/v1/face/missions/{$mission->uuid}", 'candidature.ugc_dispute'),
                'candidatures de la Face' => $this->block($viewer, '/api/v1/face/candidatures', 'data.0.ugc_dispute'),
            ];
    }

    /**
     * @return array<string, mixed>
     */
    private function bookingBlock(Booking|Candidature $deal, User $viewer): array
    {
        return $this->block($viewer, "/api/v1/bookings/{$deal->uuid}", 'data.ugc_dispute');
    }

    /**
     * @return array<string, mixed>
     */
    private function block(User $viewer, string $url, string $path): array
    {
        $response = $this->actingAs($viewer)->getJson($url)->assertOk();
        $block = $response->json($path);
        $this->assertIsArray($block, "{$url} sans bloc ugc_dispute");

        // Nulle part dans la réponse, pas seulement dans le bloc : le message de l'autre partie.
        $body = (string) json_encode($response->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString(
            $viewer->is($this->producerUser) ? 'Le transporteur ne répond plus' : 'tube en plastique',
            $body,
            "{$url} expose le message de l'autre partie",
        );

        return $block;
    }
}
