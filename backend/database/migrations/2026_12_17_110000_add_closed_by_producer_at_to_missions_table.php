<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Date à laquelle le Producteur a clôturé lui-même sa mission : une place libérée ne la remet alors
 * pas en ligne (Mission::freePlaceOpenUntil).
 *
 * Aucune reprise possible : rien ne dit qui a fermé les missions déjà closes. Null garde leur
 * comportement actuel (une place libérée les rouvre).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('missions', function (Blueprint $table): void {
            $table->timestamp('closed_by_producer_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('missions', function (Blueprint $table): void {
            $table->dropColumn('closed_by_producer_at');
        });
    }
};
