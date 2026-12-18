<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gel des délais (#314, C8 réécrit) : chaque échéance n'est décalée que du temps de pause survenu
 * pendant qu'elle courait. `avis_extension_base_seconds` retient `deadline_extension_seconds` au moment
 * où l'Unboxing est validé ; l'Avis n'ajoute que ce qui s'est cumulé ensuite.
 *
 * Aucune reprise : 0 garde le calcul actuel de chaque envoi existant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table): void {
            $table->unsignedInteger('avis_extension_base_seconds')->default(0)->after('deadline_extension_seconds');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table): void {
            $table->dropColumn('avis_extension_base_seconds');
        });
    }
};
