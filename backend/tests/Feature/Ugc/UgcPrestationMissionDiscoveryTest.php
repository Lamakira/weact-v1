<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use App\Enums\PrestationLocation;
use App\Http\Resources\PublicMissionResource;
use App\Mail\CandidatureRefusedMail;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Mission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Mission UGC prestation vue avant d'être retenue (#334) : ce que lisent un visiteur, une Face sans accès
 * UGC et une candidate, qui peut postuler, et l'adresse exacte qui n'est dans aucune de leurs réponses.
 * Les places retenues ou confirmées, la conversation et le contrat d'image : #335.
 *
 * Temps figé au mardi 22 décembre 2026, 10:00 UTC. Mission du trait : période du 24 décembre au 5 janvier,
 * clôture des candidatures le 29 décembre.
 */
class UgcPrestationMissionDiscoveryTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    /** Sans accent, apostrophe ni barre oblique : le JSON les échappe et l'absence ne prouverait rien. */
    private const ADDRESS = 'Villa Bougainvillier, portail 4471';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 10:00:00');
        Mail::fake();
        $this->setUpDisputeParties();
    }

    /** @param  array<string, mixed>  $overrides */
    private function mission(string $form = 'prestation_only', array $overrides = []): Mission
    {
        return $this->makePrestationMission($form, $this->producer, [
            'prestation_address' => self::ADDRESS,
            ...$overrides,
        ]);
    }

    private function subscribe(string $tier = 'pro'): void
    {
        FaceSubscription::factory()->{$tier}()->active()->create(['face_id' => $this->face->id]);
    }

    private function asFace(string $url): TestResponse
    {
        return $this->actingAs($this->faceUser)->getJson("/api/v1/face{$url}");
    }

    // ===================================================================
    // Ce que lisent les cartes et la fiche
    // ===================================================================

    public function test_a_locked_card_names_the_prestation_its_place_and_its_period(): void
    {
        $this->mission();

        $card = $this->asFace('/ugc/missions')
            ->assertOk()
            ->assertJsonPath('meta.can_access_ugc', false)
            ->assertJsonPath('data.0.ugc_nature', 'prestation')
            ->assertJsonPath('data.0.type_compensation_label', 'Prestation seule')
            ->assertJsonPath('data.0.nom_produit', 'Soin visage éclat 60 min')
            ->assertJsonPath('data.0.valeur_produit', 60000)
            ->assertJsonPath('data.0.lieu', 'Haie Vive, Cotonou')
            ->assertJsonPath('data.0.prestation_location_label', 'Sur place')
            ->assertJsonPath('data.0.validity_starts_on', '2026-12-24')
            ->assertJsonPath('data.0.validity_ends_on', '2027-01-05')
            ->json('data.0');

        // La carte verrouillée ne livre ni le brief, ni la description, ni le Producteur.
        foreach (['description', 'prestation_description', 'montant_remuneration', 'producer'] as $kept) {
            $this->assertArrayNotHasKey($kept, $card);
        }
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_a_subscribed_face_reads_the_prestation_on_the_card_and_on_the_page(string $form): void
    {
        $this->subscribe();
        $mission = $this->mission($form);

        foreach (['/ugc/missions' => 'data.0', "/missions/{$mission->uuid}" => 'data'] as $url => $path) {
            $this->asFace($url)
                ->assertOk()
                ->assertJsonPath("{$path}.id", $mission->uuid)
                ->assertJsonPath("{$path}.ugc_nature", 'prestation')
                ->assertJsonPath("{$path}.type_compensation_label", $form === 'paid_prestation' ? 'Prestation + argent' : 'Prestation seule')
                ->assertJsonPath("{$path}.nom_produit", 'Soin visage éclat 60 min')
                ->assertJsonPath("{$path}.prestation_description", 'Nettoyage, gommage, masque et massage du visage.')
                ->assertJsonPath("{$path}.valeur_produit", 60000)
                ->assertJsonPath("{$path}.montant_remuneration", $form === 'paid_prestation' ? 40000 : null)
                ->assertJsonPath("{$path}.lieu", 'Haie Vive, Cotonou')
                ->assertJsonPath("{$path}.prestation_location", 'on_site')
                ->assertJsonPath("{$path}.prestation_location_label", 'Sur place')
                ->assertJsonPath("{$path}.validity_starts_on", '2026-12-24')
                ->assertJsonPath("{$path}.validity_ends_on", '2027-01-05')
                ->assertJsonPath("{$path}.is_accepting_candidatures", true);
        }
    }

    public function test_at_home_the_face_reads_the_city_where_the_producer_travels(): void
    {
        $this->subscribe();
        $mission = $this->mission('prestation_only', [
            'prestation_location' => PrestationLocation::AtFaceHome,
            'prestation_address' => null,
            'lieu' => 'Cotonou',
        ]);

        $this->asFace("/missions/{$mission->uuid}")
            ->assertOk()
            ->assertJsonPath('data.lieu', 'Cotonou')
            ->assertJsonPath('data.prestation_location', 'at_face_home')
            ->assertJsonPath('data.prestation_location_label', 'À domicile')
            ->assertJsonMissingPath('data.prestation_address');
    }

    public function test_my_applications_say_that_the_mission_offers_a_prestation(): void
    {
        $this->applied(CandidatureStatus::Pending);

        $this->asFace('/candidatures')->assertOk()->assertJsonPath('data.0.mission.ugc_nature', 'prestation');
    }

    // ===================================================================
    // Postuler : les règles d'une mission produit
    // ===================================================================

    /** Nature de la mission : la prestation suit la règle actuelle du produit (Pro et Élite). */
    #[DataProvider('natures')]
    public function test_the_access_rule_is_the_one_of_a_product_mission(string $nature): void
    {
        $mission = $this->mission('prestation_only', ['ugc_nature' => $nature]);

        // Sans abonnement, puis Starter : ni la fiche, ni la candidature.
        foreach ([null, 'starter'] as $tier) {
            if ($tier !== null) {
                $this->subscribe($tier);
            }
            $this->asFace("/missions/{$mission->uuid}")->assertForbidden()->assertJsonPath('error.code', 'UGC_SUBSCRIPTION_REQUIRED');
            $this->apply($mission)->assertForbidden()->assertJsonPath('error.code', 'UGC_SUBSCRIPTION_REQUIRED');
        }
        $this->assertSame(0, Candidature::query()->count());

        FaceSubscription::query()->delete();
        $this->subscribe('pro');
        $this->asFace("/missions/{$mission->uuid}")->assertOk();
        $this->apply($mission)->assertCreated()->assertJsonPath('data.status', 'pending');
        $this->apply($mission)->assertStatus(422)->assertJsonPath('error.code', 'ALREADY_APPLIED');
    }

    /** @return array<string, array{0: string}> */
    public static function natures(): array
    {
        return ['prestation' => ['prestation'], 'produit' => ['product']];
    }

    public function test_the_face_applies_until_the_last_day_of_the_applications(): void
    {
        $this->subscribe();
        $mission = $this->mission();

        // 30 décembre, 00:30 au Bénin : le 29 est passé.
        $this->travelTo('2026-12-29 23:30:00');
        $this->apply($mission)->assertStatus(422)->assertJsonPath('error.code', 'MISSION_CLOSED');

        $this->travelTo('2026-12-29 22:30:00');
        $this->apply($mission)->assertCreated();
    }

    public function test_the_face_reads_the_image_terms_before_applying(): void
    {
        config(['image_contracts.enabled' => true]);
        $this->subscribe();
        $mission = $this->mission();
        $mission->imageTerms()->create([
            'template_version' => 'v1',
            'finalite' => 'Vidéos de présentation de la prestation (UGC)',
            'supports' => ['social', 'web'],
            'territoire' => 'benin',
            'duree_annees' => 2,
            'producer_signed_name' => 'Nala Signataire',
            'producer_signed_at' => now(),
            'producer_signed_email_masked' => 'n***@example.com',
        ]);

        $answer = $this->asFace("/missions/{$mission->uuid}")
            ->assertOk()
            ->assertJsonPath('candidature', null)
            ->assertJsonPath('data.image_terms.finalite', 'Vidéos de présentation de la prestation (UGC)')
            ->assertJsonPath('data.image_terms.duree_annees', 2);

        $this->assertStringNotContainsString('Nala Signataire', (string) $answer->getContent());
    }

    // ===================================================================
    // L'adresse exacte : corps entier de chaque réponse
    // ===================================================================

    /** Aucune mission UGC sur le site public : la prestation suit cette règle, elle ne l'ouvre pas. */
    #[DataProvider('prestationPlaceForms')]
    public function test_the_public_site_shows_no_prestation_mission(string $form): void
    {
        $mission = $this->mission($form);

        $answers = [
            $this->getJson('/api/v1/public/missions')->assertOk()->assertJsonCount(0, 'data'),
            $this->getJson('/api/v1/public/missions?type_mission=ugc'),
            $this->getJson("/api/v1/public/missions/{$mission->slug}")->assertNotFound(),
            $this->getJson("/api/v1/public/producers/{$this->producer->slug}")->assertOk(),
        ];
        foreach ($answers as $answer) {
            $this->assertStringNotContainsString(self::ADDRESS, (string) $answer->getContent());
            $this->assertStringNotContainsString('Soin visage', (string) $answer->getContent());
        }

        // Même si la règle changeait, la ressource publique, gardée en cache, tait l'adresse.
        $public = (string) json_encode((new PublicMissionResource($mission))->resolve());
        $this->assertStringContainsString($mission->uuid, $public);
        $this->assertStringNotContainsString(self::ADDRESS, $public);
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_a_face_without_ugc_access_never_reads_the_address(string $form): void
    {
        $mission = $this->mission($form);

        $this->assertCarriesNoAddress($this->asFace('/ugc/missions')->assertOk(), $mission);
        $this->assertStringNotContainsString(self::ADDRESS, (string) $this->asFace("/missions/{$mission->uuid}")->assertForbidden()->getContent());
        $this->assertStringNotContainsString(self::ADDRESS, (string) $this->apply($mission)->assertForbidden()->getContent());
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_a_face_never_reads_the_address_before_nor_when_applying(string $form): void
    {
        $this->subscribe();
        $mission = $this->mission($form);

        $this->assertCarriesNoAddress($this->asFace('/ugc/missions')->assertOk(), $mission);
        $this->assertCarriesNoAddress($this->asFace("/missions/{$mission->uuid}")->assertOk(), $mission);

        $applied = (string) $this->apply($mission)->assertCreated()->getContent();
        $this->assertStringContainsString('"status":"pending"', $applied);
        $this->assertStringNotContainsString(self::ADDRESS, $applied);
        $this->assertStringNotContainsString('prestation_address', $applied);
    }

    /** Chaque état d'une candidate non retenue, mission encore ouverte puis clôturée. */
    #[DataProvider('unretainedStates')]
    public function test_an_unretained_face_never_reads_the_address(string $form, CandidatureStatus $status, MissionStatus $missionStatus): void
    {
        $candidature = $this->applied($status, $form);
        $mission = $candidature->mission;
        $mission->update(['status' => $missionStatus]);

        $this->assertCarriesNoAddress($this->asFace("/missions/{$mission->uuid}")->assertOk(), $mission);
        $this->assertCarriesNoAddress($this->asFace('/candidatures')->assertOk(), $mission);

        // Toutes les autres réponses d'une candidate, avec ou sans la mission dedans.
        $others = [
            $this->asFace('/ugc/missions')->assertOk(),
            $this->asFace('/missions')->assertOk(),
            $this->asFace('/dashboard/todo')->assertOk(),
            $this->asFace('/agenda?from=2026-12-01&to=2027-01-31')->assertOk(),
            $this->asFace('/notifications')->assertOk(),
            $this->asFace('/conversations')->assertOk(),
            $this->getJson('/api/v1/user/data-export')->assertOk(),
            $this->postJson("/api/v1/face/candidatures/{$candidature->uuid}/confirm"),
            $this->postJson("/api/v1/face/candidatures/{$candidature->uuid}/reconfirm"),
            $this->postJson("/api/v1/face/candidatures/{$candidature->uuid}/cancel"),
        ];
        foreach ($others as $index => $answer) {
            $this->assertStringNotContainsString(self::ADDRESS, (string) $answer->getContent(), "réponse {$index}");
            $this->assertStringNotContainsString('prestation_address', (string) $answer->getContent(), "réponse {$index}");
        }
    }

    /** @return array<string, array{0: string, 1: CandidatureStatus, 2: MissionStatus}> */
    public static function unretainedStates(): array
    {
        $cases = [];
        foreach (['prestation_only', 'paid_prestation'] as $form) {
            foreach ([CandidatureStatus::Pending, CandidatureStatus::Rejected, CandidatureStatus::Cancelled, CandidatureStatus::Expired] as $status) {
                foreach ([MissionStatus::Published, MissionStatus::Closed] as $missionStatus) {
                    $cases["{$form}, {$status->value}, mission {$missionStatus->value}"] = [$form, $status, $missionStatus];
                }
            }
        }

        return $cases;
    }

    /** Vrai refus, file synchrone : la notification et l'e-mail reçus nomment la mission, jamais son adresse. */
    #[DataProvider('prestationPlaceForms')]
    public function test_a_refusal_never_carries_the_address(string $form): void
    {
        $this->subscribe();
        $mission = $this->mission($form);
        $this->apply($mission)->assertCreated();
        $candidature = Candidature::query()->sole();

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/candidatures/{$candidature->uuid}/reject")
            ->assertOk();

        $notifications = (string) json_encode($this->asFace('/notifications')->assertOk()->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Appel UGC : soin visage éclat', $notifications);
        $this->assertStringNotContainsString(self::ADDRESS, $notifications);

        $mails = Mail::queued(CandidatureRefusedMail::class)->concat(Mail::sent(CandidatureRefusedMail::class));
        $this->assertCount(1, $mails);
        $body = html_entity_decode($mails->first()->render());
        $this->assertStringContainsString('Appel UGC : soin visage éclat', $body);
        $this->assertStringNotContainsString(self::ADDRESS, $body);
    }

    /** Une place confirmée par une Face n'ouvre rien à une autre. */
    public function test_the_place_of_another_face_opens_nothing(): void
    {
        $candidature = $this->applied(CandidatureStatus::Pending);
        $mission = $candidature->mission;
        $retained = Face::factory()->create();
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $retained->id]);
        $this->addPrestationPlace($mission, $retained);

        $this->assertCarriesNoAddress($this->asFace("/missions/{$mission->uuid}")->assertOk(), $mission);
        $this->assertCarriesNoAddress($this->asFace('/ugc/missions')->assertOk(), $mission);
        $this->assertCarriesNoAddress($this->asFace('/candidatures')->assertOk(), $mission);
    }

    private function apply(Mission $mission): TestResponse
    {
        return $this->actingAs($this->faceUser)
            ->postJson("/api/v1/face/missions/{$mission->uuid}/apply", ['message_motivation' => 'Je suis disponible toute la période.']);
    }

    /** Face abonnée et sa candidature, dans l'état demandé, à une nouvelle mission prestation. */
    private function applied(CandidatureStatus $status, string $form = 'prestation_only'): Candidature
    {
        $this->subscribe();

        return Candidature::create([
            'face_id' => $this->face->id,
            'mission_id' => $this->mission($form)->id,
            'status' => $status,
        ])->load('mission');
    }

    /** La mission est dans la réponse : l'absence d'adresse prouve quelque chose. */
    private function assertCarriesNoAddress(TestResponse $response, Mission $mission): void
    {
        $body = (string) $response->getContent();

        $this->assertStringContainsString($mission->uuid, $body);
        $this->assertStringNotContainsString(self::ADDRESS, $body);
        $this->assertStringNotContainsString('prestation_address', $body);
    }
}
