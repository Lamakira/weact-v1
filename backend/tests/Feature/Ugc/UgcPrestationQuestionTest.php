<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CompensationType;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\EscrowStatus;
use App\Enums\UgcNature;
use App\Enums\UgcTunnelStatus;
use App\Exceptions\CodedValidationException;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\Mission;
use App\Models\Shipment;
use App\Support\UgcPrestation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * « Ce deal est-il une prestation ? » (#332) : une seule fonction répond, pour un booking, une place
 * de mission, un envoi et un livrable. La nature et la période d'une place vivent sur sa mission.
 */
class UgcPrestationQuestionTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-22 10:00:00');
        $this->setUpDisputeParties();
    }

    private function deliverableOf(Booking|Candidature $deal): Deliverable
    {
        return $deal->deliverables()->create([
            'kind' => DeliverableKind::Unboxing,
            'validation_status' => DeliverableValidationStatus::InReview,
            'video_path' => 'ugc/deliverables/x.mp4',
            'submitted_at' => now(),
            'deadline_at' => now()->addDays(7),
            'chrono_started_at' => now(),
        ]);
    }

    private function assertAnswers(bool $expected, Booking|Candidature $deal): void
    {
        $deliverable = $this->deliverableOf($deal);

        $this->assertSame($expected, UgcPrestation::is($deal->fresh()));
        $this->assertSame($expected, UgcPrestation::is(Shipment::query()->where('owner_type', $deal::class)->where('owner_id', $deal->id)->sole()));
        $this->assertSame($expected, UgcPrestation::is($deliverable->fresh()));
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_a_place_of_a_prestation_mission_answers_prestation_everywhere(string $form): void
    {
        $this->assertAnswers(true, $this->makePrestationPlace($form, $this->producer, $this->face));
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_product_deal_still_answers_product_everywhere(string $form): void
    {
        $this->assertAnswers(false, $this->makeReceivedDeal($form));
    }

    public function test_a_prestation_booking_still_answers_prestation_everywhere(): void
    {
        $this->assertAnswers(true, $this->makePrestationDeal('prestation_only'));
    }

    public function test_a_mission_answers_for_itself_and_a_standard_mission_is_never_a_prestation(): void
    {
        $prestation = $this->makePrestationMission('prestation_only', $this->producer);
        $standard = Mission::factory()->create(['ugc_nature' => 'prestation']);

        $this->assertTrue($prestation->isPrestation());
        $this->assertTrue(UgcPrestation::is($prestation));
        $this->assertFalse($standard->fresh()?->isPrestation());
    }

    /** Un envoi ou une place peut survivre à son deal : la question ne lève jamais. */
    public function test_a_missing_deal_is_not_a_prestation(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $shipment = $place->shipment()->firstOrFail();
        $shipment->setRelation('owner', null);
        $place->setRelation('mission', null);

        $this->assertFalse(UgcPrestation::is(null));
        $this->assertFalse(UgcPrestation::is($shipment));
        $this->assertFalse(UgcPrestation::is($place));
        $this->assertNull(UgcPrestation::terms($place));
    }

    /** Une mission lue sans sa nature répondrait « produit » en silence : c'est refusé. */
    public function test_a_mission_loaded_without_its_nature_refuses_to_answer(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        $partial = Mission::query()->select(['id', 'titre'])->findOrFail($mission->id);

        $this->expectException(\LogicException::class);

        $partial->isPrestation();
    }

    /** Les missions écrites avant l'étape 3 n'ont donné aucune nature : la base répond « produit ». */
    public function test_an_existing_mission_is_a_product_in_the_database(): void
    {
        $mission = $this->makeReceivedDeal('product_mission')->mission;

        $id = DB::table('missions')->insertGetId([
            ...collect((array) DB::table('missions')->find($mission?->id))
                ->except(['id', 'uuid', 'slug', ...self::PRESTATION_COLUMNS])->all(),
            'uuid' => '5f0c2c0e-8b0e-4c53-9d5b-0f5d1d6f7a11',
            'slug' => 'mission-d-avant',
        ]);

        $row = (array) DB::table('missions')->find($id);
        $this->assertSame('product', $row['ugc_nature']);
        $this->assertNull($row['prestation_description']);
        $this->assertNull($row['prestation_location']);
        $this->assertNull($row['prestation_address']);
        $this->assertNull($row['validity_starts_on']);
        $this->assertNull($row['validity_ends_on']);
        $this->assertSame(UgcNature::Product, (new Mission)->ugc_nature);
    }

    private const PRESTATION_COLUMNS = [
        'ugc_nature', 'prestation_description', 'prestation_location', 'prestation_address', 'validity_starts_on', 'validity_ends_on',
    ];

    /** L'adresse exacte ne sort jamais d'une mission mise en tableau ou en JSON par mégarde. */
    public function test_the_exact_address_is_hidden_when_a_mission_is_serialized(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer)->fresh();

        $this->assertSame('Rue 12.104, Haie Vive, Cotonou', $mission?->prestation_address);
        $this->assertArrayNotHasKey('prestation_address', $mission->toArray());
        $this->assertStringNotContainsString('12.104', (string) json_encode($mission));
        $this->assertSame('Haie Vive, Cotonou', $mission->toArray()['lieu']);
    }

    /** Période du 24 décembre au 5 janvier, heure du Bénin (UTC+1) : mêmes instants que pour un booking. */
    public function test_the_validity_period_of_a_place_is_the_one_of_its_mission(): void
    {
        $terms = UgcPrestation::terms($this->makePrestationPlace('prestation_only', $this->producer, $this->face));

        $this->assertInstanceOf(Mission::class, $terms);
        $this->assertSame('2027-01-05 23:00:00', $terms->validityEndsAt()?->toDateTimeString());
        $this->assertSame('2027-01-07 23:00:00', $terms->noShowClosesAt()?->toDateTimeString());

        Carbon::setTestNow('2027-01-05 22:59:59');
        $this->assertFalse($terms->prestationPeriodIsOver());
        $terms->assertPrestationPeriodNotOver('trop tard.');

        Carbon::setTestNow('2027-01-05 23:00:00');
        $this->assertTrue($terms->prestationPeriodIsOver());
        try {
            $terms->assertPrestationPeriodNotOver('la place ne peut plus être confirmée.');
            $this->fail('La période est finie : un refus est attendu.');
        } catch (CodedValidationException $e) {
            $this->assertSame(
                ["La période de validité de cette prestation est terminée\u{00A0}: la place ne peut plus être confirmée."],
                $e->errors()['status'],
            );
        }
    }

    /** Une mission produit n'a pas de période : rien n'y finit jamais. */
    public function test_a_product_mission_has_no_validity_period(): void
    {
        $mission = $this->makeReceivedDeal('product_mission')->mission;

        $this->assertNull($mission?->validityEndsAt());
        $this->assertNull($mission?->noShowClosesAt());
        $this->assertFalse($mission?->prestationPeriodIsOver());
    }

    public function test_the_two_margins_before_the_last_day_are_settings(): void
    {
        $this->assertSame(7, config('ugc.mission_prestation.application_margin_days'));
        $this->assertSame(7, config('ugc.mission_prestation.renounce_margin_days'));
    }

    /** La fabrique partagée donne bien les deux formules de la spec #330. */
    public function test_the_shared_builder_gives_both_formulas_of_the_spec(): void
    {
        $only = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $paid = $this->makePrestationPlace('paid_prestation', $this->producer, $this->face);

        $this->assertSame(3000, $only->mission?->commission_ugc);
        $this->assertSame(CompensationType::Product, $only->mission->type_compensation);
        $this->assertNull($only->paymentEntry);

        $this->assertSame(40000, $paid->mission?->montant_remuneration);
        $this->assertSame(CompensationType::Hybrid, $paid->mission->type_compensation);
        $this->assertSame(36000, $paid->paymentEntry?->montant_face_recoit);
        $this->assertSame(EscrowStatus::Locked, $paid->paymentEntry->escrow_status);

        foreach ([$only, $paid] as $place) {
            $this->assertSame(UgcTunnelStatus::AwaitingVisit, $place->shipment?->tunnel_status);
            $this->assertNull($place->shipment->shipped_at);
            $this->assertNull($place->shipment->recu_le);
        }
    }
}
