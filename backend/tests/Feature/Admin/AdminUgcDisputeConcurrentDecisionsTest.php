<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\Notification;
use App\Models\WalletTransaction;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\Support\SendsConcurrentRequests;
use Tests\TestCase;

/**
 * Deux administrateurs tranchent le même litige UGC au même moment (#288) : deux requêtes HTTP,
 * deux processus, deux connexions MySQL. La seconde part pendant que la première tient son premier
 * verrou, et n'obtient sa réponse qu'après elle.
 *
 * Deux verrous se relaient dans UgcDisputeService::resolve (l'envoi, puis le litige) : un seul suffit
 * à faire attendre la seconde décision, le test échoue quand les deux manquent.
 */
class AdminUgcDisputeConcurrentDecisionsTest extends TestCase
{
    use BuildsUgcDisputes, DatabaseTruncation, DecidesUgcDisputes, SendsConcurrentRequests;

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

        $this->freezeSecond();
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: list<int>}>
     */
    public static function paidDeals(): array
    {
        return ['booking payant' => ['paid_booking', 44000, [36000, 8000]], 'mission payante' => ['paid_mission', 36000, [36000]]];
    }

    /**
     * @param  list<int>  $credits
     */
    #[DataProvider('paidDeals')]
    public function test_only_the_first_of_two_simultaneous_decisions_is_recorded(string $form, int $refund, array $credits): void
    {
        $dispute = $this->makeDispute($this->makeReceivedDeal($form));
        $token = Admin::factory()->create(['role' => AdminRole::Admin, 'name' => 'Koffi Adjovi'])
            ->createToken('admin-token', ['2fa'])->plainTextToken;

        DB::listen(function (QueryExecuted $query) use ($dispute, $token, $refund): void {
            if ($this->second !== null || $query->connectionName !== 'mysql' || ! str_contains($query->sql, 'for update')) {
                return;
            }

            $this->second = $this->startRequest("/api/v1/admin/ugc/disputes/{$dispute->uuid}/resolve", $token, [
                'outcome' => 'favor_producer',
                'notes' => 'Décision de l\'autre administrateur.',
                'expected_refund' => $refund,
            ]);
            $this->waitUntilBlockedOrDone($this->second);
        });

        $first = $this->resolve($dispute, expectedRefund: $refund);

        $this->assertNotNull($this->second, 'La seconde décision n\'est jamais partie.');
        $this->responseOf($this->second)
            ->assertStatus(409)
            ->assertJsonPath('error.message', 'Ce litige vient d\'être tranché par Afi Mensah. Votre décision n\'a pas été enregistrée.');
        $first->assertOk();

        $this->assertDecided($dispute, refunded: $refund);
        $this->assertBalances(producer: $refund, face: 0);
        $this->assertSame($credits, WalletTransaction::query()->orderBy('id')->pluck('amount')->map(intval(...))->all());
        $this->assertEqualsCanonicalizing(
            [$this->producerUser->id, $this->faceUser->id],
            Notification::query()->where('type', 'ugc_dispute_resolved')->pluck('user_id')->all(),
        );
    }
}
