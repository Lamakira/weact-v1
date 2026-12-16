<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\EscrowStatus;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\Mission;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Feature\Ugc\Concerns\BuildsDeletableUgcMissions;
use Tests\TestCase;

/**
 * Course réelle entre la suppression d'une mission UGC et l'envoi du produit, sur deux connexions
 * MySQL : la requête HTTP a déjà accepté la suppression, seul le contrôle sous verrou protège encore
 * le séquestre. Données commitées (pas de RefreshDatabase) pour que la seconde connexion les voie.
 */
class DeleteShippedUgcMissionRaceTest extends TestCase
{
    use BuildsDeletableUgcMissions, DatabaseTruncation;

    private User $producerUser;

    private Mission $mission;

    private Candidature $candidature;

    protected function setUp(): void
    {
        parent::setUp();

        // Vider aussi en sortie : les tests RefreshDatabase qui suivent supposent une base vide.
        $this->beforeApplicationDestroyed(function (): void {
            DB::disconnect('mysql_race');
            $this->truncateTablesForAllConnections();
        });

        config(['database.connections.mysql_race' => config('database.connections.mysql')]);

        $this->producerUser = $this->makeProducerUser();
        $this->mission = $this->makeHybridMission($this->producerUser);
        $this->candidature = $this->makeConfirmedCandidature($this->mission);
        $this->lockEscrow($this->candidature);
    }

    public function test_deletion_is_refused_when_the_product_is_shipped_just_before_the_locks(): void
    {
        $injected = false;
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) use (&$injected): void {
            if ($injected || $event->connectionName !== 'mysql') {
                return;
            }

            $injected = true;
            $this->shipFrom(DB::connection('mysql_race'));
        });

        $response = $this->deleteMission();

        $this->assertTrue($injected, 'L\'envoi concurrent n\'a pas été injecté.');
        $response->assertStatus(422)->assertJsonPath('error.details.mission.0', self::REFUSAL);
        $this->assertDatabaseHas('missions', ['id' => $this->mission->id]);
        $this->assertDatabaseHas('mission_payment_candidatures', [
            'candidature_id' => $this->candidature->id,
            'escrow_status' => EscrowStatus::Locked->value,
        ]);
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
    }

    public function test_product_cannot_be_shipped_between_the_locks_and_the_deletion(): void
    {
        $race = DB::connection('mysql_race');
        $race->statement('SET SESSION innodb_lock_wait_timeout = 1');

        $outcome = null;
        DB::listen(function (QueryExecuted $query) use (&$outcome, $race): void {
            if ($outcome !== null || $query->connectionName !== 'mysql' || ! str_contains($query->sql, 'from `missions`')
                || ! str_contains($query->sql, 'for update')) {
                return;
            }

            $outcome = 'shipped';
            try {
                $this->shipFrom($race);
            } catch (QueryException $e) {
                $outcome = (int) ($e->errorInfo[1] ?? 0);
            }
        });

        $this->deleteMission()->assertOk();

        // 1205 = attente de verrou dépassée : l'envoi ne peut pas s'intercaler, la suppression reste entière.
        $this->assertSame(1205, $outcome);
        $this->assertDatabaseCount('shipments', 0);
        $this->assertSame(self::ESCROW_NET, (int) $this->producerUser->fresh()->balance);
    }

    private function deleteMission(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->producerUser)->deleteJson("/api/v1/producer/missions/{$this->mission->uuid}");
    }

    private function shipFrom(Connection $connection): void
    {
        $connection->table('shipments')->insert([
            'uuid' => (string) Str::uuid(),
            'owner_type' => Candidature::class,
            'owner_id' => $this->candidature->id,
            'transporteur' => 'Gozem',
            'numero_suivi' => 'GZM-COT-882194',
            'tunnel_status' => UgcTunnelStatus::Shipped->value,
            'shipped_at' => now(),
            'destinataire_nom' => 'Aïcha Bello',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
