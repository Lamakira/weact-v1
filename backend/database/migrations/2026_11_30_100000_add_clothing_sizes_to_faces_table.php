<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tailles de vêtement facultatives de la Face (lot 1). `taille` reste la stature en cm.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faces', function (Blueprint $table): void {
            $table->string('taille_tshirt', 4)->nullable()->after('poids');
            $table->string('taille_veste', 4)->nullable()->after('taille_tshirt');
            $table->unsignedTinyInteger('taille_pantalon')->nullable()->after('taille_veste');
            $table->unsignedTinyInteger('pointure')->nullable()->after('taille_pantalon');
        });
    }

    public function down(): void
    {
        Schema::table('faces', function (Blueprint $table): void {
            $table->dropColumn(['taille_tshirt', 'taille_veste', 'taille_pantalon', 'pointure']);
        });
    }
};
