<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Face;
use App\Models\Producer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Reprise des comptes déjà supprimés par la personne (#300). */
class AddAnonymizedAtMigrationTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: class-string<Face>|class-string<Producer>}> */
    public static function profiles(): array
    {
        return ['Face' => [Face::class], 'Producteur' => [Producer::class]];
    }

    /** @param  class-string<Face>|class-string<Producer>  $type */
    #[DataProvider('profiles')]
    public function test_only_deleted_accounts_are_marked_and_the_migration_can_run_again(string $type): void
    {
        $this->freezeSecond();
        $deleted = $this->profile($type);
        $active = $this->profile($type, 'active@example.com');
        $deactivated = $this->profile($type, 'inactive@example.com', ['is_active' => false]);
        // Compte vivant inscrit avec une adresse du domaine réservé : seule l'adresse de SON id compte.
        $lookalike = $this->profile($type, 'deleted_0@anonymized.weact.bj');
        $withoutUser = $type::factory()->create();
        // Même id dans l'autre table : le type du compte compte aussi.
        $other = $type === Face::class ? Producer::class : Face::class;
        $other::factory()->create(['id' => $deleted->id]);
        $deletedAt = now()->subMonth();
        DB::table('users')->where('userable_type', $type)->where('userable_id', $deleted->id)->update(['updated_at' => $deletedAt]);
        $before = $deleted->fresh()->makeHidden('anonymized_at')->toArray();

        $this->runMigration();

        $this->assertTrue($deletedAt->equalTo($deleted->fresh()->anonymized_at));
        $this->assertSame($before, $deleted->fresh()->makeHidden('anonymized_at')->toArray());
        foreach ([$active, $deactivated, $lookalike, $withoutUser, $other::query()->findOrFail($deleted->id)] as $profile) {
            $this->assertNull($profile->fresh()->anonymized_at);
        }

        $late = $this->profile($type);
        DB::table('users')->where('userable_id', $deleted->id)->update(['updated_at' => now()]);
        $this->runMigration();

        $this->assertNotNull($late->fresh()->anonymized_at);
        $this->assertTrue($deletedAt->equalTo($deleted->fresh()->anonymized_at));
    }

    private function runMigration(): void
    {
        (require database_path('migrations/2026_12_17_100000_add_anonymized_at_to_faces_and_producers_tables.php'))->up();
    }

    /**
     * @param  class-string<Face>|class-string<Producer>  $type
     * @param  string|null  $email  Null : l'adresse d'un compte supprimé
     * @param  array<string, mixed>  $account
     */
    private function profile(string $type, ?string $email = null, array $account = []): Face|Producer
    {
        $profile = $type::factory()->create();
        $user = User::factory()->create(['email' => $email ?? 'avant@example.com', 'userable_type' => $type, 'userable_id' => $profile->id, ...$account]);
        if ($email === null) {
            $user->update(['email' => User::anonymizedEmailFor($user->id)]);
        }

        return $profile;
    }
}
