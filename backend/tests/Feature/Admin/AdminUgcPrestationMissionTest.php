<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\MissionStatus;
use App\Enums\PriceReviewStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcSuspensionReason;
use App\Events\UgcPriceReviewRequested;
use App\Mail\AdminUgcPriceReviewRequestedMail;
use App\Models\Admin;
use App\Models\Mission;
use App\Models\UgcSuspension;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Les écrans admin comptent juste une mission prestation, avec sa nature et sa période (#341, maquettes A1 et
 * A2). Période du 24 décembre 2026 au 5 janvier 2027 ; prestation seule 60 000 et 3 000 de commission,
 * payante 40 000 par place (44 000 payés, 36 000 de séquestre).
 */
class AdminUgcPrestationMissionTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-23 10:00:00');
        Storage::fake('local');
        Mail::fake();
        Queue::fake();
        $this->setUpDisputeParties();
    }

    private function read(string $path): mixed
    {
        return $this->actingAs(Admin::factory()->create(), 'admin')->getJson("/api/v1/admin/{$path}")->assertOk()->json('data');
    }

    // ---------------------------------------------------------------- Missions

    #[DataProvider('prestationPlaceForms')]
    public function test_the_mission_list_and_its_filters_find_a_prestation_mission(string $form): void
    {
        $prestation = $this->makePrestationPlace($form, $this->producer, $this->face)->mission;
        Mission::factory()->create(['producer_id' => $this->producer->id, 'type_mission' => 'film', 'status' => MissionStatus::Published]);
        $waiting = $this->makePrestationMission('prestation_only', $this->producer, ['status' => MissionStatus::PendingPayment, 'commission_paid_at' => null]);

        $this->assertCount(3, $this->read('missions'));
        $this->assertEqualsCanonicalizing([$prestation->uuid, $waiting->uuid], array_column($this->read('missions?type_mission=ugc'), 'id'));
        $this->assertSame([$waiting->uuid], array_column($this->read('missions?status=pending_payment'), 'id'));

        $row = collect($this->read('missions?type_mission=ugc&status=published'))->sole();
        $this->assertSame(
            ['prestation', '2026-12-24', '2027-01-05', 1],
            [$row['ugc_nature'], $row['validity_starts_on'], $row['validity_ends_on'], $row['candidatures_count']],
        );
    }

    public function test_the_mission_detail_gives_the_prestation_and_its_exact_address(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);

        $data = $this->read("missions/{$mission->uuid}");

        $this->assertSame('prestation', $data['ugc_nature']);
        $this->assertSame('Nettoyage, gommage, masque et massage du visage.', $data['prestation_description']);
        $this->assertSame('Rue 12.104, Haie Vive, Cotonou', $data['prestation_address']);
        $this->assertSame(['2026-12-24', '2027-01-05'], [$data['validity_starts_on'], $data['validity_ends_on']]);
    }

    /** Revenu des missions : 3 000 de commission de publication, ou 44 000 payés moins 36 000 pour la Face. */
    #[DataProvider('prestationPlaceForms')]
    public function test_the_dashboard_and_the_revenue_count_the_mission_once(string $form): void
    {
        $before = [$this->read('dashboard/stats'), $this->read('finance/overview')['platform']];

        $this->makePrestationPlace($form, $this->producer, $this->face);

        $after = [$this->read('dashboard/stats'), $this->read('finance/overview')['platform']];
        $this->assertSame($before[0]['missions']['published'] + 1, $after[0]['missions']['published']);
        $this->assertSame($before[0]['candidatures']['total'] + 1, $after[0]['candidatures']['total']);
        $this->assertSame($form === 'prestation_only' ? 3000 : 8000, $after[1]['from_missions'] - $before[1]['from_missions']);
    }

    // ---------------------------------------------------------------- Demandes à vérifier

    public function test_a_price_review_shows_the_nature_the_description_and_the_period(): void
    {
        $this->makePrestationMission('prestation_only', $this->producer, [
            'status' => MissionStatus::PendingPayment,
            'commission_paid_at' => null,
            'price_review_status' => PriceReviewStatus::Pending,
        ]);

        $review = collect($this->read('ugc/price-reviews'))->sole();

        $this->assertSame(['mission', 'prestation', 3, 60000, '2026-12-29'], [
            $review['kind'], $review['nature'], $review['places'], $review['declared_value'], $review['candidature_deadline'],
        ]);
        $this->assertSame('Venez vivre le soin et filmez votre passage.', $review['description']);
        $this->assertSame([
            'description' => 'Nettoyage, gommage, masque et massage du visage.',
            'location' => 'on_site',
            'location_label' => 'Sur place',
            'address' => 'Rue 12.104, Haie Vive, Cotonou',
            'validity_starts_on' => '2026-12-24',
            'validity_ends_on' => '2027-01-05',
        ], $review['prestation']);
        $this->assertSame(1, $this->read('ugc/price-reviews/count')['open']);
    }

    public function test_the_admin_email_names_the_nature(): void
    {
        config(['alerts.critical.recipients' => ['admin@weact.test']]);
        $product = $this->makePrestationMission('prestation_only', $this->producer, ['ugc_nature' => 'product']);

        UgcPriceReviewRequested::dispatch($this->makePrestationMission('prestation_only', $this->producer));
        UgcPriceReviewRequested::dispatch($product);

        $labels = Mail::queued(AdminUgcPriceReviewRequestedMail::class)->map(fn (AdminUgcPriceReviewRequestedMail $mail): string => $mail->kindLabel)->all();
        $this->assertSame(['Mission UGC prestation', 'Mission UGC'], $labels);
    }

    // ---------------------------------------------------------------- Suspension et litige

    public function test_a_suspension_shows_the_nature_and_the_period_of_the_deal(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $product = $this->makeReceivedDeal('product_mission');
        foreach ([$place, $product] as $deal) {
            UgcSuspension::create([
                'face_id' => $this->face->id,
                'shipment_id' => $deal->shipment()->sole()->id,
                'reason' => UgcSuspensionReason::VisitNotConfirmed,
                'appeal_status' => 'pending',
                'suspended_at' => now(),
            ]);
        }

        $deals = collect($this->read('ugc/suspensions'))->pluck('deal')->keyBy('nature');

        $this->assertSame(['candidature', 'Soin visage éclat 60 min', '2026-12-24', '2027-01-05'], [
            $deals['prestation']['owner_kind'], $deals['prestation']['product_name'],
            $deals['prestation']['validity_starts_on'], $deals['prestation']['validity_ends_on'],
        ]);
        $this->assertSame([null, null], [$deals['product']['validity_starts_on'], $deals['product']['validity_ends_on']]);
    }

    public function test_a_dispute_on_a_place_shows_its_nature_and_period(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $this->makeDispute($place, UgcDisputeType::PrestationNotProvided);

        $deal = collect($this->read('ugc/disputes'))->sole()['deal'];

        $this->assertSame(['prestation', '2026-12-24', '2027-01-05'], [$deal['nature'], $deal['validity_starts_on'], $deal['validity_ends_on']]);
    }

    /** Suivi des Faces à contacter : une place confirmée y est, la place close n'y est plus. */
    public function test_the_engagements_follow_the_places(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $this->assertStringContainsString($place->mission->titre, (string) json_encode($this->read('engagements'), JSON_UNESCAPED_UNICODE));

        $this->actingAs(User::query()->findOrFail($this->faceUser->id))->postJson("/api/v1/face/candidatures/{$place->uuid}/renounce")->assertOk();

        $this->assertStringNotContainsString($place->mission->titre, (string) json_encode($this->read('engagements'), JSON_UNESCAPED_UNICODE));
    }
}
