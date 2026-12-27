<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pourquoi et quand une place UGC a été close (#341). Une place renoncée et une place sans passage ont le
     * même état (`cancelled`, envoi `awaiting_visit`) : seule cette raison les distingue. Écrite par
     * MissionPaymentService::closeUgcCandidatureSlot. Null : place close avant cette colonne, sans backfill.
     */
    public function up(): void
    {
        Schema::table('candidatures', function (Blueprint $table) {
            $table->string('place_closed_reason', 64)->nullable()->after('confirmed_at');
            $table->timestamp('place_closed_at')->nullable()->after('place_closed_reason');
        });
    }

    public function down(): void
    {
        Schema::table('candidatures', function (Blueprint $table) {
            $table->dropColumn(['place_closed_reason', 'place_closed_at']);
        });
    }
};
