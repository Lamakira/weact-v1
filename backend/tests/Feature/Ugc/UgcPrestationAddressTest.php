<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\PrestationLocation;
use App\Enums\PriceProofKind;
use App\Http\Resources\MissionResource;
use App\Http\Resources\PublicMissionResource;
use App\Jobs\GenerateImageContractPdf;
use App\Mail\CandidatureAcceptedMail;
use App\Mail\UgcDealAcceptedMail;
use App\Models\Admin;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\ImageContract;
use App\Models\Mission;
use App\Models\MissionPaymentCandidature;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ImageContract\Concerns\BuildsImageContracts;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Qui lit l'adresse exacte d'une mission prestation (#335) : la Face dont la place est confirmée, et elle
 * seule parmi les Faces. Une Face retenue lit la ville et le quartier ; une place close ne la donne plus.
 *
 * Temps figé au 22 décembre 2026, 10:00 UTC, avant la période (24 décembre au 5 janvier).
 */
class UgcPrestationAddressTest extends TestCase
{
    use BuildsImageContracts;
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const ADDRESS = 'Villa Bougainvillier, portail 4471';

    private const AREA = 'Haie Vive, Cotonou';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 10:00:00');
        Storage::fake('public');
        Storage::fake('local');
        Queue::fake();
        Mail::fake();
        $this->setUpDisputeParties();
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);
    }

    private function place(string $form, CandidatureStatus $status): Candidature
    {
        $candidature = Candidature::create([
            'face_id' => $this->face->id,
            'mission_id' => $this->makePrestationMission($form, $this->producer, ['prestation_address' => self::ADDRESS])->id,
            'status' => $status,
            'accepted_at' => $status === CandidatureStatus::Pending ? null : now(),
        ]);
        $candidature->conversation()->create();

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

    private function reconfirm(Candidature $place, array $body = []): TestResponse
    {
        return $this->actingAs($this->faceUser)->postJson("/api/v1/face/candidatures/{$place->uuid}/reconfirm", $body);
    }

    private function page(Candidature $place): TestResponse
    {
        return $this->actingAs($this->faceUser)->getJson("/api/v1/face/missions/{$place->mission->uuid}")->assertOk();
    }

    /**
     * Toutes les réponses où une Face lit la mission, sans sa page et sa liste de candidatures.
     *
     * @return array<string, string>
     */
    private function otherFaceUrls(Candidature $place): array
    {
        return [
            'découverte' => '/api/v1/face/ugc/missions',
            'conversations' => '/api/v1/face/conversations',
            'conversation' => "/api/v1/face/conversations/{$place->conversation->uuid}",
            'agenda' => '/api/v1/face/agenda?from=2026-12-22&to=2027-01-10',
            'à faire' => '/api/v1/face/dashboard/todo',
        ];
    }

    private function assertHidden(string $body, string $where): void
    {
        $this->assertStringNotContainsString('Bougainvillier', $body, $where);
        $this->assertStringNotContainsString('portail 4471', $body, $where);
    }

    // ===================================================================
    // Avant la confirmation : la ville et le quartier
    // ===================================================================

    #[DataProvider('prestationPlaceForms')]
    public function test_a_retained_face_reads_the_area_and_never_the_address(string $form): void
    {
        $place = $this->place($form, CandidatureStatus::Accepted);

        $page = $this->page($place)->assertJsonPath('data.lieu', self::AREA)->assertJsonPath('candidature.status', 'accepted');
        $this->assertHidden((string) $page->getContent(), 'fiche');
        $page->assertJsonMissingPath('candidature.prestation_address')->assertJsonMissingPath('data.prestation_address');

        $list = $this->getJson('/api/v1/face/candidatures')->assertOk()->assertJsonPath('data.0.mission.lieu', self::AREA);
        $this->assertHidden((string) $list->getContent(), 'candidatures');

        foreach ($this->otherFaceUrls($place) as $where => $url) {
            $this->assertHidden((string) $this->getJson($url)->assertOk()->getContent(), $where);
        }
        // La conversation est déjà ouverte : elle ne montre que le lieu public.
        $this->getJson("/api/v1/face/conversations/{$place->conversation->uuid}")->assertJsonPath('data.context.lieu', self::AREA);
    }

    // ===================================================================
    // Place confirmée : l'adresse, sur sa page et dans sa liste
    // ===================================================================

    #[DataProvider('prestationPlaceForms')]
    public function test_a_confirmed_face_reads_the_address(string $form): void
    {
        $place = $this->place($form, CandidatureStatus::Accepted);

        $this->reconfirm($place)->assertOk()->assertJsonPath('data.prestation_address', self::ADDRESS);
        $this->page($place)->assertJsonPath('candidature.prestation_address', self::ADDRESS);
        $this->getJson('/api/v1/face/candidatures')->assertOk()->assertJsonPath('data.0.prestation_address', self::ADDRESS);
    }

    public function test_the_address_stays_readable_once_the_deal_is_finished(): void
    {
        $place = $this->makeVisitedPrestationPlace('prestation_only', $this->producer, $this->face, mission: ['prestation_address' => self::ADDRESS]);
        $place->update(['status' => CandidatureStatus::Completed]);

        $this->page($place)->assertJsonPath('candidature.prestation_address', self::ADDRESS);
    }

    public function test_at_home_there_is_no_address_to_give(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face, mission: [
            'prestation_location' => PrestationLocation::AtFaceHome, 'prestation_address' => null,
        ]);

        $this->page($place)->assertJsonPath('candidature.prestation_address', null);
    }

    public function test_a_product_place_has_no_address(): void
    {
        $this->page($this->makeUgcMissionDeal(paid: true))->assertJsonMissingPath('candidature.prestation_address');
    }

    public function test_another_face_of_the_same_mission_never_reads_it(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face, mission: ['prestation_address' => self::ADDRESS]);
        $other = Face::factory()->create();
        $otherUser = User::factory()->create(['userable_type' => Face::class, 'userable_id' => $other->id]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $other->id]);
        Candidature::create(['face_id' => $other->id, 'mission_id' => $place->mission_id, 'status' => CandidatureStatus::Accepted, 'accepted_at' => now()]);

        foreach (["/api/v1/face/missions/{$place->mission->uuid}", '/api/v1/face/ugc/missions', '/api/v1/face/candidatures'] as $url) {
            $this->assertHidden((string) $this->actingAs($otherUser)->getJson($url)->assertOk()->getContent(), $url);
        }
    }

    // ===================================================================
    // Place close : plus d'adresse
    // ===================================================================

    /** @return array<string, array{CandidatureStatus}> */
    public static function closedStatuses(): array
    {
        return [
            'annulée' => [CandidatureStatus::Cancelled],
            'expirée' => [CandidatureStatus::Expired],
            'refusée' => [CandidatureStatus::Rejected],
        ];
    }

    #[DataProvider('closedStatuses')]
    public function test_a_closed_place_no_longer_gives_the_address(CandidatureStatus $status): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face, mission: ['prestation_address' => self::ADDRESS]);
        $place->conversation()->create();
        $place->update(['status' => $status]);

        $this->assertHidden((string) $this->page($place)->getContent(), 'fiche');
        $this->assertHidden((string) $this->getJson('/api/v1/face/candidatures')->assertOk()->getContent(), 'candidatures');
        foreach ($this->otherFaceUrls($place) as $where => $url) {
            $this->assertHidden((string) $this->getJson($url)->getContent(), $where);
        }
    }

    // ===================================================================
    // Jamais ailleurs, même une fois la place confirmée
    // ===================================================================

    public function test_a_confirmed_place_puts_the_address_nowhere_else(): void
    {
        $place = $this->place('paid_prestation', CandidatureStatus::Accepted);
        $this->reconfirm($place)->assertOk();

        foreach ($this->otherFaceUrls($place) as $where => $url) {
            $this->assertHidden((string) $this->getJson($url)->assertOk()->getContent(), $where);
        }

        // Page publique, gardée en cache pour tout le monde : même lue avec la session de la Face confirmée.
        $mission = $place->mission->fresh();
        $this->getJson("/api/v1/public/missions/{$mission->slug}")->assertNotFound();
        $request = request()->setUserResolver(fn () => $this->faceUser);
        $this->assertHidden((string) json_encode((new PublicMissionResource($mission))->resolve($request)), 'PublicMissionResource');
        $this->assertHidden((string) json_encode((new MissionResource($mission))->resolve($request)), 'MissionResource');

        // Notifications et e-mails des deux parties.
        $this->assertDatabaseHas('notifications', ['type' => 'ugc_deal_accepted']);
        $this->assertHidden((string) json_encode(DB::table('notifications')->get()), 'notifications');
        Mail::assertQueued(UgcDealAcceptedMail::class, function (UgcDealAcceptedMail $mail): bool {
            $this->assertHidden($mail->render(), 'e-mail au Producteur');

            return true;
        });
    }

    public function test_the_announcement_to_the_retained_face_carries_no_address(): void
    {
        $place = $this->place('prestation_only', CandidatureStatus::Pending);

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/accept")->assertOk();

        $this->assertDatabaseHas('notifications', ['user_id' => $this->faceUser->id, 'type' => 'candidature_accepted']);
        $this->assertHidden((string) json_encode(DB::table('notifications')->get()), 'notifications');
        Mail::assertQueued(CandidatureAcceptedMail::class, function (CandidatureAcceptedMail $mail): bool {
            $this->assertHidden($mail->render(), 'e-mail à la Face');

            return true;
        });
    }

    public function test_the_signed_image_contract_names_the_area_and_never_the_address(): void
    {
        config(['image_contracts.enabled' => true]);
        $this->face->update(['date_naissance' => '1996-05-10']);
        $place = $this->place('prestation_only', CandidatureStatus::Accepted);
        $this->makeTerms($place->mission);
        $this->makeChallenge($this->faceUser, $this->candidatePurpose($place), '123456');

        // La Face lit les conditions avant de signer.
        $this->assertHidden((string) $this->page($place)->getContent(), 'conditions');

        $this->reconfirm($place, ['signature' => ['name' => 'Aïcha Dossou', 'code' => '123456']])->assertOk();

        $contract = ImageContract::query()->firstOrFail();
        $this->assertSame(self::AREA, $contract->snapshot['projet']['lieu']);
        $this->assertHidden((string) json_encode($contract->toArray()), 'contrat');
        $html = view('contracts.image-authorization', (new GenerateImageContractPdf($contract->id))->viewData($contract))->render();
        $this->assertStringContainsString('Soin visage', $html);
        $this->assertHidden($html, 'PDF');
    }

    // ===================================================================
    // Le Producteur de la mission et l'admin : toujours
    // ===================================================================

    public function test_its_producer_and_the_admin_always_read_it(): void
    {
        $mission = $this->place('prestation_only', CandidatureStatus::Pending)->mission;

        $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$mission->uuid}")->assertOk()
            ->assertJsonPath('data.prestation_address', self::ADDRESS);
        $request = request()->setUserResolver(fn () => Admin::factory()->create());
        $this->assertSame(self::ADDRESS, (new MissionResource($mission->fresh()))->resolve($request)['prestation_address']);
    }

    // ===================================================================
    // Preuve de prix : dès que la conversation est ouverte
    // ===================================================================

    public function test_the_price_proof_is_seen_once_the_conversation_is_open(): void
    {
        $place = $this->place('prestation_only', CandidatureStatus::Pending);
        $this->addPriceProof($place->mission);

        $this->page($place)->assertJsonMissingPath('data.price_proofs');

        $place->update(['status' => CandidatureStatus::Accepted, 'accepted_at' => now()]);
        $this->page($place)->assertJsonCount(1, 'data.price_proofs');

        $this->reconfirm($place)->assertOk();
        $this->page($place)->assertJsonCount(1, 'data.price_proofs');
    }

    private function addPriceProof(Mission $mission): void
    {
        $mission->priceProofs()->create(['kind' => PriceProofKind::Link, 'url' => 'https://spa-lumiere.example/tarifs']);
    }
}
