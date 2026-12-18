<?php

declare(strict_types=1);

namespace Tests\Feature\Mission;

use App\Models\Mission;
use App\Models\Producer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CreateUgcMissionTest extends TestCase
{
    use RefreshDatabase;

    private User $producerUser;

    private Producer $producer;

    protected function setUp(): void
    {
        parent::setUp();

        // Photos produit mission = disque `public`.
        Storage::fake('public');

        $this->producer = Producer::factory()->create();
        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $this->producer->id,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getValidUgcMissionData(): array
    {
        return [
            'titre' => 'Appel UGC — Unboxing Tenue Shade Fit',
            'description' => 'Nous cherchons des créatrices pour un unboxing + avis de notre nouvelle tenue.',
            'date_tournage' => now()->addMonth()->format('Y-m-d'),
            'profil_recherche' => 'Créatrices lifestyle, lumière naturelle, voix off FR',
            'date_limite_candidature' => now()->addWeeks(2)->format('Y-m-d'),
            'nombre_faces_voulu' => 3,
            'type_mission' => 'ugc',
            'genre_voulu' => 'femme',
            'lieu' => 'Cotonou, Bénin',
            'duree' => 'Livrables vidéo (Unboxing + Avis)',
            'type_compensation' => 'product',
            'nom_produit' => 'Tenue Shade Fit',
            'valeur_produit' => 20000, // → commission plancher 2500
            // Photos produit obligatoires (1-2) depuis la décision PO 2026-07-07.
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 900, 900)],
            // PAS de 'budget' : dérivé serveur (D-1.3.b)
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getValidUgcHybridMissionData(): array
    {
        return array_merge($this->getValidUgcMissionData(), [
            'type_compensation' => 'hybrid',
            'valeur_produit' => 50000,        // → commission 5000
            'nombre_videos' => 3,
            'montant_remuneration' => 15000,  // → budget dérivé 15000
        ]);
    }

    public function test_server_ignores_client_submitted_commission(): void
    {
        $data = $this->getValidUgcMissionData();
        $data['commission_ugc'] = 999999; // tentative client falsifiée

        // serveur recalcule (valeur_produit 20000 → 2500), valeur client ignorée
        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', $data)
            ->assertCreated()
            ->assertJsonPath('data.commission_ugc', 2500);

        $this->assertDatabaseMissing('missions', ['commission_ugc' => 999999]);
    }

    public function test_producer_can_create_ugc_product_only_mission(): void
    {
        // Avec une preuve de prix : pas de vérification de l'admin avant la commission (#316).
        $response = $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', [...$this->getValidUgcMissionData(), 'price_proof_links' => ['https://boutique.example.com/tenue']]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'pending_payment')
            ->assertJsonPath('data.status_label', 'En attente de paiement')
            ->assertJsonPath('data.type_mission', 'ugc')
            ->assertJsonPath('data.type_mission_label', 'UGC')
            ->assertJsonPath('data.type_compensation', 'product')
            ->assertJsonPath('data.type_compensation_label', 'Produit seul')
            ->assertJsonPath('data.nom_produit', 'Tenue Shade Fit')
            ->assertJsonPath('data.valeur_produit', 20000)
            ->assertJsonPath('data.nombre_videos', 2)
            ->assertJsonPath('data.commission_ugc', 2500)
            ->assertJsonPath('data.montant_remuneration', null)
            ->assertJsonPath('data.budget', 0)
            ->assertJsonPath('message', 'Mission UGC créée. Réglez la commission pour la publier.');

        $this->assertDatabaseHas('missions', [
            'producer_id' => $this->producer->id,
            'type_mission' => 'ugc',
            'type_compensation' => 'product',
            'nombre_videos' => 2,
            'commission_ugc' => 2500,
            'montant_remuneration' => null,
            'budget' => 0,
            'status' => 'pending_payment',
        ]);
    }

    public function test_producer_can_create_ugc_hybrid_mission(): void
    {
        // ugc-8-4 (D-8.4.c) : l'hybride est publié DIRECTEMENT sans paiement
        // (commission_ugc null — la commission WeAct porte sur le cash, prélevée par-Face
        // à l'acceptation). Le produit-seul garde son gate PendingPayment + commission.
        // Avec une preuve de prix : publiée sans attendre l'admin (#316).
        $response = $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', [...$this->getValidUgcHybridMissionData(), 'price_proof_links' => ['https://boutique.example.com/tenue']]);

        $response->assertCreated()
            ->assertJsonPath('data.type_compensation', 'hybrid')
            ->assertJsonPath('data.type_compensation_label', 'Produit + argent')
            ->assertJsonPath('data.valeur_produit', 50000)
            ->assertJsonPath('data.nombre_videos', 3)
            ->assertJsonPath('data.commission_ugc', null)
            ->assertJsonPath('data.montant_remuneration', 15000)
            ->assertJsonPath('data.budget', 15000)
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('message', 'Mission publiée avec succès');

        $this->assertDatabaseHas('missions', [
            'producer_id' => $this->producer->id,
            'type_mission' => 'ugc',
            'type_compensation' => 'hybrid',
            'commission_ugc' => null,
            'montant_remuneration' => 15000,
            'budget' => 15000,
            'nombre_videos' => 3,
            'status' => 'published',
        ]);
    }

    public function test_ugc_product_only_forces_video_count_to_2(): void
    {
        $data = $this->getValidUgcMissionData();
        $data['nombre_videos'] = 5; // client tente d'imposer 5 en produit seul

        $response = $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', $data);

        $response->assertCreated()
            ->assertJsonPath('data.nombre_videos', 2);

        $this->assertDatabaseHas('missions', [
            'type_mission' => 'ugc',
            'type_compensation' => 'product',
            'nombre_videos' => 2,
        ]);
    }

    public function test_ugc_mission_does_not_require_budget(): void
    {
        $data = $this->getValidUgcMissionData();
        unset($data['budget']); // déjà absent, on s'assure qu'aucun budget n'est exigé

        $response = $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', $data);

        // Prouve que `budget` n'est pas requis pour l'UGC (dérivé serveur à 0).
        $response->assertCreated()
            ->assertJsonPath('data.budget', 0);
    }

    public function test_ugc_hybrid_requires_remuneration(): void
    {
        $data = $this->getValidUgcHybridMissionData();
        unset($data['montant_remuneration']);

        $response = $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', $data);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('montant_remuneration');
    }

    public function test_ugc_hybrid_requires_nombre_videos(): void
    {
        $data = $this->getValidUgcHybridMissionData();
        unset($data['nombre_videos']);

        $response = $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', $data);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('nombre_videos');
    }

    public function test_ugc_hybrid_rejects_video_count_below_2(): void
    {
        $data = $this->getValidUgcHybridMissionData();
        $data['nombre_videos'] = 1; // option B : hybride à 1 désormais refusé (ugc-4-0)

        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', $data)
            ->assertStatus(422)
            ->assertJsonValidationErrors('nombre_videos');
    }

    public function test_ugc_hybrid_accepts_video_count_of_2(): void
    {
        $data = $this->getValidUgcHybridMissionData();
        $data['nombre_videos'] = 2; // nouveau plancher (ugc-4-0)

        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', $data)
            ->assertCreated()
            ->assertJsonPath('data.nombre_videos', 2);
    }

    public function test_ugc_requires_valeur_produit(): void
    {
        $data = $this->getValidUgcMissionData();
        unset($data['valeur_produit']);

        $response = $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', $data);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('valeur_produit');
    }

    public function test_ugc_mission_requires_product_photos(): void
    {
        // Décision PO 2026-07-07 : au moins une photo produit est obligatoire (1-2).
        $data = $this->getValidUgcMissionData();
        unset($data['product_photos']);

        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', $data)
            ->assertStatus(422)
            ->assertJsonValidationErrors('product_photos')
            ->assertJsonPath('errors.product_photos.0', 'Au moins une photo du produit est requise.');

        $this->assertDatabaseCount('missions', 0);
    }

    public function test_ugc_requires_valid_type_compensation(): void
    {
        $data = $this->getValidUgcMissionData();
        $data['type_compensation'] = 'invalid';

        $response = $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', $data);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('type_compensation');
    }

    public function test_ugc_product_only_ignores_client_supplied_financial_fields(): void
    {
        // AC3 / autorité serveur : le client tente d'imposer des montants financiers.
        // Tous sont absents de validated() (aucune règle UGC produit seul) et écrasés serveur.
        $data = $this->getValidUgcMissionData();
        $data['commission_ugc'] = 1;            // tentative de sous-payer la commission WeAct
        $data['montant_remuneration'] = 99999;  // ignoré en produit seul (jamais hybride)
        $data['budget'] = 99999;                // tentative d'imposer un budget (dérivé serveur)

        $response = $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', $data);

        // valeur_produit=20000 → commission plancher 2500, recalculée serveur.
        $response->assertCreated()
            ->assertJsonPath('data.commission_ugc', 2500)
            ->assertJsonPath('data.montant_remuneration', null)
            ->assertJsonPath('data.budget', 0);

        $this->assertDatabaseHas('missions', [
            'type_mission' => 'ugc',
            'type_compensation' => 'product',
            'commission_ugc' => 2500,
            'montant_remuneration' => null,
            'budget' => 0,
        ]);

        // Le montant frauduleux ne doit jamais être persisté.
        $this->assertDatabaseMissing('missions', [
            'commission_ugc' => 1,
        ]);
    }

    public function test_ugc_mission_not_visible_in_public_listing(): void
    {
        // Une mission standard publiée (visible) sert de témoin pour prouver que
        // le listing fonctionne et exclut uniquement la mission UGC pending_payment.
        Mission::factory()->published()->create([
            'producer_id' => $this->producer->id,
            'date_limite_candidature' => now()->addWeek(),
        ]);

        $createResponse = $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', $this->getValidUgcMissionData());

        $createResponse->assertCreated();
        $ugcUuid = $createResponse->json('data.id');

        // Route publique, sans authentification.
        $response = $this->getJson('/api/v1/public/missions');

        $response->assertOk()
            ->assertJsonCount(1, 'data')                  // seule la mission standard publiée
            ->assertJsonMissing(['id' => $ugcUuid]);      // la mission UGC pending_payment est absente
    }

    public function test_ugc_mission_created_without_shoot_fields_stores_null(): void
    {
        $payload = $this->getValidUgcMissionData();
        unset($payload['date_tournage'], $payload['lieu'], $payload['duree']);

        $response = $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', $payload);

        $response->assertCreated();
        $this->assertDatabaseHas('missions', [
            'titre' => $payload['titre'],
            'date_tournage' => null,
            'lieu' => null,
            'duree' => null,
            'type_mission' => 'ugc',
        ]);
    }

    public function test_ugc_mission_never_persists_shoot_fields_even_when_sent(): void
    {
        // helper complet (envoie encore date_tournage/lieu/duree) → serveur les droppe
        $response = $this->actingAs($this->producerUser)
            ->postJson('/api/v1/producer/missions', $this->getValidUgcMissionData());

        $response->assertCreated();
        $this->assertDatabaseHas('missions', [
            'type_mission' => 'ugc', 'date_tournage' => null, 'lieu' => null, 'duree' => null,
        ]);
    }
}
