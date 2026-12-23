<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Models\Admin;
use App\Models\Candidature;
use App\Models\Mission;
use App\Models\UgcDispute;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\PlatformRevenueService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\Support\SendsConcurrentRequests;
use Tests\TestCase;

/**
 * Un litige de place prestation (#340) et une autre action sur la même place, au même moment, sur deux
 * connexions MySQL. Ordre des verrous : envoi, litige, candidature, mission, séquestre. L'autre requête part
 * d'un autre processus, à l'heure réelle.
 */
class UgcPrestationPlaceDisputeRaceTest extends TestCase
{
    use BuildsPrestationPlaces, BuildsUgcDisputes, DatabaseTruncation, DecidesUgcDisputes, SendsConcurrentRequests;

    private ?Process $second = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Vider aussi en sortie : les tests RefreshDatabase qui suivent supposent une base vide.
        // L'autre processus est arrêté d'abord : il ne doit plus rien écrire ensuite.
        $this->beforeApplicationDestroyed(function (): void {
            $this->second?->stop(0);
            DB::disconnect('mysql_race');
            $this->truncateTablesForAllConnections();
        });
        config(['database.connections.mysql_race' => config('database.connections.mysql')]);

        Storage::fake('local');
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
    }

    // ---------------------------------------------------------------- Signalement contre libération et renoncement

    public function test_a_release_that_arrives_during_a_report_is_refused(): void
    {
        $place = $this->placeBeforeItsPeriod();
        $this->sendOnceLocked('candidatures', "/api/v1/producer/candidatures/{$place->uuid}/release", $this->producerUser);

        $this->reportNotProvided($place)->assertCreated();

        $this->otherResponse()->assertStatus(400)->assertJsonPath('error.code', 'INVALID_STATUS');
        $this->assertStillOpen($place);
    }

    public function test_a_renouncement_that_arrives_during_a_report_is_refused(): void
    {
        $place = $this->placeBeforeItsPeriod();
        $this->sendOnceLocked('shipments', "/api/v1/face/candidatures/{$place->uuid}/renounce", $this->faceUser);

        $this->reportNotProvided($place)->assertCreated();

        $this->otherResponse()->assertUnprocessable()->assertJsonPath('error.code', 'INVALID_STATUS');
        $this->assertStillOpen($place);
    }

    /** La libération passe la première : il n'y a plus rien à signaler. */
    public function test_a_report_that_arrives_during_a_release_is_refused(): void
    {
        $place = $this->placeBeforeItsPeriod();
        $this->sendOnceLocked('candidatures', $this->notProvidedUri($place), $this->faceUser, $this->notProvidedData());

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/release")->assertOk();

        $this->otherResponse()->assertUnprocessable()->assertJsonPath('error.blocked_reason', 'deal_ended');
        $this->assertDatabaseCount('ugc_disputes', 0);
        $this->assertMoney([36000], revenue: 8000);
    }

    // ---------------------------------------------------------------- Signalement contre passage et paiement

    public function test_a_report_that_arrives_during_a_visit_is_refused(): void
    {
        $place = $this->placeDuringItsPeriod(UgcTunnelStatus::AwaitingVisit);
        $this->sendOnceLocked('shipments', $this->notProvidedUri($place), $this->faceUser, $this->notProvidedData());

        $this->actingAs($this->faceUser)->post("/api/v1/face/shipments/{$place->shipment->uuid}/confirm-visit", [
            'visit_photos' => [UploadedFile::fake()->image('cabine.jpg', 800, 600)],
        ], ['Accept' => 'application/json'])->assertOk();

        $this->otherResponse()->assertUnprocessable()->assertJsonPath('error.blocked_reason', 'visit_confirmed');
        $this->assertDatabaseCount('ugc_disputes', 0);
    }

    /** L'avis se valide pendant le signalement : la Face n'est pas payée, la décision rend tout au Producteur. */
    public function test_the_face_is_not_paid_while_a_false_visit_is_being_reported(): void
    {
        $place = $this->placeDuringItsPeriod(UgcTunnelStatus::AvisInReview);
        $this->sendOnceLocked('shipments', $this->validateAvisUri($place), $this->producerUser);

        $this->reportFalseVisit($place)->assertCreated();

        $this->otherResponse()->assertUnprocessable();
        $this->assertMoney([], revenue: 8000);
        $this->resolve(UgcDispute::query()->sole(), 44000)->assertOk();
        $this->assertMoney([44000], revenue: 0);
        $this->assertBalances(producer: 44000, face: 0);
    }

    /** La Face est payée la première : la fausse confirmation est refusée, rien n'est repris. */
    public function test_a_false_visit_that_arrives_while_the_face_is_paid_is_refused(): void
    {
        $place = $this->placeDuringItsPeriod(UgcTunnelStatus::AvisInReview);
        $this->sendOnceLocked('shipments', "/api/v1/producer/candidatures/{$place->uuid}/disputes/false-visit", $this->producerUser, [
            'reason' => 'face_did_not_come', 'message' => 'Aucun rendez-vous à son nom.',
        ]);

        $this->actingAs($this->producerUser)->postJson($this->validateAvisUri($place))->assertOk();

        $this->otherResponse()->assertUnprocessable()->assertJsonPath('error.blocked_reason', 'deal_ended');
        $this->assertDatabaseCount('ugc_disputes', 0);
        $this->assertMoney([36000], revenue: 8000);
        $this->assertBalances(producer: 0, face: 36000);
    }

    // ---------------------------------------------------------------- Décision

    public function test_two_simultaneous_decisions_credit_the_producer_once(): void
    {
        [$place, $dispute] = $this->reportedFalseVisit();
        $this->sendOnceLocked('shipments', "/api/v1/admin/ugc/disputes/{$dispute->uuid}/resolve", $this->admin, [
            'outcome' => 'favor_producer', 'notes' => 'Aucune trace de passage.', 'expected_refund' => 44000,
        ]);

        $this->resolve($dispute, 44000)->assertOk();

        $this->otherResponse()->assertConflict();
        $this->assertMoney([44000], revenue: 0);
        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
    }

    public function test_a_withdrawal_that_arrives_during_the_decision_changes_nothing(): void
    {
        [, $dispute] = $this->reportedFalseVisit();
        $this->sendOnceLocked('shipments', "/api/v1/producer/disputes/{$dispute->uuid}/withdraw", $this->producerUser);

        $this->resolve($dispute, 44000)->assertOk();

        $this->otherResponse();
        $this->assertSame('resolved', $dispute->fresh()->status->value);
        $this->assertMoney([44000], revenue: 0);
    }

    // ================================================================
    // Aides
    // ================================================================

    /** Période dans 3 jours : la Face peut encore renoncer, et le Producteur libérer. */
    private function placeBeforeItsPeriod(): Candidature
    {
        return $this->makePrestationPlace('paid_prestation', $this->producer, $this->face, mission: $this->period(3, 23, limit: 5));
    }

    private function placeDuringItsPeriod(UgcTunnelStatus $step): Candidature
    {
        $place = $this->makePrestationPlace('paid_prestation', $this->producer, $this->face, [
            'tunnel_status' => $step,
            'recu_le' => $step === UgcTunnelStatus::AwaitingVisit ? null : now()->subHours(10),
        ], $this->period(-2, 10, limit: 3));

        if ($step === UgcTunnelStatus::AvisInReview) {
            foreach ([DeliverableKind::Unboxing, DeliverableKind::Avis] as $kind) {
                $place->deliverables()->create([
                    'kind' => $kind,
                    'validation_status' => $kind === DeliverableKind::Unboxing ? DeliverableValidationStatus::Validated : DeliverableValidationStatus::InReview,
                    'chrono_started_at' => now()->subHours(10),
                    'deadline_at' => now()->addDays(3),
                    'submitted_at' => now()->subHours(5),
                    'validated_at' => $kind === DeliverableKind::Unboxing ? now()->subHours(4) : null,
                    'video_path' => "ugc/deliverables/{$kind->value}/test.mp4",
                    'duree_seconds' => 42,
                ]);
            }
        }

        return $place->refresh();
    }

    /** @return array<string, string> Colonnes de la mission, en jours comptés d'aujourd'hui au Bénin. */
    private function period(int $from, int $to, int $limit): array
    {
        $today = Carbon::parse(Mission::businessToday());

        return [
            'date_limite_candidature' => $today->copy()->addDays($limit)->toDateString(),
            'validity_starts_on' => $today->copy()->addDays($from)->toDateString(),
            'validity_ends_on' => $today->copy()->addDays($to)->toDateString(),
        ];
    }

    /** @return array{0: Candidature, 1: UgcDispute} */
    private function reportedFalseVisit(): array
    {
        $place = $this->placeDuringItsPeriod(UgcTunnelStatus::Received);

        return [$place, $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation)];
    }

    private function notProvidedUri(Candidature $place): string
    {
        return "/api/v1/face/candidatures/{$place->uuid}/disputes/not-provided";
    }

    /** @return array<string, string> */
    private function notProvidedData(): array
    {
        return ['reason' => 'producer_unreachable', 'message' => 'Trois créneaux proposés, sans réponse.'];
    }

    private function reportNotProvided(Candidature $place): TestResponse
    {
        return $this->actingAs($this->faceUser)->postJson($this->notProvidedUri($place), $this->notProvidedData());
    }

    private function reportFalseVisit(Candidature $place): TestResponse
    {
        return $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/disputes/false-visit", [
            'reason' => 'face_did_not_come', 'message' => 'Aucun rendez-vous à son nom.',
        ]);
    }

    private function validateAvisUri(Candidature $place): string
    {
        $avis = $place->deliverables()->where('kind', DeliverableKind::Avis->value)->sole();

        return "/api/v1/producer/deliverables/{$avis->uuid}/validate";
    }

    /**
     * L'autre requête part quand ce test vient de verrouiller cette table, et reste derrière si elle le doit.
     *
     * @param  array<string, mixed>  $data
     */
    private function sendOnceLocked(string $table, string $uri, User|Admin $user, array $data = []): void
    {
        $token = $user->createToken('race', $user instanceof Admin ? ['2fa'] : ['*'])->plainTextToken;
        DB::listen(function (QueryExecuted $query) use ($table, $uri, $token, $data): void {
            if ($this->second !== null || $query->connectionName !== 'mysql'
                || ! str_contains($query->sql, "from `{$table}`") || ! str_ends_with($query->sql, 'for update')) {
                return;
            }
            $this->second = $this->startRequest($uri, $token, $data);
            $this->waitUntilBlockedOrDone($this->second);
        });
    }

    private function otherResponse(): TestResponse
    {
        $this->assertNotNull($this->second, "L'autre requête n'est jamais partie.");

        return $this->responseOf($this->second);
    }

    private function assertStillOpen(Candidature $place): void
    {
        $this->assertSame('open', UgcDispute::query()->sole()->status->value);
        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);
        $this->assertMoney([], revenue: 8000);
    }

    /** @param  list<int>  $credits */
    private function assertMoney(array $credits, int $revenue): void
    {
        $this->assertSame($credits, WalletTransaction::query()->orderBy('id')->pluck('amount')->map(intval(...))->all());
        $this->assertSame($revenue, app(PlatformRevenueService::class)->fromMissions());
    }
}
