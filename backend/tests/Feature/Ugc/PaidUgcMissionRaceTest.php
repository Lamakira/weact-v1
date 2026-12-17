<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\Mission;
use App\Models\MissionPaymentCandidature;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Ugc\Concerns\BuildsPaidUgcMissions;
use Tests\TestCase;

/**
 * Courses réelles sur une mission UGC, sur deux connexions MySQL : paiement d'une place pendant la
 * suppression, envoi du produit pendant la libération. La requête HTTP a déjà accepté l'action, seul
 * le contrôle sous verrou protège encore l'argent. Données commitées (pas de RefreshDatabase) pour
 * que la seconde connexion les voie.
 */
class PaidUgcMissionRaceTest extends TestCase
{
    use BuildsPaidUgcMissions, DatabaseTruncation;

    private Mission $mission;

    private Candidature $candidature;

    private MissionPaymentCandidature $entry;

    protected function setUp(): void
    {
        parent::setUp();

        // Vider aussi en sortie : les tests RefreshDatabase qui suivent supposent une base vide.
        $this->beforeApplicationDestroyed(function (): void {
            DB::disconnect('mysql_race');
            $this->truncateTablesForAllConnections();
        });

        config(['database.connections.mysql_race' => config('database.connections.mysql')]);

        $this->setUpProducer();
        $this->mission = $this->paidMission();
    }

    // --- Paiement et suppression ---

    public function test_deletion_is_refused_when_the_payment_is_recorded_just_before_the_locks(): void
    {
        $this->pendingPlace();
        $this->atNextTransaction(fn (Connection $race) => $race->table('mission_payment_candidatures')
            ->where('id', $this->entry->id)
            ->update(['escrow_status' => EscrowStatus::Locked->value, 'locked_at' => now()]));

        $this->deleteMission()
            ->assertUnprocessable()
            ->assertJsonPath('error.details.mission.0', Mission::ALREADY_PAID_MESSAGE);

        $this->assertNothingDeleted(EscrowStatus::Locked);
    }

    public function test_deletion_is_refused_when_another_payment_opens_just_before_the_locks(): void
    {
        $this->pendingPlace();
        $this->atNextTransaction(fn (Connection $race) => $race->table('mission_payment_candidatures')
            ->where('id', $this->entry->id)
            ->update(['fedapay_transaction_id' => '880011']));

        $this->deleteMission()
            ->assertUnprocessable()
            ->assertJsonPath('error.details.mission.0', Mission::PAYMENT_OPEN_MESSAGE);

        $this->assertNothingDeleted(EscrowStatus::Pending);
    }

    public function test_a_payment_cannot_be_recorded_between_the_locks_and_the_deletion(): void
    {
        $this->pendingPlace();
        // Premier verrou de l'enregistrement d'un paiement : la mission (markUgcMissionCandidaturePaid).
        $outcome = $this->onceMissionIsLocked(fn (Connection $race) => $race->table('missions')
            ->where('id', $this->mission->id)->lockForUpdate()->first());

        $this->deleteMission()->assertOk();

        $this->assertSame(1205, $outcome(), 'Le paiement s\'est intercalé dans la suppression.');
        $this->assertDatabaseHas('financial_events', ['type' => 'payment_detached', 'fedapay_ref' => $this->entry->fedapay_transaction_id]);
    }

    // --- Envoi et libération ---

    public function test_release_is_refused_when_the_product_is_shipped_just_before_the_locks(): void
    {
        $this->confirmedPlace();
        $this->atNextTransaction(fn (Connection $race) => $this->shipFrom($race));

        $this->releasePlace()->assertStatus(400)->assertJsonPath('error.code', 'INVALID_STATUS');

        $this->assertSame(CandidatureStatus::Confirmed, $this->candidature->fresh()->status);
        $this->assertSame(EscrowStatus::Locked, $this->entry->fresh()->escrow_status);
        $this->assertSame(0, $this->balance());
    }

    public function test_the_product_cannot_be_shipped_once_the_release_holds_the_place(): void
    {
        $this->confirmedPlace();
        // Premier verrou de l'envoi : la candidature (UgcShipmentService::confirm).
        $outcome = $this->onceMissionIsLocked(fn (Connection $race) => $race->table('candidatures')
            ->where('id', $this->candidature->id)->lockForUpdate()->first());

        $this->releasePlace()->assertOk();

        $this->assertSame(1205, $outcome(), 'L\'envoi s\'est intercalé dans la libération.');
        $this->assertSame(36000, $this->balance());

        // L'envoi qui attendait lit ensuite une place annulée.
        $this->postJson("/api/v1/producer/candidatures/{$this->candidature->uuid}/shipment", [
            'transporteur' => 'Gozem', 'numero_suivi' => 'GZ-48213',
        ])->assertClientError();
        $this->assertDatabaseCount('shipments', 0);
    }

    private function pendingPlace(): void
    {
        $this->candidature = $this->place($this->mission, CandidatureStatus::Pending);
        $this->entry = $this->entry($this->candidature, EscrowStatus::Pending);
        $this->fedapaySays('pending', 25);
    }

    private function confirmedPlace(): void
    {
        $this->candidature = $this->place($this->mission, CandidatureStatus::Confirmed);
        $this->entry = $this->entry($this->candidature);
    }

    private function deleteMission(): TestResponse
    {
        return $this->actingAs($this->producerUser)->deleteJson("/api/v1/producer/missions/{$this->mission->uuid}");
    }

    private function releasePlace(): TestResponse
    {
        return $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$this->candidature->uuid}/release");
    }

    /** @param  \Closure(Connection): mixed  $write */
    private function atNextTransaction(\Closure $write): void
    {
        $injected = false;
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) use (&$injected, $write): void {
            if ($injected || $event->connectionName !== 'mysql') {
                return;
            }

            $injected = true;
            $write(DB::connection('mysql_race'));
        });
        $this->beforeApplicationDestroyed(function () use (&$injected): void {
            $this->assertTrue($injected, 'L\'écriture concurrente n\'a pas été injectée.');
        });
    }

    /**
     * @param  \Closure(Connection): mixed  $attempt
     * @return \Closure(): (int|string|null) code d'erreur MySQL (1205 : attente de verrou dépassée)
     */
    private function onceMissionIsLocked(\Closure $attempt): \Closure
    {
        $race = DB::connection('mysql_race');
        $race->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $outcome = null;
        DB::listen(function (QueryExecuted $query) use (&$outcome, $race, $attempt): void {
            if ($outcome !== null || $query->connectionName !== 'mysql' || ! str_contains($query->sql, 'from `missions`')
                || ! str_contains($query->sql, 'for update')) {
                return;
            }

            $outcome = 'done';
            try {
                $attempt($race);
            } catch (QueryException $e) {
                $outcome = (int) ($e->errorInfo[1] ?? 0);
            }
        });

        return function () use (&$outcome): int|string|null {
            return $outcome;
        };
    }

    private function assertNothingDeleted(EscrowStatus $escrow): void
    {
        $this->assertModelExists($this->mission);
        $this->assertSame(CandidatureStatus::Pending, $this->candidature->fresh()->status);
        $this->assertSame($escrow, $this->entry->fresh()->escrow_status);
        $this->assertDatabaseCount('financial_events', 0);
        $this->assertSame(MissionStatus::Published, $this->mission->fresh()->status);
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
