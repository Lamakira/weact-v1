<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gel des délais de la Face pendant un signalement « produit abîmé ou différent » (#314) :
 * `deadlines_paused_at` posé à l'ouverture, `deadline_extension_seconds` cumule le temps passé en
 * litige et décale chaque échéance dérivée (UgcDeadlineService).
 *
 * Aucune reprise : null et 0 gardent le comportement actuel de chaque envoi existant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table): void {
            $table->timestamp('deadlines_paused_at')->nullable()->after('recu_le');
            $table->unsignedInteger('deadline_extension_seconds')->default(0)->after('deadlines_paused_at');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table): void {
            $table->dropColumn(['deadlines_paused_at', 'deadline_extension_seconds']);
        });
    }
};
