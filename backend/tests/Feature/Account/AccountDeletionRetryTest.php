<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Models\Face;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * Un webhook FedaPay peut tenir la mission pendant que la suppression tient l'utilisateur : MySQL annule
 * l'une des deux transactions. DatabaseTruncation et non RefreshDatabase : Laravel ne réessaie jamais une
 * transaction imbriquée dans une autre.
 */
class AccountDeletionRetryTest extends TestCase
{
    use DatabaseTruncation;

    protected function setUp(): void
    {
        parent::setUp();

        // Vider aussi en sortie : les tests RefreshDatabase qui suivent supposent une base vide.
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
    }

    public function test_a_deadlock_during_the_deletion_is_retried_and_still_erases_everything(): void
    {
        $face = Face::factory()->create(['nom' => 'Mensah', 'bio' => 'Comédienne à Cotonou']);
        $user = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $face->id,
            'password' => 'MotDePasse!2026',
            'balance' => 0,
        ]);

        $deadlocks = 0;
        User::updated(function () use (&$deadlocks): void {
            if ($deadlocks++ === 0) {
                throw new QueryException('mysql', 'select 1', [], new \PDOException('Deadlock found when trying to get lock; try restarting transaction'));
            }
        });

        $this->withToken($user->createToken('test')->plainTextToken)->deleteJson('/api/v1/user/account', ['password' => 'MotDePasse!2026'])->assertOk();

        $this->assertGreaterThan(1, $deadlocks);
        $this->assertSame("deleted_{$user->id}@anonymized.weact.bj", User::query()->findOrFail($user->id)->email);
        $this->assertFalse((bool) User::query()->findOrFail($user->id)->is_active);
        $this->assertSame('Utilisateur', $face->fresh()->nom);
        $this->assertNull($face->fresh()->bio);
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }
}
