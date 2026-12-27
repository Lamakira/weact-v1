<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\PlaceClosedReason;
use App\Enums\PrestationLocation;
use App\Models\Candidature;
use App\Models\Notification;
use App\Services\Account\AccountErasure;
use App\Support\PrestationPlaceClosure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Une place prestation close dit pourquoi, à chacun dans ses mots (#330).
 * Période du 24 décembre au 5 janvier, renoncement jusqu'au 29 décembre.
 */
class PrestationPlaceClosureTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const NO_PENALTY = "Aucune sanction ne s'applique à votre compte.";

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-23 10:00:00');
        Mail::fake();
        Queue::fake();
        Storage::fake('public');
        Storage::fake('local');
        $this->setUpDisputeParties();
    }

    /** @return array<string, array{0: PlaceClosedReason}> */
    public static function reasons(): array
    {
        return array_combine(
            array_column(PlaceClosedReason::cases(), 'value'),
            array_map(fn (PlaceClosedReason $reason): array => [$reason], PlaceClosedReason::cases()),
        );
    }

    /** Un motif ajouté ou renommé sans phrase échoue ici, au lieu de tomber sans bruit dans « autre ». */
    #[DataProvider('reasons')]
    public function test_every_reason_has_words_for_both_parties(PlaceClosedReason $reason): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $place->update(['status' => CandidatureStatus::Cancelled, 'place_closed_reason' => $reason->value, 'place_closed_at' => now()]);
        $place = $place->fresh();

        $producer = PrestationPlaceClosure::for($place);
        $face = PrestationPlaceClosure::forFace($place);

        $this->assertNotEmpty($producer['text'] ?? null);
        $this->assertNotEmpty($face['title'] ?? null);
        $this->assertNotEmpty($face['text'] ?? null);
        $this->assertStringNotContainsString($reason->value, json_encode([$producer['text'], $face], JSON_THROW_ON_ERROR));
    }

    /** Ce que la Face lit sur sa page et dans « Mes candidatures » : la même phrase, sans raison brute. */
    private function assertFaceReads(Candidature $place, string $title, string $text): void
    {
        $page = $this->actingAs($this->faceUser)->getJson("/api/v1/face/missions/{$place->mission->uuid}")->assertOk();
        $list = $this->actingAs($this->faceUser)->getJson('/api/v1/face/candidatures')->assertOk();

        $this->assertSame(['title' => $title, 'text' => $text], $page->json('candidature.place_closed'));
        $this->assertSame(['title' => $title, 'text' => $text], $list->json('data.0.place_closed'));
        $reason = $place->fresh()->place_closed_reason;
        $this->assertNotNull($reason);
        $notifications = $this->actingAs($this->faceUser)->getJson('/api/v1/me/notifications')->assertOk();
        foreach ([$page, $list, $notifications] as $response) {
            $this->assertStringNotContainsString($reason, (string) $response->getContent());
        }
        // Le Producteur non plus : la raison brute lui dirait un compte supprimé.
        foreach (Notification::query()->get() as $notice) {
            $this->assertStringNotContainsString($reason, json_encode($notice->data, JSON_THROW_ON_ERROR));
        }
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_a_renounced_place(string $form): void
    {
        $place = $this->makePrestationPlace($form, $this->producer, $this->face);
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/candidatures/{$place->uuid}/renounce")->assertOk();

        $this->assertFaceReads($place, 'Vous avez renoncé à votre place', 'Votre place est fermée depuis le 23 décembre. '.self::NO_PENALTY);
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_a_place_freed_by_the_producer(string $form): void
    {
        $place = $this->makePrestationPlace($form, $this->producer, $this->face);
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/release")->assertOk();

        $this->assertFaceReads($place, 'Le Producteur a libéré votre place', 'Votre place est fermée depuis le 23 décembre. '.self::NO_PENALTY);
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_a_place_without_a_visit(string $form): void
    {
        $place = $this->makePrestationPlace($form, $this->producer, $this->face);
        $this->travelTo('2027-01-07 23:00:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();

        $this->assertFaceReads($place, 'Votre place est fermée', "Vous n'avez pas confirmé de passage chez Nala Cosmétiques avant le 5 janvier, fin de la période de validité.");
    }

    public function test_a_place_without_a_visit_at_home(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face, mission: [
            'prestation_location' => PrestationLocation::AtFaceHome, 'prestation_address' => null,
        ]);
        $this->travelTo('2027-01-07 23:00:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();

        $this->assertFaceReads($place, 'Votre place est fermée', "Vous n'avez pas confirmé le passage de Nala Cosmétiques avant le 5 janvier, fin de la période de validité.");
    }

    public function test_a_place_whose_producer_left(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        app(AccountErasure::class)->erase($this->producerUser->fresh(), function (): void {});

        $this->assertFaceReads($place, 'Votre place est fermée', 'Le Producteur a supprimé son compte. '.self::NO_PENALTY);
    }

    /** Vivante, retirée avant d'être retenue, ou produit : pas de clé. */
    public function test_nothing_is_said_of_another_candidature(): void
    {
        $alive = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $this->assertArrayNotHasKey('place_closed', $this->actingAs($this->faceUser)->getJson("/api/v1/face/missions/{$alive->mission->uuid}")->assertOk()->json('candidature'));

        $alive->update(['status' => CandidatureStatus::Cancelled]);
        $this->assertArrayNotHasKey('place_closed', $this->actingAs($this->faceUser)->getJson("/api/v1/face/missions/{$alive->mission->uuid}")->assertOk()->json('candidature'));

        $product = $this->makeReceivedDeal('product_mission');
        $product->update(['status' => CandidatureStatus::Cancelled, 'place_closed_reason' => PlaceClosedReason::ProducerReleased->value, 'place_closed_at' => now()]);
        $this->assertArrayNotHasKey('place_closed', $this->actingAs($this->faceUser)->getJson("/api/v1/face/missions/{$product->mission->uuid}")->assertOk()->json('candidature'));
    }
}
