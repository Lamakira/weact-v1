<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mission UGC prestation (#332, contrat D1) : mêmes colonnes que `bookings` (#319). La nature vaut
 * `product` par défaut, donc toutes les missions existantes restent des produits, sans rattrapage.
 * Nom et valeur d'une prestation réutilisent `nom_produit` et `valeur_produit`.
 *
 * `lieu` porte la ville et le quartier, publics. `prestation_address` porte l'adresse exacte, donnée
 * seulement au Producteur, à l'admin et à une Face dont la place est confirmée (Mission::$hidden).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('missions', function (Blueprint $table) {
            $table->string('ugc_nature', 20)->default('product');            // product | prestation
            $table->string('prestation_description', 1000)->nullable();
            $table->string('prestation_location', 20)->nullable();           // on_site | at_face_home
            $table->string('prestation_address', 255)->nullable();           // adresse exacte, jamais publique
            $table->date('validity_starts_on')->nullable();
            $table->date('validity_ends_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('missions', function (Blueprint $table) {
            $table->dropColumn([
                'ugc_nature',
                'prestation_description',
                'prestation_location',
                'prestation_address',
                'validity_starts_on',
                'validity_ends_on',
            ]);
        });
    }
};
