<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\Mission;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\PlatformRevenueService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Support\SendsConcurrentRequests;
use Tests\TestCase;

/**
 * Un renoncement (#337) et une autre action sur la même place, au même moment, sur deux connexions MySQL.
 * L'autre requête part d'un autre processus, à l'heure réelle : la période commence dans 3 jours, la Face
 * peut renoncer et le Producteur libérer.
 */
class UgcPrestationRenounceRaceTest extends TestCase
{
    use BuildsPrestationPlaces, BuildsUgcDisputes, DatabaseTruncation, SendsConcurrentRequests;

    private Candidature $place;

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

        $this->setUpDisputeParties();
        $today = Carbon::parse(Mission::businessToday());
        $this->place = $this->makePrestationPlace('paid_prestation', $this->producer, $this->face, mission: [
            'date_limite_candidature' => $today->copy()->addDays(5)->toDateString(),
            'validity_starts_on' => $today->copy()->addDays(3)->toDateString(),
            'validity_ends_on' => $today->copy()->addDays(23)->toDateString(),
        ]);
    }

    public function test_two_simultaneous_renouncements_credit_the_producer_once(): void
    {
        $this->sendOnceLocked('shipments', $this->renounceUri(), $this->faceUser);

        $this->renounce()->assertOk();

        $this->otherResponse()->assertUnprocessable()->assertJsonPath('error.code', 'INVALID_STATUS');
        $this->assertMoney([44000], revenue: 0);
    }

    /** Le renoncement tient la place : la libération qui attendait ne crédite rien de plus. */
    public function test_a_release_that_arrives_during_a_renouncement_adds_nothing(): void
    {
        $this->sendOnceLocked('candidatures', $this->releaseUri(), $this->producerUser);

        $this->renounce()->assertOk();

        $this->otherResponse();
        $this->assertMoney([44000], revenue: 0);
    }

    /** La libération passe la première : 36 000 rendus, et le renoncement n'ajoute jamais les 8 000 de WeAct. */
    public function test_a_renouncement_overtaken_by_a_release_is_refused(): void
    {
        $this->sendOnceLocked('shipments', $this->releaseUri(), $this->producerUser);

        $this->renounce()->assertUnprocessable()->assertJsonPath('error.code', 'INVALID_STATUS');

        $this->otherResponse()->assertOk();
        $this->assertMoney([36000], revenue: 8000);
    }

    public function test_a_visit_confirmed_just_before_the_locks_wins(): void
    {
        $injected = false;
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) use (&$injected): void {
            if ($injected || $event->connectionName !== 'mysql') {
                return;
            }
            $injected = true;
            DB::connection('mysql_race')->table('shipments')->where('owner_id', $this->place->id)
                ->update(['tunnel_status' => UgcTunnelStatus::Received->value, 'recu_le' => now()]);
        });

        $this->renounce()->assertUnprocessable()
            ->assertJsonPath('error.message', "Vous avez déjà confirmé votre passage\u{00A0}: vous ne pouvez plus renoncer à cette place.");

        $this->assertTrue($injected);
        $this->assertSame(CandidatureStatus::Confirmed, $this->place->fresh()->status);
        $this->assertMoney([], revenue: 8000);
    }

    /** Premier verrou d'un passage confirmé ou d'un litige : l'envoi. Il attend la fin du renoncement. */
    public function test_a_visit_cannot_be_confirmed_while_the_renouncement_holds_the_place(): void
    {
        $race = DB::connection('mysql_race');
        $race->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $outcome = null;
        DB::listen(function (QueryExecuted $query) use (&$outcome, $race): void {
            if ($outcome !== null || ! $this->locks($query, 'candidatures')) {
                return;
            }
            $outcome = 'obtenu';
            try {
                $race->table('shipments')->where('owner_id', $this->place->id)->lockForUpdate()->first();
            } catch (QueryException $e) {
                $outcome = (int) ($e->errorInfo[1] ?? 0);
            }
        });

        $this->renounce()->assertOk();

        $this->assertSame(1205, $outcome, "Un passage s'est intercalé dans le renoncement.");
        $this->assertMoney([44000], revenue: 0);
    }

    private function renounceUri(): string
    {
        return "/api/v1/face/candidatures/{$this->place->uuid}/renounce";
    }

    private function releaseUri(): string
    {
        return "/api/v1/producer/candidatures/{$this->place->uuid}/release";
    }

    private function renounce(): TestResponse
    {
        return $this->actingAs($this->faceUser)->postJson($this->renounceUri());
    }

    /** L'autre requête part quand ce test vient de verrouiller cette table, et reste derrière si elle le doit. */
    private function sendOnceLocked(string $table, string $uri, User $user): void
    {
        $token = $user->createToken('race')->plainTextToken;
        DB::listen(function (QueryExecuted $query) use ($table, $uri, $token): void {
            if ($this->second !== null || ! $this->locks($query, $table)) {
                return;
            }
            $this->second = $this->startRequest($uri, $token, []);
            $this->waitUntilBlockedOrDone($this->second);
        });
    }

    private function locks(QueryExecuted $query, string $table): bool
    {
        return $query->connectionName === 'mysql'
            && str_contains($query->sql, "from `{$table}`")
            && str_ends_with($query->sql, 'for update');
    }

    private function otherResponse(): TestResponse
    {
        $this->assertNotNull($this->second, "L'autre requête n'est jamais partie.");

        return $this->responseOf($this->second);
    }

    /** @param  list<int>  $credits */
    private function assertMoney(array $credits, int $revenue): void
    {
        $this->assertSame($credits, WalletTransaction::query()->orderBy('id')->pluck('amount')->map(intval(...))->all());
        $this->assertSame(array_sum($credits), (int) $this->producerUser->fresh()->balance);
        $this->assertDatabaseCount('financial_events', count($credits));
        $this->assertDatabaseCount('ugc_suspensions', 0);
        $this->assertSame($revenue, app(PlatformRevenueService::class)->fromMissions());
    }
}
