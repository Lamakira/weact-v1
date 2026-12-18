<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Booking UGC prestation (#319, contrat C6). Un booking UGC porte une nature : `product` par défaut,
 * donc tous les bookings existants restent des produits, sans rattrapage. Nom et valeur d'une
 * prestation réutilisent `nom_produit` et `valeur_produit` (le calcul de la commission ne change pas).
 * Jamais `date_debut` / `date_fin` / `lieu` : d'autres flux (rappels, report, absence) les lisent.
 *
 * Le tunnel d'une prestation vit sur `shipments` sans aucune donnée d'expédition : les colonnes
 * d'envoi et de destinataire deviennent nullables (un produit les remplit toujours).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->string('ugc_nature', 20)->default('product');            // product | prestation
            $table->string('prestation_description', 1000)->nullable();
            $table->string('prestation_location', 20)->nullable();           // on_site | at_face_home
            $table->string('prestation_address', 255)->nullable();           // adresse, ou ville et quartier
            $table->date('validity_starts_on')->nullable();
            $table->date('validity_ends_on')->nullable();
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->string('transporteur', 100)->nullable()->change();
            $table->string('numero_suivi', 100)->nullable()->change();
            $table->timestamp('shipped_at')->nullable()->change();
            $table->string('destinataire_nom', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->string('transporteur', 100)->nullable(false)->change();
            $table->string('numero_suivi', 100)->nullable(false)->change();
            $table->timestamp('shipped_at')->nullable(false)->change();
            $table->string('destinataire_nom', 255)->nullable(false)->change();
        });

        Schema::table('bookings', function (Blueprint $table) {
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
