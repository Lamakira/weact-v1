<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Mission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * « À faire » et compteurs d'une mission prestation, des deux côtés (#341, maquette F6).
 *
 * Période du 24 décembre 2026 au 5 janvier 2027, heure du Bénin (UTC+1).
 */
class UgcPrestationPlaceTodoTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const TITLE = 'Appel UGC : soin visage éclat';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-24 10:00:00');
        Mail::fake();
        Queue::fake();
        $this->setUpDisputeParties();
    }

    /** @return array<string, mixed>|null */
    private function entry(User $user, string $type): ?array
    {
        $side = $user->is($this->producerUser) ? 'producer' : 'face';

        return collect($this->actingAs($user)->getJson("/api/v1/{$side}/dashboard/todo")->assertOk()->json('data'))
            ->firstWhere('type', $type);
    }

    private function badge(User $user, string $key): int
    {
        return (int) $this->actingAs($user)->getJson('/api/v1/me/action-counts')->assertOk()->json("data.{$key}");
    }

    private function toProcess(): int
    {
        return count($this->actingAs($this->faceUser)->getJson('/api/v1/face/candidatures?status=to_process')->assertOk()->json('data'));
    }

    private function otherFace(string $firstName): Face
    {
        $face = Face::factory()->create(['prenom' => $firstName, 'nom' => 'Agbo']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id, 'balance' => 0]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $face->id, 'expires_at' => '2027-12-22 10:00:00']);

        return $face;
    }

    private function inReview(Candidature $place, DeliverableKind $kind = DeliverableKind::Unboxing): void
    {
        $place->shipment()->sole()->update(['tunnel_status' => $kind === DeliverableKind::Unboxing
            ? UgcTunnelStatus::UnboxingInReview
            : UgcTunnelStatus::AvisInReview]);
        $place->deliverables()->create([
            'kind' => $kind,
            'validation_status' => DeliverableValidationStatus::InReview,
            'video_path' => 'ugc/deliverables/video.mp4',
            'chrono_started_at' => '2026-12-26 09:20:00',
            'deadline_at' => '2026-12-29 09:20:00',
            'submitted_at' => '2026-12-28 09:00:00',
        ]);
    }

    // ---------------------------------------------------------------- Face

    /** Acceptée le 24 décembre à 08:40 UTC : 48 h après, le 26 à 09:40 au Bénin. */
    public function test_the_face_confirms_a_place_not_a_participation(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        Candidature::create(['face_id' => $this->face->id, 'mission_id' => $mission->id, 'status' => CandidatureStatus::Accepted, 'accepted_at' => '2026-12-24 08:40:00']);

        $this->assertSame([
            'type' => 'ugc_reconfirm',
            'title' => 'Confirmer votre place',
            'meta' => self::TITLE.' · Nala Cosmétiques',
            'urgent_meta' => 'Avant le 26 décembre à 09:40',
            'action_label' => 'Confirmer',
            'url' => "/face/missions/{$mission->uuid}",
        ], $this->entry($this->faceUser, 'ugc_reconfirm'));
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_the_visit_to_confirm_is_a_thing_to_do_from_the_first_to_the_last_day(string $form): void
    {
        $this->travelTo('2026-12-23 22:59:59'); // veille du premier jour, au Bénin
        $place = $this->makePrestationPlace($form, $this->producer, $this->face);
        $this->assertNull($this->entry($this->faceUser, 'ugc_visit'));
        $this->assertSame([0, 0], [$this->badge($this->faceUser, 'candidatures'), $this->toProcess()]);

        $this->travelTo('2026-12-23 23:00:00'); // premier jour
        $this->assertSame([
            'type' => 'ugc_visit',
            'title' => 'Confirmer mon passage',
            'meta' => self::TITLE.' · Nala Cosmétiques · Avant le 5 janvier',
            'urgent_meta' => null,
            'action_label' => 'Confirmer',
            'url' => "/face/missions/{$place->mission->uuid}",
        ], $this->entry($this->faceUser, 'ugc_visit'));
        $this->assertSame([1, 1], [$this->badge($this->faceUser, 'candidatures'), $this->toProcess()]);

        $this->travelTo('2027-01-05 22:59:59'); // dernière seconde du dernier jour
        $this->assertSame('Avant le 5 janvier', $this->entry($this->faceUser, 'ugc_visit')['urgent_meta'] ?? null);

        $this->travelTo('2027-01-05 23:00:00'); // la confirmation est refusée : plus rien à proposer
        $this->assertNull($this->entry($this->faceUser, 'ugc_visit'));
        $this->assertSame([0, 0], [$this->badge($this->faceUser, 'candidatures'), $this->toProcess()]);
    }

    public function test_an_open_dispute_stops_the_visit_to_confirm(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $this->makeDispute($place, UgcDisputeType::PrestationNotProvided);

        $this->assertNull($this->entry($this->faceUser, 'ugc_visit'));
        $this->assertSame([0, 0], [$this->badge($this->faceUser, 'candidatures'), $this->toProcess()]);
    }

    /** Passage le 26 décembre à 10:20 au Bénin : 3 jours pour la vidéo sur place. */
    public function test_the_face_delivers_the_on_site_video_before_a_date(): void
    {
        $this->travelTo('2026-12-26 10:00:00');
        $place = $this->makeVisitedPrestationPlace('prestation_only', $this->producer, $this->face);

        $entry = $this->entry($this->faceUser, 'ugc_deliverable');

        $this->assertSame([
            'type' => 'ugc_deliverable',
            'title' => 'Livrer la vidéo sur place',
            'meta' => self::TITLE.' · Nala Cosmétiques · Avant le 29 décembre à 10:20',
            'urgent_meta' => null,
            'action_label' => 'Livrer',
            'url' => "/face/missions/{$place->mission->uuid}",
        ], $entry);
        $this->assertNull($this->entry($this->faceUser, 'ugc_visit'));

        $this->travelTo('2026-12-29 09:20:01');
        $this->assertSame('échéance dépassée', $this->entry($this->faceUser, 'ugc_deliverable')['urgent_meta'] ?? null);
    }

    /** Sur place validée le 28 décembre à 10:00 au Bénin : 7 jours pour l'Avis. */
    public function test_the_face_then_delivers_the_avis_video(): void
    {
        $this->travelTo('2026-12-28 12:00:00');
        $place = $this->makeVisitedPrestationPlace('prestation_only', $this->producer, $this->face, ['tunnel_status' => UgcTunnelStatus::AvisPending]);
        $place->deliverables()->create([
            'kind' => DeliverableKind::Unboxing, 'validation_status' => DeliverableValidationStatus::Validated,
            'video_path' => 'v.mp4', 'chrono_started_at' => '2026-12-26 09:20:00', 'deadline_at' => '2026-12-29 09:20:00',
            'submitted_at' => '2026-12-27 09:00:00', 'validated_at' => '2026-12-28 09:00:00',
        ]);

        $entry = $this->entry($this->faceUser, 'ugc_deliverable');

        $this->assertSame('Livrer la vidéo Avis', $entry['title'] ?? null);
        $this->assertSame(self::TITLE.' · Nala Cosmétiques · Avant le 4 janvier à 10:00', $entry['meta'] ?? null);
    }

    // ---------------------------------------------------------------- Producteur

    /** Clôture le 29 décembre, puis 72 h pour répondre : le dernier jour est le 1er janvier. */
    public function test_the_producer_answers_the_candidatures_before_a_date(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        foreach (['Inès', 'Fatou'] as $name) {
            Candidature::create(['face_id' => $this->otherFace($name)->id, 'mission_id' => $mission->id, 'status' => CandidatureStatus::Pending]);
        }

        $this->assertSame([
            'type' => 'candidatures_to_process',
            'title' => 'Répondre à 2 candidatures',
            'meta' => self::TITLE.' · Avant le 1er janvier',
            'urgent_meta' => null,
            'action_label' => 'Répondre',
            'url' => "/producer/missions/{$mission->uuid}?tab=candidatures",
        ], $this->entry($this->producerUser, 'candidatures_to_process'));

        Candidature::query()->latest('id')->first()?->delete();
        $this->assertSame('Répondre à 1 candidature', $this->entry($this->producerUser, 'candidatures_to_process')['title'] ?? null);
    }

    public function test_the_producer_validates_a_named_video_received_on_a_day(): void
    {
        $this->travelTo('2026-12-28 10:00:00');
        $place = $this->makeVisitedPrestationPlace('prestation_only', $this->producer, $this->face);
        $this->inReview($place);

        $this->assertSame([
            'type' => 'ugc_deliverable_review',
            'title' => "Valider la vidéo sur place d'Aïcha Dossou",
            'meta' => self::TITLE.' · Reçue le 28 décembre',
            'urgent_meta' => 'reste 47 h',
            'action_label' => 'Valider',
            'url' => "/producer/missions/{$place->mission->uuid}?tab=livrables",
        ], $this->entry($this->producerUser, 'ugc_deliverable_review'));

        $other = $this->addPrestationPlace($place->mission, $this->otherFace('Inès'), ['recu_le' => '2026-12-27 09:20:00']);
        $this->inReview($other, DeliverableKind::Avis);

        $entry = $this->entry($this->producerUser, 'ugc_deliverable_review');
        $this->assertSame('Valider 2 vidéos', $entry['title'] ?? null);
        $this->assertSame(self::TITLE, $entry['meta'] ?? null);
    }

    // ---------------------------------------------------------------- Rien à faire

    /** Rien n'est expédié, et une place close, renoncée ou sans passage, ne demande plus rien à personne. */
    public function test_a_waiting_or_closed_place_asks_nothing_more(): void
    {
        $this->travelTo('2026-12-23 10:00:00');
        $mission = $this->makePrestationMission('paid_prestation', $this->producer);
        $renounced = $this->addPrestationPlace($mission, $this->otherFace('Inès'));
        $this->addPrestationPlace($mission, $this->face);
        $types = fn (User $user, string $side): array => collect($this->actingAs($user)->getJson("/api/v1/{$side}/dashboard/todo")->json('data'))
            ->pluck('type')->filter(fn (string $type): bool => str_starts_with($type, 'ugc_') || $type === 'candidatures_to_process')->values()->all();

        $this->assertSame([], $types($this->producerUser, 'producer'));
        $this->assertSame([0, 0], [$this->badge($this->producerUser, 'missions'), $this->badge($this->producerUser, 'livrables')]);

        $this->actingAs($renounced->face->user)->postJson("/api/v1/face/candidatures/{$renounced->uuid}/renounce")->assertOk();
        $this->travelTo('2027-01-07 23:00:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();

        $this->assertSame([], $types($this->producerUser, 'producer'));
        $this->assertSame([], $types($this->faceUser, 'face'));
        $this->assertSame([], $types($renounced->face->user, 'face'));
        $this->assertSame([0, 0], [$this->badge($this->faceUser, 'candidatures'), $this->badge($this->faceUser, 'livrables')]);
    }

    /** Une période n'est pas un rendez-vous : elle ne remplit pas l'agenda et ne bloque aucun jour. */
    #[DataProvider('prestationPlaceForms')]
    public function test_a_place_takes_no_day_in_the_agenda(string $form): void
    {
        $this->makePrestationPlace($form, $this->producer, $this->face);
        $range = 'from=2026-12-24&to=2027-01-05';

        $agenda = $this->actingAs($this->faceUser)->getJson("/api/v1/face/agenda?{$range}")->assertOk()
            ->assertJsonCount(0, 'data.events')
            ->assertJsonPath('data.unavailable_days', []);
        $availability = $this->actingAs($this->producerUser)->getJson("/api/v1/producer/candidates/{$this->face->uuid}/availability?{$range}")->assertOk()
            ->assertJsonPath('data.unavailable_days', []);

        foreach ([$agenda, $availability] as $response) {
            $this->assertStringNotContainsString('Rue 12.104', (string) $response->getContent());
            $this->assertStringNotContainsString(self::TITLE, (string) $response->getContent());
        }
    }

    /** Trois places de plus de chaque sorte n'ajoutent aucune requête, et l'adresse exacte n'y est jamais. */
    #[DataProvider('prestationPlaceForms')]
    public function test_more_places_cost_no_more_queries_and_hide_the_address(string $form): void
    {
        $this->travelTo('2026-12-28 10:00:00');
        $add = function () use ($form): void {
            $this->makePrestationPlace($form, $this->producer, $this->face); // à passer
            $this->makeVisitedPrestationPlace($form, $this->producer, $this->face); // vidéo à livrer
            $mission = $this->makePrestationMission($form, $this->producer);
            $this->inReview($this->addPrestationPlace($mission, $this->otherFace('Inès'), ['recu_le' => '2026-12-26 09:20:00']));
            Candidature::create(['face_id' => $this->face->id, 'mission_id' => $mission->id, 'status' => CandidatureStatus::Pending]);
        };
        $read = function (User $user, string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $body = (string) $this->actingAs($user)->getJson($url)->assertOk()->getContent();
            DB::disableQueryLog();
            $this->assertStringNotContainsString('Rue 12.104', $body, $url);

            return count(DB::getQueryLog());
        };
        $urls = [[$this->faceUser, '/api/v1/face/dashboard/todo'], [$this->producerUser, '/api/v1/producer/dashboard/todo'], [$this->faceUser, '/api/v1/me/action-counts']];

        $add();
        foreach ($urls as [$user, $url]) {
            $read($user, $url);
        }
        $before = array_map(fn (array $u): int => $read(...$u), $urls);
        $add();
        $add();

        $this->assertSame($before, array_map(fn (array $u): int => $read(...$u), $urls));
    }
}
