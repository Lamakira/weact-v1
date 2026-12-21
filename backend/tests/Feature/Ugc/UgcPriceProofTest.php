<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Http\Resources\BookingResource;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Mission;
use App\Models\PriceProof;
use App\Models\Producer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Preuve de prix (#315) : photo, PDF ou lien public joints à la création d'un booking UGC
 * ou d'une mission UGC, stockés sur le disque privé et servis par URL signée au Producteur,
 * à la Face du deal et à l'admin. Un tiers est refusé, même avec l'identifiant.
 */
class UgcPriceProofTest extends TestCase
{
    use RefreshDatabase;

    private const PDF_BYTES = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private User $producerUser;

    private User $faceUser;

    private Face $face;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Queue::fake();

        $producer = Producer::factory()->create();
        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $producer->id,
        ]);

        $this->face = Face::factory()->create(['is_available' => true]);
        $this->faceUser = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $this->face->id,
        ]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function bookingData(array $extra = []): array
    {
        return [
            'face_id' => $this->face->uuid,
            'type_contenu' => 'UGC',
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 20000,
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
            ...$extra,
        ];
    }

    /** Le chat s'ouvre à l'acceptation : c'est là que la Face reçoit les preuves de prix. */
    private function faceAcceptsToOpenChat(Booking $booking): void
    {
        $booking->update(['status' => BookingStatus::CommissionPaid]);
        $this->actingAs($this->faceUser)->postJson('/api/v1/bookings/'.$booking->uuid.'/accept')->assertOk();
    }

    private function pdf(string $name = 'carte-des-prix.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::PDF_BYTES);
    }

    public function test_a_pdf_proof_is_stored_privately_and_shown_to_the_face_with_a_signed_url(): void
    {
        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', $this->bookingData([
                'price_proof_files' => [$this->pdf()],
            ]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.price_proof_required', true)
            ->assertJsonCount(1, 'data.price_proofs');

        $booking = Booking::firstOrFail();
        $this->faceAcceptsToOpenChat($booking);
        $proofs = $this->actingAs($this->faceUser)
            ->getJson('/api/v1/bookings/'.$booking->uuid)
            ->assertOk()
            ->json('data.price_proofs');

        $this->assertCount(1, $proofs);
        $this->assertSame('file', $proofs[0]['kind']);
        $this->assertSame('carte-des-prix.pdf', $proofs[0]['name']);
        $this->assertSame('application/pdf', $proofs[0]['mime_type']);
        $this->assertTrue(HttpRequest::create((string) $proofs[0]['url'])->hasValidSignature());

        $file = $this->get((string) $proofs[0]['url'])->assertOk();
        $this->assertSame('application/pdf', $file->headers->get('Content-Type'));
        $this->assertSame('nosniff', $file->headers->get('X-Content-Type-Options'));
        $this->assertSame([], Storage::disk('public')->allFiles('price-proofs'));
    }

    public function test_a_file_with_an_accented_name_opens(): void
    {
        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', $this->bookingData([
                'price_proof_files' => [$this->pdf('Carte des prix été 2026.pdf')],
            ]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.price_proofs.0.name', 'Carte des prix été 2026.pdf');

        $this->faceAcceptsToOpenChat(Booking::firstOrFail());
        $url = (string) $this->actingAs($this->faceUser)
            ->getJson('/api/v1/bookings/'.Booking::firstOrFail()->uuid)
            ->json('data.price_proofs.0.url');

        $disposition = (string) $this->get($url)->assertOk()->headers->get('Content-Disposition');
        $this->assertStringStartsWith('inline;', $disposition);
        $this->assertStringContainsString("filename*=utf-8''Carte%20des%20prix%20%C3%A9t%C3%A9%202026.pdf", $disposition);
    }

    /** @return array<string, array{0: string}> */
    public static function namesWithoutAsciiLetters(): array
    {
        return [
            'un seul émoji' => ['😀'],
            'des pour cent' => ['%%'],
            'des espaces' => ['   '],
            'une barre' => ['/'],
            'un retour à la ligne et un émoji' => ["😀\n"],
        ];
    }

    #[DataProvider('namesWithoutAsciiLetters')]
    public function test_a_file_whose_name_has_no_ascii_letter_opens_under_a_default_name(string $name): void
    {
        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', $this->bookingData(['price_proof_files' => [$this->pdf()]]), ['Accept' => 'application/json'])
            ->assertCreated();
        $proof = Booking::firstOrFail()->priceProofs()->sole();
        $proof->update(['original_name' => $name]);

        $disposition = (string) $this->get((string) $proof->openUrl())->assertOk()->headers->get('Content-Disposition');
        $this->assertStringStartsWith('inline; filename=preuve', $disposition);
    }

    public function test_several_proofs_photo_pdf_and_link_are_kept_in_order(): void
    {
        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', $this->bookingData([
                'price_proof_files' => [UploadedFile::fake()->image('carte.png', 800, 600), $this->pdf('devis.pdf')],
                'price_proof_links' => ['https://boutique.example.com/coffret-karite'],
            ]), ['Accept' => 'application/json'])
            ->assertCreated();

        $booking = Booking::firstOrFail();
        $proofs = $this->actingAs($this->producerUser)
            ->getJson('/api/v1/bookings/'.$booking->uuid)
            ->assertOk()
            ->json('data.price_proofs');

        $this->assertSame(['file', 'file', 'link'], array_column($proofs, 'kind'));
        $this->assertSame(['carte.png', 'devis.pdf', 'https://boutique.example.com/coffret-karite'], array_column($proofs, 'name'));
        $this->assertSame(['image/png', 'application/pdf', null], array_column($proofs, 'mime_type'));
        // Un lien s'ouvre tel quel ; un fichier par URL signée.
        $this->assertSame('https://boutique.example.com/coffret-karite', $proofs[2]['url']);
        $this->get((string) $proofs[0]['url'])->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertCount(2, Storage::disk('local')->allFiles('ugc/price-proofs'));
    }

    public function test_a_request_without_proof_is_created_waiting_for_the_admin_in_the_new_regime(): void
    {
        // #316 : sans preuve, la demande est créée mais attend la vérification de l'admin.
        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', $this->bookingData(), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.price_proof_required', true)
            ->assertJsonPath('data.price_review_status', 'pending')
            ->assertJsonCount(0, 'data.price_proofs');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function refusedProofs(): array
    {
        return [
            'faux PDF (page web renommée)' => [
                ['price_proof_files' => [UploadedFile::fake()->createWithContent('facture.pdf', '<html><body>facture</body></html>')]],
                'price_proof_files.0',
                'Chaque preuve de prix doit être une photo (JPG ou PNG) ou un PDF.',
            ],
            'document Word' => [
                ['price_proof_files' => [UploadedFile::fake()->create('devis.docx', 100, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')]],
                'price_proof_files.0',
                'Chaque preuve de prix doit être une photo (JPG ou PNG) ou un PDF.',
            ],
            'PDF de plus de 10 Mo' => [
                ['price_proof_files' => [UploadedFile::fake()->createWithContent('catalogue.pdf', self::PDF_BYTES)->size(11 * 1024)]],
                'price_proof_files.0',
                'Chaque PDF ne doit pas dépasser 10 Mo.',
            ],
            'photo de plus de 8 Mo' => [
                ['price_proof_files' => [UploadedFile::fake()->image('carte.jpg', 600, 600)->size(9 * 1024)]],
                'price_proof_files.0',
                'Chaque photo de preuve ne doit pas dépasser 8 Mo.',
            ],
            'lien sans https' => [
                ['price_proof_links' => ['http://boutique.example.com']],
                'price_proof_links.0',
                'Chaque lien doit être une adresse complète qui commence par https://.',
            ],
            'texte qui n\'est pas un lien' => [
                ['price_proof_links' => ['ma boutique au marché Dantokpa']],
                'price_proof_links.0',
                'Chaque lien doit être une adresse complète qui commence par https://.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $proofs
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedProofs')]
    public function test_a_refused_proof_has_a_clear_message_and_nothing_is_created(array $proofs, string $field, string $message): void
    {
        $response = $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', $this->bookingData($proofs), ['Accept' => 'application/json'])
            ->assertUnprocessable();

        $this->assertContains($message, $response->json('errors')[$field] ?? [], (string) json_encode($response->json('errors')));
        $this->assertSame(0, Booking::count());
        $this->assertSame(0, PriceProof::count());
        $this->assertSame([], Storage::disk('local')->allFiles('ugc/price-proofs'));
    }

    public function test_more_than_five_proofs_files_and_links_together_are_refused(): void
    {
        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', $this->bookingData([
                'price_proof_files' => [$this->pdf('a.pdf'), $this->pdf('b.pdf'), $this->pdf('c.pdf')],
                'price_proof_links' => ['https://a.example.com', 'https://b.example.com', 'https://c.example.com'],
            ]), ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.price_proofs.0', 'Vous pouvez joindre au plus 5 preuves de prix, fichiers et liens réunis.');

        $this->assertSame(0, Booking::count());
    }

    public function test_a_third_party_is_refused_even_with_the_proof_identifier(): void
    {
        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', $this->bookingData(['price_proof_files' => [$this->pdf()]]), ['Accept' => 'application/json'])
            ->assertCreated();
        $booking = Booking::firstOrFail();
        $proof = PriceProof::firstOrFail();

        $stranger = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => Producer::factory()->create()->id,
        ]);

        // Le deal lui est refusé : aucune URL signée ne lui est jamais remise.
        $this->actingAs($stranger)
            ->getJson('/api/v1/bookings/'.$booking->uuid)
            ->assertForbidden()
            ->assertJsonMissingPath('data.price_proofs');

        // L'identifiant seul ne suffit pas, connecté ou non.
        $this->actingAs($stranger)->get('/api/v1/price-proofs/'.$proof->uuid)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->get('/api/v1/price-proofs/'.$proof->uuid)->assertForbidden();
        // Une signature trafiquée non plus.
        $this->get('/api/v1/price-proofs/'.$proof->uuid.'?expires=9999999999&signature=abc')->assertForbidden();
    }

    public function test_a_signed_url_expires(): void
    {
        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', $this->bookingData(['price_proof_files' => [$this->pdf()]]), ['Accept' => 'application/json'])
            ->assertCreated();

        $this->faceAcceptsToOpenChat(Booking::firstOrFail());
        $url = (string) $this->actingAs($this->faceUser)
            ->getJson('/api/v1/bookings/'.Booking::firstOrFail()->uuid)
            ->json('data.price_proofs.0.url');

        $this->travel(31)->minutes();

        $this->get($url)->assertForbidden();
    }

    public function test_an_existing_booking_without_proof_still_shows_and_works(): void
    {
        $booking = Booking::factory()->create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
            'type_contenu' => 'UGC',
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 20000,
            'nombre_videos' => 2,
            'commission_ugc' => 2500,
            'tarif_base' => 0,
            'montant_face_recoit' => 0,
            'montant_total_producteur' => 2500,
            'date_debut' => null,
            'date_fin' => null,
            'duree_heures' => null,
            'lieu' => null,
        ]);

        // La Face n'a pas la clé tant que le chat est fermé ; le Producteur voit une liste vide.
        $this->actingAs($this->faceUser)
            ->getJson('/api/v1/bookings/'.$booking->uuid)
            ->assertOk()
            ->assertJsonPath('data.price_proof_required', false)
            ->assertJsonMissingPath('data.price_proofs');
        $this->actingAs($this->producerUser)
            ->getJson('/api/v1/bookings/'.$booking->uuid)
            ->assertOk()
            ->assertJsonPath('data.price_proof_required', false)
            ->assertJsonCount(0, 'data.price_proofs');

        // La Face peut toujours refuser la demande.
        $this->actingAs($this->faceUser)
            ->postJson('/api/v1/bookings/'.$booking->uuid.'/refuse', ['cancellation_reason' => 'Pas disponible ce mois-ci'])
            ->assertOk();
    }

    // --- Mission UGC ---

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
            'date_limite_candidature' => now()->addWeeks(2)->format('Y-m-d'),
            'nombre_faces_voulu' => 2,
            'type_mission' => 'ugc',
            'genre_voulu' => 'femme',
            'type_compensation' => 'hybrid', // publiée tout de suite, visible des Faces
            'nombre_videos' => 2,
            'montant_remuneration' => 15000,
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 20000,
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
            ...$extra,
        ];
    }

    public function test_a_mission_proof_is_private_and_shown_to_the_face_and_the_producer(): void
    {
        $created = $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions', $this->missionData([
                'price_proof_files' => [$this->pdf('tarifs.pdf')],
                'price_proof_links' => ['https://boutique.example.com/karite'],
            ]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.price_proof_required', true)
            ->assertJsonCount(2, 'data.price_proofs');

        $missionId = (string) $created->json('data.id');
        $this->assertCount(1, Storage::disk('local')->allFiles('ugc/price-proofs'));
        $this->assertSame([], Storage::disk('public')->allFiles('ugc/price-proofs'));

        $producerProofs = $this->actingAs($this->producerUser)
            ->getJson('/api/v1/producer/missions/'.$missionId)
            ->assertOk()
            ->json('data.price_proofs');
        $this->assertSame(['tarifs.pdf', 'https://boutique.example.com/karite'], array_column($producerProofs, 'name'));

        Candidature::factory()->create([
            'face_id' => $this->face->id,
            'mission_id' => Mission::where('uuid', $missionId)->firstOrFail()->id,
            'status' => CandidatureStatus::Confirmed,
        ]);
        $faceProofs = $this->actingAs($this->faceUser)
            ->getJson('/api/v1/face/missions/'.$missionId)
            ->assertOk()
            ->json('data.price_proofs');
        $this->assertSame(['file', 'link'], array_column($faceProofs, 'kind'));
        $this->get((string) $faceProofs[0]['url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    // --- Chat fermé avant le deal : la Face ne reçoit pas les preuves (#315, décision PO 2026-12-21) ---

    public function test_the_face_gets_the_booking_proofs_only_once_the_chat_opens(): void
    {
        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', $this->bookingData(['price_proof_links' => ['https://wa.me/22990000000']]), ['Accept' => 'application/json'])
            ->assertCreated();
        $booking = Booking::firstOrFail();
        $booking->update(['status' => BookingStatus::CommissionPaid]);

        // Avant l'acceptation : le Producteur propriétaire les voit, la Face non.
        $this->actingAs($this->producerUser)
            ->getJson('/api/v1/bookings/'.$booking->uuid)
            ->assertOk()
            ->assertJsonCount(1, 'data.price_proofs');
        $this->actingAs($this->faceUser)
            ->getJson('/api/v1/bookings/'.$booking->uuid)
            ->assertOk()
            ->assertJsonPath('data.price_proof_required', true)
            ->assertJsonMissingPath('data.price_proofs');

        // À l'acceptation, le chat s'ouvre : la réponse et la fiche portent les preuves.
        $this->actingAs($this->faceUser)
            ->postJson('/api/v1/bookings/'.$booking->uuid.'/accept')
            ->assertOk()
            ->assertJsonCount(1, 'data.price_proofs');
        $this->actingAs($this->faceUser)
            ->getJson('/api/v1/bookings/'.$booking->uuid)
            ->assertOk()
            ->assertJsonCount(1, 'data.price_proofs');
    }

    /** Revue de #325 : la fiche ne montre les preuves qu'aux lecteurs nommés ; tout autre lecteur n'a rien. */
    public function test_the_booking_proofs_are_hidden_from_any_reader_who_is_not_named(): void
    {
        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', $this->bookingData(['price_proof_links' => ['https://wa.me/22990000000']]), ['Accept' => 'application/json'])
            ->assertCreated();
        $booking = Booking::firstOrFail();
        $booking->update(['status' => BookingStatus::Accepted]);
        $booking->load('priceProofs');
        $render = fn (): array => (new BookingResource($booking))->resolve(HttpRequest::create('/'));

        $this->app->instance('request', HttpRequest::create('/'));
        auth()->forgetGuards();
        $this->assertArrayNotHasKey('price_proofs', $render(), 'personne de connecté');

        $this->actingAs(User::factory()->create());
        $this->assertArrayNotHasKey('price_proofs', $render(), 'un autre utilisateur');

        $this->actingAs($this->producerUser);
        $this->assertCount(1, $render()['price_proofs']);
        $this->actingAs($this->faceUser);
        $this->assertCount(1, $render()['price_proofs']);
    }

    public function test_the_face_gets_the_mission_proofs_only_with_a_candidature_that_opens_the_chat(): void
    {
        $missionId = (string) $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions', $this->missionData(['price_proof_links' => ['https://wa.me/22990000000']]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');
        $mission = Mission::where('uuid', $missionId)->firstOrFail();

        // Sans candidature.
        $this->actingAs($this->faceUser)
            ->getJson('/api/v1/face/missions/'.$missionId)
            ->assertOk()
            ->assertJsonMissingPath('data.price_proofs');

        // Candidature en attente : le chat est encore fermé.
        $candidature = Candidature::factory()->create([
            'face_id' => $this->face->id,
            'mission_id' => $mission->id,
            'status' => CandidatureStatus::Pending,
        ]);
        $this->actingAs($this->faceUser)
            ->getJson('/api/v1/face/missions/'.$missionId)
            ->assertOk()
            ->assertJsonMissingPath('data.price_proofs');

        // Acceptée puis confirmée : le chat est ouvert.
        foreach ([CandidatureStatus::Accepted, CandidatureStatus::Confirmed] as $status) {
            $candidature->update(['status' => $status]);
            $this->actingAs($this->faceUser)
                ->getJson('/api/v1/face/missions/'.$missionId)
                ->assertOk()
                ->assertJsonCount(1, 'data.price_proofs');
        }

        // Le Producteur propriétaire les voit toujours.
        $this->actingAs($this->producerUser)
            ->getJson('/api/v1/producer/missions/'.$missionId)
            ->assertOk()
            ->assertJsonCount(1, 'data.price_proofs');
    }

    public function test_a_face_without_ugc_access_gets_no_mission_proof(): void
    {
        $missionId = (string) $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions', $this->missionData(['price_proof_files' => [$this->pdf()]]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');

        $freeFace = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => Face::factory()->create(['is_available' => true])->id,
        ]);

        $this->actingAs($freeFace)
            ->getJson('/api/v1/face/missions/'.$missionId)
            ->assertForbidden()
            ->assertJsonMissingPath('data.price_proofs');
    }

    public function test_a_mission_refuses_a_bad_proof_and_creates_nothing(): void
    {
        $errors = $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions', $this->missionData([
                'price_proof_links' => ['http://boutique.example.com'],
            ]), ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->json('errors');

        $this->assertSame(['Chaque lien doit être une adresse complète qui commence par https://.'], $errors['price_proof_links.0'] ?? null);

        $this->assertSame(0, Mission::count());
        $this->assertSame(0, PriceProof::count());
    }

    public function test_deleting_a_mission_removes_its_proofs(): void
    {
        $missionId = (string) $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions', $this->missionData([
                // Hybride publiée sans candidature : supprimable.
                'price_proof_files' => [$this->pdf()],
            ]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($this->producerUser)
            ->deleteJson('/api/v1/producer/missions/'.$missionId)
            ->assertSuccessful();

        $this->assertSame(0, PriceProof::count());
        $this->assertSame([], Storage::disk('local')->allFiles('ugc/price-proofs'));
    }

    public function test_an_existing_mission_without_proof_still_shows(): void
    {
        $mission = Mission::factory()->published()->create([
            'producer_id' => $this->producerUser->userable_id,
            'type_mission' => 'ugc',
            'type_compensation' => 'hybrid',
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 20000,
            'nombre_videos' => 2,
            'montant_remuneration' => 15000,
            'date_tournage' => null,
            'lieu' => null,
            'duree' => null,
        ]);

        $this->actingAs($this->faceUser)
            ->getJson('/api/v1/face/missions/'.$mission->uuid)
            ->assertOk()
            ->assertJsonPath('data.price_proof_required', false)
            ->assertJsonMissingPath('data.price_proofs');
    }

    // --- Admin ---

    public function test_the_admin_sees_the_proofs_on_the_booking_and_on_the_mission(): void
    {
        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', $this->bookingData(['price_proof_files' => [$this->pdf()]]), ['Accept' => 'application/json'])
            ->assertCreated();
        $missionId = (string) $this->actingAs($this->producerUser)
            ->post('/api/v1/producer/missions', $this->missionData([
                'price_proof_links' => ['https://boutique.example.com/karite'],
            ]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');
        $this->app['auth']->forgetGuards();

        $token = Admin::factory()->create()->createToken('admin-token', ['2fa'])->plainTextToken;

        $bookingProofs = $this->withToken($token)
            ->getJson('/api/v1/admin/bookings/'.Booking::firstOrFail()->uuid)
            ->assertOk()
            ->assertJsonPath('data.price_proof_required', true)
            ->json('data.price_proofs');
        $this->assertSame(['carte-des-prix.pdf'], array_column($bookingProofs, 'name'));
        $this->get((string) $bookingProofs[0]['url'])->assertOk();

        $this->withToken($token)
            ->getJson('/api/v1/admin/missions/'.$missionId)
            ->assertOk()
            ->assertJsonPath('data.price_proofs.0.url', 'https://boutique.example.com/karite');
    }
}
