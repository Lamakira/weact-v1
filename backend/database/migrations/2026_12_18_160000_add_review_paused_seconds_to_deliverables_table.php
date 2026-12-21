<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Échéance de revue du Producteur décalée par un signalement « produit abîmé » (#314) : pendant la
 * pause, aucune décision n'est possible sur la vidéo en attente. Au retrait ou à la reprise du deal,
 * le temps de pause s'ajoute ici ; une nouvelle soumission repart de 0.
 *
 * Aucune reprise : 0 garde l'échéance actuelle de chaque livrable existant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliverables', function (Blueprint $table): void {
            $table->unsignedInteger('review_paused_seconds')->default(0)->after('submitted_at');
        });
    }

    public function down(): void
    {
        Schema::table('deliverables', function (Blueprint $table): void {
            $table->dropColumn('review_paused_seconds');
        });
    }
};
