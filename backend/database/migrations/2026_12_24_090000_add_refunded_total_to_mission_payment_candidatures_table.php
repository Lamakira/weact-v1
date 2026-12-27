<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Total crédité au Producteur pour une place UGC payante rendue en entier (#330), part de WeAct
     * comprise. Null : ancienne règle, seul le séquestre (`montant_face_recoit`) a été rendu, ou un
     * paiement arrivé trop tard dont le montant rendu se lit dans le journal. Sans backfill.
     */
    public function up(): void
    {
        Schema::table('mission_payment_candidatures', function (Blueprint $table) {
            $table->unsignedInteger('refunded_total')->nullable()->after('montant_face_recoit');
        });
    }

    public function down(): void
    {
        Schema::table('mission_payment_candidatures', function (Blueprint $table) {
            $table->dropColumn('refunded_total');
        });
    }
};
