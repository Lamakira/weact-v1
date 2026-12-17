<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Repère des comptes supprimés (#300) : les listes de l'admin les masquent, y compris un profil
 * sans compte utilisateur, qui n'a pas d'adresse anonymisée.
 *
 * Rejouable : seules les lignes encore sans date sont remplies. Les comptes déjà supprimés
 * reçoivent la dernière écriture de leur compte, la date la plus proche de la suppression.
 */
return new class extends Migration
{
    private const PROFILES = [
        'faces' => 'App\Models\Face',
        'producers' => 'App\Models\Producer',
    ];

    public function up(): void
    {
        foreach (self::PROFILES as $name => $type) {
            if (! Schema::hasColumn($name, 'anonymized_at')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->timestamp('anonymized_at')->nullable()->index();
                });
            }

            DB::table($name)
                ->join('users', fn ($join) => $join->on('users.userable_id', '=', "{$name}.id")->where('users.userable_type', $type))
                ->whereNull("{$name}.anonymized_at")
                ->whereRaw("users.email = CONCAT('deleted_', users.id, '@anonymized.weact.bj')")
                ->update(["{$name}.anonymized_at" => DB::raw('COALESCE(users.updated_at, users.created_at, CURRENT_TIMESTAMP)')]);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::PROFILES) as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropIndex(['anonymized_at']);
                $table->dropColumn('anonymized_at');
            });
        }
    }
};
