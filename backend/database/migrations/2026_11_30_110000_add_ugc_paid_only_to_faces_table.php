<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Préférence Face « UGC payants uniquement » (lot 1) : faux par défaut, aucune donnée à migrer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faces', function (Blueprint $table): void {
            $table->boolean('ugc_paid_only')->default(false)->after('tarif_journalier');
        });
    }

    public function down(): void
    {
        Schema::table('faces', function (Blueprint $table): void {
            $table->dropColumn('ugc_paid_only');
        });
    }
};
