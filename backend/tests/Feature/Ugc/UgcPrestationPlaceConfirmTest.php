<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Models\Candidature;
use App\Models\Mission;
use App\Models\MissionPaymentCandidature;
use App\Models\Shipment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Une Face retenue confirme sa place sur une mission prestation (#335) : le deal attend son passage, elle
 * apprend jusqu'à quand renoncer sans sanction, et une période finie refuse tout.
 *
 * Temps figé au mardi 22 décembre 2026, 10:00 UTC. Période du 24 décembre au 5 janvier (heure du Bénin,
 * UTC+1) : elle finit le 2027-01-05 23:00:00 UTC ; dernier jour pour renoncer, le 29 décembre.
 */
class UgcPrestationPlaceConfirmTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 10:00:00');
        Storage::fake('public');
        Storage::fake('local');
        Queue::fake();
        Mail::fake();
        $this->setUpDisputeParties();
    }

    /**
     * Place retenue par le Producteur, que la Face doit encore confirmer (48 h).
     *
     * @param  array<string, mixed>  $mission
     */
    private function acceptedPlace(string $form, array $mission = []): Candidature
    {
        $candidature = Candidature::create([
            'face_id' => $this->face->id,
            'mission_id' => $this->makePrestationMission($form, $this->producer, $mission)->id,
            'status' => CandidatureStatus::Accepted,
            'accepted_at' => now(),
        ]);

        if ($form === 'paid_prestation') {
            MissionPaymentCandidature::create([
                'mission_payment_id' => null,
                'candidature_id' => $candidature->id,
                'face_id' => $this->face->id,
                'montant_face_recoit' => 36000,
                'escrow_status' => EscrowStatus::Locked,
                'locked_at' => now(),
                'fedapay_transaction_id' => '88'.$candidature->id,
            ]);
        }

        return $candidature->refresh();
    }

    private function confirm(Candidature $candidature): TestResponse
    {
        return $this->actingAs($this->faceUser)->postJson("/api/v1/face/candidatures/{$candidature->uuid}/reconfirm");
    }

    private function facePage(Mission $mission): TestResponse
    {
        return $this->actingAs($this->faceUser)->getJson("/api/v1/face/missions/{$mission->uuid}")->assertOk();
    }

    // ===================================================================
    // La place confirmée attend le passage
    // ===================================================================

    #[DataProvider('prestationPlaceForms')]
    public function test_a_confirmed_place_waits_for_the_visit_with_no_shipping_data(string $form): void
    {
        $place = $this->acceptedPlace($form);

        $this->confirm($place)->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.shipment.tunnel_status', 'awaiting_visit')
            ->assertJsonPath('data.shipment.tunnel_status_label', 'En attente de passage')
            ->assertJsonPath('data.shipment.transporteur', null)
            ->assertJsonPath('data.shipment.numero_suivi', null)
            ->assertJsonPath('data.shipment.shipped_at', null)
            ->assertJsonPath('message', 'Place confirmée. Fixez votre créneau dans la conversation.');

        $this->facePage($place->mission)
            ->assertJsonPath('candidature.shipment.tunnel_status', 'awaiting_visit');
    }

    public function test_a_second_click_is_refused_and_creates_no_second_follow_up(): void
    {
        $place = $this->acceptedPlace('prestation_only');

        $this->confirm($place)->assertOk();
        $this->confirm($place)->assertUnprocessable()->assertJsonPath('error.code', 'INVALID_STATUS');

        $this->assertSame(1, Shipment::query()->count());
    }

    public function test_a_product_place_is_confirmed_without_any_follow_up(): void
    {
        $place = $this->makeUgcMissionDeal(paid: false);
        $place->update(['status' => CandidatureStatus::Accepted, 'accepted_at' => now(), 'confirmed_at' => null]);

        $this->confirm($place)->assertOk()
            ->assertJsonPath('message', 'Participation reconfirmée — le producteur va expédier le produit');

        $this->assertSame(0, Shipment::query()->count());
    }

    // ===================================================================
    // Jusqu'à quand renoncer sans sanction
    // ===================================================================

    #[DataProvider('prestationPlaceForms')]
    public function test_the_confirmation_gives_the_last_day_to_renounce(string $form): void
    {
        $this->confirm($this->acceptedPlace($form))->assertOk()
            ->assertJsonPath('data.renounce', ['until' => '2026-12-29', 'without_penalty' => true]);
    }

    public function test_the_face_reads_the_last_day_to_renounce_before_and_after_she_confirms(): void
    {
        $place = $this->acceptedPlace('prestation_only');

        $this->facePage($place->mission)
            ->assertJsonPath('candidature.renounce', ['until' => '2026-12-29', 'without_penalty' => true]);

        $this->confirm($place)->assertOk();

        $this->facePage($place->mission)
            ->assertJsonPath('candidature.renounce', ['until' => '2026-12-29', 'without_penalty' => true]);
    }

    /** Le 29 décembre finit à 23:00 UTC : minuit au Bénin. */
    public function test_the_last_day_to_renounce_ends_at_midnight_in_benin(): void
    {
        $place = $this->acceptedPlace('prestation_only');

        $this->travelTo('2026-12-29 22:59:59');
        $this->facePage($place->mission)->assertJsonPath('candidature.renounce.without_penalty', true);

        $this->travelTo('2026-12-29 23:00:00');
        $this->facePage($place->mission)
            ->assertJsonPath('candidature.renounce', ['until' => '2026-12-29', 'without_penalty' => false]);
    }

    public function test_a_place_accepted_after_the_last_day_to_renounce_is_still_confirmed_and_says_so(): void
    {
        $this->travelTo('2027-01-02 09:00:00');

        $this->confirm($this->acceptedPlace('paid_prestation'))->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.renounce', ['until' => '2026-12-29', 'without_penalty' => false]);
    }

    public function test_the_margin_to_renounce_is_a_setting(): void
    {
        config(['ugc.mission_prestation.renounce_margin_days' => 3]);

        $this->confirm($this->acceptedPlace('prestation_only'))->assertOk()
            ->assertJsonPath('data.renounce.until', '2027-01-02');
    }

    public function test_nothing_is_left_to_renounce_once_she_came_or_the_place_is_closed(): void
    {
        $visited = $this->makeVisitedPrestationPlace('prestation_only', $this->producer, $this->face);
        $this->facePage($visited->mission)->assertJsonMissingPath('candidature.renounce');

        $cancelled = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $cancelled->update(['status' => CandidatureStatus::Cancelled]);
        $this->facePage($cancelled->mission)->assertJsonMissingPath('candidature.renounce');
    }

    public function test_a_product_place_has_nothing_to_renounce(): void
    {
        $this->facePage($this->makeUgcMissionDeal(paid: true)->mission)->assertJsonMissingPath('candidature.renounce');
    }

    // ===================================================================
    // Période finie
    // ===================================================================

    #[DataProvider('prestationPlaceForms')]
    public function test_the_face_confirms_until_the_last_minute_of_the_period_and_never_after(string $form): void
    {
        $place = $this->acceptedPlace($form);

        $this->travelTo('2027-01-05 23:00:00');
        $this->confirm($place)->assertUnprocessable()
            ->assertJsonPath('error.code', 'PRESTATION_PERIOD_OVER')
            ->assertJsonPath('error.details.status.0', "La période de validité de cette prestation est terminée\u{00A0}: cette place ne peut plus être confirmée.");
        $this->assertSame(CandidatureStatus::Accepted, $place->fresh()->status);
        $this->assertSame(0, Shipment::query()->count());

        $this->travelTo('2027-01-05 22:59:59');
        $this->confirm($place)->assertOk();
    }
}
