<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Date à laquelle la vidéo validée a été retirée au Producteur, parce qu'un litige a clos son deal
 * (UgcDisputeSettlement::close). Une marque : le fichier reste sur le disque, l'admin le garde.
 *
 * Aucune reprise : aucun deal clos par litige n'avait encore de vidéo validée (litige UGC pas en
 * production). Null garde le comportement actuel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliverables', function (Blueprint $table): void {
            $table->timestamp('withdrawn_at')->nullable()->after('validated_at');
        });
    }

    public function down(): void
    {
        Schema::table('deliverables', function (Blueprint $table): void {
            $table->dropColumn('withdrawn_at');
        });
    }
};
