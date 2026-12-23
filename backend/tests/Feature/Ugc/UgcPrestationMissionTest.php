<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Models\Mission;
use App\Models\Producer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Mission UGC prestation (#333) : le Producteur offre une prestation à plusieurs Faces. Mêmes prix qu'une
 * mission produit, une période de validité de 7 à 60 jours, et une clôture des candidatures au plus tard
 * 7 jours avant le dernier jour de la période.
 *
 * Temps figé au mardi 22 décembre 2026, 10:00 UTC (11:00 au Bénin).
 */
class UgcPrestationMissionTest extends TestCase
{
    use RefreshDatabase;

    private User $producerUser;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-22 10:00:00');
        Storage::fake('public');
        Storage::fake('local');
        Queue::fake();

        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => Producer::factory()->create()->id,
        ]);
    }

    /**
     * Planche P1 : du 11 janvier au 9 février 2027 (30 jours), clôture le 4 janvier. Au plus tard : le
     * 2 février. Une preuve de prix est jointe : la mission n'attend pas l'admin.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function prestationData(array $extra = []): array
    {
        return [
            'titre' => 'Soin visage offert contre 2 vidéos',
            'description' => 'Nous cherchons 3 Faces pour filmer leur soin dans notre spa.',
            'profil_recherche' => 'Créatrices beauté à Cotonou',
            'date_limite_candidature' => '2027-01-04',
            'nombre_faces_voulu' => 3,
            'type_mission' => 'ugc',
            'genre_voulu' => 'femme',
            'type_compensation' => 'product',
            'ugc_nature' => 'prestation',
            'nom_produit' => 'Soin visage éclat 60 min',
            'valeur_produit' => 60000,
            'prestation_description' => 'Nettoyage, gommage, masque à l\'argile et massage du visage.',
            'prestation_location' => 'on_site',
            'lieu' => 'Cotonou, Haie Vive',
            'prestation_address' => 'Rue 12.104, Haie Vive, Cotonou',
            'validity_starts_on' => '2027-01-11',
            'validity_ends_on' => '2027-02-09',
            'price_proof_links' => ['https://spa-lumiere.example.com/carte'],
            ...$extra,
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function productData(array $extra = []): array
    {
        return [
            'titre' => 'Unboxing du coffret Karité',
            'description' => 'Nous cherchons des Faces pour un unboxing et un avis.',
            'profil_recherche' => 'Faces lifestyle, lumière naturelle',
            'date_limite_candidature' => '2026-12-29',
            'nombre_faces_voulu' => 2,
            'type_mission' => 'ugc',
            'genre_voulu' => 'femme',
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 60000,
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
            'price_proof_links' => ['https://boutique.example.com/karite'],
            ...$extra,
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function publish(array $data): TestResponse
    {
        return $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions', $data, ['Accept' => 'application/json']);
    }

    // ===================================================================
    // Les deux formules
    // ===================================================================

    public function test_a_prestation_only_mission_waits_for_the_commission_of_a_product_of_same_value(): void
    {
        $this->publish($this->prestationData())
            ->assertCreated()
            ->assertJsonPath('message', 'Mission UGC créée. Réglez la commission pour la publier.')
            ->assertJsonPath('data.status', 'pending_payment')
            ->assertJsonPath('data.type_compensation', 'product')
            ->assertJsonPath('data.type_compensation_label', 'Prestation seule')
            ->assertJsonPath('data.ugc_nature', 'prestation')
            ->assertJsonPath('data.nom_produit', 'Soin visage éclat 60 min')
            ->assertJsonPath('data.valeur_produit', 60000)
            ->assertJsonPath('data.prestation_description', 'Nettoyage, gommage, masque à l\'argile et massage du visage.')
            ->assertJsonPath('data.prestation_location', 'on_site')
            ->assertJsonPath('data.prestation_location_label', 'Sur place')
            ->assertJsonPath('data.lieu', 'Cotonou, Haie Vive')
            ->assertJsonPath('data.prestation_address', 'Rue 12.104, Haie Vive, Cotonou')
            ->assertJsonPath('data.validity_starts_on', '2027-01-11')
            ->assertJsonPath('data.validity_ends_on', '2027-02-09')
            ->assertJsonPath('data.nombre_videos', 2)
            // 5 % de 60 000 F = 3 000 F.
            ->assertJsonPath('data.commission_ugc', 3000)
            ->assertJsonPath('data.budget', 0)
            // Ni date ni durée de tournage, comme une mission produit.
            ->assertJsonPath('data.date_tournage', null)
            ->assertJsonPath('data.duree', null);

        $this->publish($this->productData())
            ->assertCreated()
            ->assertJsonPath('data.commission_ugc', 3000);
    }

    public function test_a_paid_prestation_mission_is_published_at_once_without_commission(): void
    {
        $this->publish($this->prestationData([
            'type_compensation' => 'hybrid',
            'montant_remuneration' => 40000,
            'nombre_videos' => 3,
        ]))
            ->assertCreated()
            ->assertJsonPath('message', 'Mission publiée avec succès')
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.type_compensation_label', 'Prestation + argent')
            ->assertJsonPath('data.ugc_nature', 'prestation')
            ->assertJsonPath('data.montant_remuneration', 40000)
            ->assertJsonPath('data.budget', 40000)
            ->assertJsonPath('data.nombre_videos', 3)
            ->assertJsonPath('data.commission_ugc', null);
    }

    public function test_a_prestation_mission_needs_no_product_photo_and_never_stores_one(): void
    {
        $this->publish($this->prestationData([
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
        ]))
            ->assertCreated()
            ->assertJsonCount(0, 'data.product_photos');
    }

    public function test_at_home_the_mission_names_a_city_and_keeps_no_address(): void
    {
        $this->publish($this->prestationData([
            'prestation_location' => 'at_face_home',
            'lieu' => 'Cotonou',
            'prestation_address' => null,
        ]))
            ->assertCreated()
            ->assertJsonPath('data.prestation_location', 'at_face_home')
            ->assertJsonPath('data.lieu', 'Cotonou')
            ->assertJsonPath('data.prestation_address', null);

        // Une adresse envoyée quand même n'est pas gardée.
        $this->publish($this->prestationData(['prestation_location' => 'at_face_home']))
            ->assertCreated()
            ->assertJsonPath('data.prestation_address', null);
    }

    // ===================================================================
    // Champs de la prestation
    // ===================================================================

    public function test_the_prestation_fields_are_required(): void
    {
        $this->publish($this->prestationData([
            'nom_produit' => '',
            'valeur_produit' => '',
            'prestation_description' => '',
            'lieu' => '',
            'prestation_address' => '',
            'validity_starts_on' => '',
            'validity_ends_on' => '',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'nom_produit' => 'Le nom de la prestation est obligatoire.',
                'valeur_produit' => 'La valeur déclarée est obligatoire.',
                'prestation_description' => 'La description de la prestation est obligatoire.',
                'lieu' => 'La ville et le quartier sont obligatoires.',
                'prestation_address' => 'L\'adresse exacte est obligatoire.',
                'validity_starts_on' => 'La date de début de la période de validité est obligatoire.',
                'validity_ends_on' => 'La date de fin de la période de validité est obligatoire.',
            ]);

        $this->publish($this->prestationData(['prestation_location' => '']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['prestation_location' => 'Indiquez où se passe la prestation.']);

        $this->assertSame(0, Mission::count());
    }

    public function test_at_home_only_the_city_is_required(): void
    {
        $this->publish($this->prestationData([
            'prestation_location' => 'at_face_home',
            'lieu' => '',
            'prestation_address' => '',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['lieu' => 'La ville où vous vous déplacez est obligatoire.'])
            ->assertJsonMissingValidationErrors(['prestation_address']);
    }

    public function test_an_unknown_nature_is_refused(): void
    {
        $this->publish($this->prestationData([
            'ugc_nature' => 'service',
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ugc_nature']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function publicTextsWithContactDetails(): array
    {
        return [
            'description de la prestation' => ['prestation_description', 'Soin du visage, appelez le 01 97 00 00 01.'],
            'ville et quartier' => ['lieu', 'Cotonou, Haie Vive, 01 97 00 00 01'],
            'titre' => ['titre', 'Soin visage : appelez le 01 97 00 00 01'],
            'profil recherché' => ['profil_recherche', 'Créatrices beauté, écrivez-moi à spa@lumiere.bj'],
            'nom de la prestation' => ['nom_produit', 'Soin éclat @spalumiere'],
            'description de la mission' => ['description', 'Réservez sur instagram.com/spalumiere avant de venir.'],
        ];
    }

    #[DataProvider('publicTextsWithContactDetails')]
    public function test_public_texts_refuse_contact_details(string $field, string $text): void
    {
        $this->publish($this->prestationData([$field => $text]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field => 'Pour votre sécurité, ne partagez pas de coordonnées']);

        $this->assertSame(0, Mission::count());
    }

    /** Une mission produit accepte toujours ces textes : la règle ne vaut que pour une prestation. */
    public function test_a_product_mission_keeps_its_own_rule(): void
    {
        $this->publish($this->productData([
            'titre' => 'Coffret karité : 01 97 00 00 01',
            'profil_recherche' => 'Écrivez-moi à spa@lumiere.bj',
            'nom_produit' => 'Coffret @spalumiere',
        ]))->assertCreated();
    }

    public function test_the_exact_address_may_carry_a_phone_number(): void
    {
        $this->publish($this->prestationData(['prestation_address' => 'Rue 12.104, Haie Vive, sonner au 01 97 00 00 01']))
            ->assertCreated()
            ->assertJsonPath('data.prestation_address', 'Rue 12.104, Haie Vive, sonner au 01 97 00 00 01');
    }

    // ===================================================================
    // Période de validité : mêmes bornes et mêmes messages que le booking
    // ===================================================================

    public function test_a_period_of_6_days_is_refused_and_7_days_accepted(): void
    {
        // Du 11 au 16 janvier inclus = 6 jours. Clôture possible jusqu'au 9 janvier (16 − 7).
        $this->publish($this->prestationData(['validity_ends_on' => '2027-01-16']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'validity_ends_on' => "Choisissez une période d’au moins 7\u{00A0}jours\u{00A0}: le 17/01/2027 au plus tôt.",
            ])
            ->assertJsonMissingValidationErrors(['date_limite_candidature']);

        $this->publish($this->prestationData(['validity_ends_on' => '2027-01-17']))->assertCreated();
    }

    public function test_a_period_of_61_days_is_refused_and_60_days_accepted(): void
    {
        // Du 11 janvier au 11 mars inclus = 21 + 28 + 11 = 60 jours.
        $this->publish($this->prestationData(['validity_ends_on' => '2027-03-12']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'validity_ends_on' => "Choisissez une période de 60\u{00A0}jours au plus\u{00A0}: le 11/03/2027 au plus tard.",
            ]);

        $this->publish($this->prestationData(['validity_ends_on' => '2027-03-11']))->assertCreated();
    }

    public function test_the_period_starts_today_in_benin_at_the_earliest(): void
    {
        // 23:30 UTC le 21 = 00:30 le 22 au Bénin.
        Carbon::setTestNow('2026-12-21 23:30:00');

        $this->publish($this->prestationData(['validity_starts_on' => '2026-12-21', 'validity_ends_on' => '2027-01-20']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'validity_starts_on' => 'La période de validité ne peut pas commencer avant aujourd’hui.',
            ]);

        $this->publish($this->prestationData(['validity_starts_on' => '2026-12-22', 'validity_ends_on' => '2027-01-20']))
            ->assertCreated();
    }

    // ===================================================================
    // Clôture des candidatures : 7 jours avant le dernier jour, au plus tard
    // ===================================================================

    public function test_applications_close_7_days_before_the_last_day_at_the_latest(): void
    {
        // Fin le 9 février : le 2 février convient, le 3 non.
        $this->publish($this->prestationData(['date_limite_candidature' => '2027-02-02']))->assertCreated();

        $this->publish($this->prestationData(['date_limite_candidature' => '2027-02-03']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'date_limite_candidature' => "Choisissez une date au plus tard le 02/02/2027, 7\u{00A0}jours avant la fin de la période.",
            ]);
    }

    public function test_the_margin_before_the_last_day_is_a_setting(): void
    {
        config(['ugc.mission_prestation.application_margin_days' => 10]);

        $this->publish($this->prestationData(['date_limite_candidature' => '2027-01-31']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'date_limite_candidature' => "Choisissez une date au plus tard le 30/01/2027, 10\u{00A0}jours avant la fin de la période.",
            ]);

        $this->publish($this->prestationData(['date_limite_candidature' => '2027-01-30']))->assertCreated();
    }

    public function test_a_short_period_and_a_late_deadline_are_refused_together(): void
    {
        // Planche P1 « erreurs » : du 11 au 14 janvier, clôture le 12.
        $this->publish($this->prestationData([
            'validity_ends_on' => '2027-01-14',
            'date_limite_candidature' => '2027-01-12',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'validity_ends_on' => "Choisissez une période d’au moins 7\u{00A0}jours\u{00A0}: le 17/01/2027 au plus tôt.",
                'date_limite_candidature' => "Choisissez une date au plus tard le 07/01/2027, 7\u{00A0}jours avant la fin de la période.",
            ]);
    }

    public function test_a_period_ending_too_soon_for_any_deadline_is_refused_with_the_first_end_that_works(): void
    {
        // Du 22 au 28 décembre : la clôture devrait tomber le 21, déjà passé. Première clôture possible :
        // demain, le 23 ; la période finit donc le 30 décembre au plus tôt.
        $this->publish($this->prestationData([
            'validity_starts_on' => '2026-12-22',
            'validity_ends_on' => '2026-12-28',
            'date_limite_candidature' => '2026-12-23',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'validity_ends_on' => "Choisissez une fin au plus tôt le 30/12/2026\u{00A0}: les candidatures se clôturent au moins 7\u{00A0}jours avant.",
            ])
            ->assertJsonMissingValidationErrors(['date_limite_candidature']);

        $this->publish($this->prestationData([
            'validity_starts_on' => '2026-12-22',
            'validity_ends_on' => '2026-12-30',
            'date_limite_candidature' => '2026-12-23',
        ]))->assertCreated();
    }

    /** 23:30 UTC le 22 = 00:30 le 23 au Bénin : « demain » est le 24. */
    public function test_the_deadline_is_read_on_the_benin_calendar(): void
    {
        Carbon::setTestNow('2026-12-22 23:30:00');

        // Fin le 30 : la clôture tomberait le 23, aujourd'hui au Bénin. Première fin possible : le 31.
        $this->publish($this->prestationData([
            'validity_starts_on' => '2026-12-23', 'validity_ends_on' => '2026-12-30', 'date_limite_candidature' => '2026-12-24',
        ]))->assertUnprocessable()->assertJsonValidationErrors([
            'validity_ends_on' => "Choisissez une fin au plus tôt le 31/12/2026\u{00A0}: les candidatures se clôturent au moins 7\u{00A0}jours avant.",
        ]);

        $period = ['validity_starts_on' => '2026-12-23', 'validity_ends_on' => '2026-12-31'];
        $this->publish($this->prestationData([...$period, 'date_limite_candidature' => '2026-12-23']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_limite_candidature' => 'La date limite doit être dans le futur.']);
        $this->publish($this->prestationData([...$period, 'date_limite_candidature' => '2026-12-24']))->assertCreated();
    }

    public function test_a_product_mission_has_no_such_limit(): void
    {
        $this->publish($this->productData([
            'date_limite_candidature' => '2027-02-08',
            'validity_starts_on' => '2027-01-11',
            'validity_ends_on' => '2027-02-09',
        ]))->assertCreated();
    }

    // ===================================================================
    // Une mission produit ne change pas
    // ===================================================================

    public function test_a_product_mission_ignores_the_prestation_fields_and_still_needs_its_photo(): void
    {
        $fields = [
            'prestation_description' => 'ignorée',
            'prestation_location' => 'on_site',
            'prestation_address' => 'ignorée',
            'validity_starts_on' => '2027-01-11',
            'validity_ends_on' => '2027-02-09',
            'lieu' => 'Cotonou',
        ];

        $this->publish($this->productData([...$fields, 'product_photos' => null]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_photos']);

        foreach ([$fields, [...$fields, 'ugc_nature' => 'product']] as $extra) {
            $this->publish($this->productData($extra))
                ->assertCreated()
                ->assertJsonPath('data.ugc_nature', 'product')
                ->assertJsonPath('data.type_compensation_label', 'Produit seul')
                ->assertJsonCount(1, 'data.product_photos')
                ->assertJsonPath('data.lieu', null)
                ->assertJsonPath('data.prestation_description', null)
                ->assertJsonPath('data.prestation_location', null)
                ->assertJsonPath('data.prestation_address', null)
                ->assertJsonPath('data.validity_starts_on', null)
                ->assertJsonPath('data.validity_ends_on', null);
        }
    }

    public function test_a_published_prestation_mission_cannot_be_modified(): void
    {
        $id = $this->publish($this->prestationData(['type_compensation' => 'hybrid', 'montant_remuneration' => 40000, 'nombre_videos' => 2]))
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($this->producerUser)
            ->putJson("/api/v1/producer/missions/{$id}", $this->prestationData(['validity_ends_on' => '2027-03-01']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mission' => 'Une mission UGC ne peut pas être modifiée.']);

        $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$id}")
            ->assertOk()
            ->assertJsonPath('data.validity_ends_on', '2027-02-09');
    }
}
