<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Preuve de prix (#315) : photo, PDF ou lien public joints à un nouvel UGC (booking ou mission).
 * `price_proof_required` marque les deals du nouveau régime : `false` par défaut, les deals et
 * missions existants restent hors régime, sans rattrapage (contrat C1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_proofs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            // Morph manuel (owner = Booking | Mission), calque product_photos.
            $table->string('owner_type');
            $table->unsignedBigInteger('owner_id');
            $table->string('kind', 10); // file | link
            $table->string('path')->nullable();          // fichier : chemin sur le disque UGC privé
            $table->string('mime_type', 100)->nullable();
            $table->string('original_name')->nullable();
            $table->string('url', 2048)->nullable();     // lien : adresse https:// publique
            $table->timestamps();

            $table->index(['owner_type', 'owner_id']);
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->boolean('price_proof_required')->default(false);
        });

        Schema::table('missions', function (Blueprint $table) {
            $table->boolean('price_proof_required')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('missions', function (Blueprint $table) {
            $table->dropColumn('price_proof_required');
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('price_proof_required');
        });

        Schema::dropIfExists('price_proofs');
    }
};
