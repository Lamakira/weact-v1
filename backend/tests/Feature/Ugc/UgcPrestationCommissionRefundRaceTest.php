<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcRefundReason;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\WalletTransaction;
use App\Services\PlatformRevenueService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Support\SendsConcurrentRequests;
use Tests\TestCase;

/**
 * Deux contrôles horaires de la commission (#339) au même moment, sur deux connexions MySQL : les 3 000 F ne
 * sont rendus qu'une fois. L'autre contrôle part d'un autre processus, à l'heure réelle.
 */
class UgcPrestationCommissionRefundRaceTest extends TestCase
{
    use BuildsPrestationPlaces, BuildsUgcDisputes, DatabaseTruncation, SendsConcurrentRequests;

    private Mission $mission;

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
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face, mission: [
            'commission_paid_at' => now()->subDays(40),
            'date_limite_candidature' => $today->copy()->subDays(12)->toDateString(),
            'validity_starts_on' => $today->copy()->subDays(20)->toDateString(),
            'validity_ends_on' => $today->copy()->subDays(5)->toDateString(),
        ]);
        $place->update(['status' => CandidatureStatus::Cancelled]);
        $this->mission = $place->mission;
    }

    public function test_two_simultaneous_controls_give_the_commission_back_once(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            if ($this->second !== null
                || $query->connectionName !== 'mysql'
                || ! str_contains($query->sql, 'from `missions`')
                || ! str_ends_with($query->sql, 'for update')) {
                return;
            }
            $this->second = $this->startControl();
            $this->waitUntilBlockedOrDone($this->second);
            $this->assertTrue($this->second->isRunning(), "L'autre contrôle n'a pas attendu le verrou : ".$this->second->getOutput());
        });

        $this->artisan('ugc:expire-unaccepted-deals')->assertSuccessful();

        $this->assertNotNull($this->second, "L'autre contrôle n'est jamais parti.");
        $this->assertSame(0, $this->second->wait(), $this->second->getErrorOutput().$this->second->getOutput());
        // Il avait bien choisi cette mission avant de la trouver réglée.
        $this->assertStringContainsString('Found 1 UGC mission(s)', $this->second->getOutput());
        $this->assertStringContainsString('missions closed: 0', $this->second->getOutput());

        $this->assertSame([3000], WalletTransaction::query()->pluck('amount')->map(intval(...))->all());
        $this->assertSame(3000, (int) $this->producerUser->fresh()->balance);
        $this->assertDatabaseCount('financial_events', 1);
        $this->assertSame(1, Notification::query()->where('type', 'ugc_commission_refunded')->count());
        $this->assertSame(0, app(PlatformRevenueService::class)->fromMissions());
        $this->assertSame(MissionStatus::Closed, $this->mission->fresh()->status);
        $this->assertSame(UgcRefundReason::NoFaceCame, $this->mission->fresh()->commission_refund_reason);
    }

    /** La même commande que le planificateur, dans un autre processus, sur la base de test seulement. */
    private function startControl(): Process
    {
        $database = config('database.connections.mysql');
        $process = new Process([PHP_BINARY, 'artisan', 'ugc:expire-unaccepted-deals', '--env=testing'], base_path(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) $database['host'],
            'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => (string) $database['database'],
            'DB_USERNAME' => (string) $database['username'],
            'DB_PASSWORD' => (string) $database['password'],
        ], timeout: 60);
        $process->start();

        return $process;
    }
}
