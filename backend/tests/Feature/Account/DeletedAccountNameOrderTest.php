<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Models\Face;
use App\Models\Producer;
use App\Models\User;
use App\Services\Account\AccountErasure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Un compte supprimé s'affiche « Utilisateur supprimé », qu'il l'ait été avant ou après la correction. */
class DeletedAccountNameOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_deleted_account_reads_utilisateur_supprime(): void
    {
        $face = Face::factory()->create();
        $producer = Producer::factory()->create(['agency_name' => null, 'first_name' => 'Awa', 'last_name' => 'Sow']);
        foreach ([$face, $producer] as $profile) {
            User::factory()->create(['userable_type' => $profile::class, 'userable_id' => $profile->id]);
            app(AccountErasure::class)->erase($profile->fresh(), function (): void {});
        }

        $face->refresh();
        $producer->refresh();
        $this->assertSame('Utilisateur supprimé', "{$face->prenom} {$face->nom}");
        $this->assertSame('Utilisateur supprimé', "{$producer->first_name} {$producer->last_name}");
    }

    public function test_the_migration_renames_accounts_already_deleted_and_never_a_living_one(): void
    {
        $old = ['prenom' => 'Supprimé', 'nom' => 'Utilisateur'];
        $deleted = Face::factory()->create($old);
        $deleted->forceFill(['anonymized_at' => now()])->save();
        $living = Face::factory()->create($old);

        $migration = require database_path('migrations/2026_12_17_130000_name_deleted_accounts_in_reading_order.php');
        $migration->up();
        $migration->up();

        $this->assertSame(['Utilisateur', 'supprimé'], [$deleted->fresh()->prenom, $deleted->fresh()->nom]);
        $this->assertSame(['Supprimé', 'Utilisateur'], [$living->fresh()->prenom, $living->fresh()->nom]);
    }
}
