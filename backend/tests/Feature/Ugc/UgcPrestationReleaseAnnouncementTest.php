<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use App\Models\Candidature;
use App\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Ce que le Producteur lit avant de libérer une place prestation (#337, maquette P3), et pourquoi il ne le peut
 * plus une fois la période commencée. Période du 24 décembre 2026 au 5 janvier 2027, clôture le 8 janvier à
 * minuit au Bénin, candidatures jusqu'au 29 décembre.
 */
class UgcPrestationReleaseAnnouncementTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-23 22:59:59'); // dernière seconde avant la période
        $this->setUpDisputeParties();
    }

    /** @return array<string, mixed> */
    private function readByTheProducer(Candidature $place): array
    {
        return $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/missions/{$place->mission->uuid}/candidatures")
            ->assertOk()
            ->json('data.0');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string|null, 2: string|null}> */
    public static function openings(): array
    {
        return [
            'mission pleine, encore ouverte' => [['nombre_faces_voulu' => 1, 'status' => MissionStatus::Closed], '2026-12-29', null],
            'mission publiée' => [[], '2026-12-29', null],
            'date limite passée' => [['date_limite_candidature' => '2026-12-22'], null, '2026-12-22'],
            'clôturée par le Producteur' => [['status' => MissionStatus::Closed, 'closed_by_producer_at' => '2026-12-22 09:00:00'], null, null],
        ];
    }

    /** @param  array<string, mixed>  $mission */
    #[DataProvider('openings')]
    public function test_the_producer_reads_whether_the_place_reopens_and_until_when_it_can_be_freed(array $mission, ?string $openUntil, ?string $closedSince): void
    {
        $place = $this->makePrestationPlace('paid_prestation', $this->producer, $this->face, mission: $mission);

        $card = $this->readByTheProducer($place);

        $this->assertSame([
            'name' => 'Soin visage éclat 60 min',
            'open_until' => $openUntil,
            'closed_since' => $closedSince,
            'period_starts_on' => '2026-12-24',
        ], $card['release']['prestation']);
        $this->assertSame(['paid' => 44000, 'refunded' => 36000, 'kept' => 8000], $card['release']['amounts']);
        $this->assertNull($card['release_period_started']);
    }

    public function test_once_the_period_has_started_the_reason_replaces_the_action(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $this->travelTo('2026-12-23 23:00:00'); // minuit au Bénin, le 24

        $card = $this->readByTheProducer($place);

        $this->assertNull($card['release']);
        $this->assertSame(['starts_on' => '2026-12-24', 'ends_on' => '2027-01-05', 'closes_on' => '2027-01-08'], $card['release_period_started']);
    }

    /** La période n'est la raison que d'une place encore attendue. */
    public function test_another_reason_does_not_blame_the_period(): void
    {
        $place = $this->makeVisitedPrestationPlace('prestation_only', $this->producer, $this->face);
        $this->travelTo('2026-12-27 10:00:00');
        $this->assertNull($this->readByTheProducer($place)['release_period_started']);

        $place->update(['status' => CandidatureStatus::Cancelled]);
        $this->assertNull($this->readByTheProducer($place)['release_period_started']);
    }

    public function test_a_product_mission_says_nothing_of_a_period(): void
    {
        $place = $this->makeReceivedDeal('product_mission');
        $this->assertInstanceOf(Candidature::class, $place);
        $place->shipment->delete();

        $card = $this->readByTheProducer($place);

        $this->assertSame(['reopens_mission', 'amounts'], array_keys($card['release']));
        $this->assertArrayNotHasKey('release_period_started', $card);
    }

    public function test_the_refund_messages_name_the_weact_wallet(): void
    {
        $place = $this->makePrestationPlace('paid_prestation', $this->producer, $this->face);

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/release")
            ->assertOk()
            ->assertJsonPath('data.message', "La place a été libérée. 36\u{202F}000\u{00A0}F\u{00A0}CFA ont été crédités sur votre portefeuille WeAct. WeAct garde 8\u{202F}000\u{00A0}F\u{00A0}CFA sur les 44\u{202F}000\u{00A0}F\u{00A0}CFA payés.");

        $this->assertStringContainsString(
            'ont été crédités sur votre portefeuille WeAct pour la place libérée',
            Notification::query()->where('user_id', $this->producerUser->id)->sole()->data['message'],
        );
    }

    /** Un litige ouvert suspend tout : ni renoncement annoncé, ni absence. */
    public function test_a_face_with_an_open_dispute_is_not_offered_to_renounce(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $read = fn () => $this->actingAs($this->faceUser)->getJson("/api/v1/face/missions/{$place->mission->uuid}")->assertOk()->json('candidature');
        $this->assertSame(['until' => '2026-12-29', 'without_penalty' => true], $read()['renounce']);

        $place->ugcDisputes()->create([
            'type' => 'prestation_not_provided', 'status' => 'open', 'opened_by_user_id' => $this->faceUser->id,
            'reason' => 'other', 'message' => 'Le salon a refusé de me recevoir.', 'opened_at' => now(),
        ]);

        $this->assertArrayNotHasKey('renounce', $read());
    }
}
