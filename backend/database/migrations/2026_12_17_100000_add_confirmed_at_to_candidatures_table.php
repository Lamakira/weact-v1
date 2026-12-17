<?php

declare(strict_types=1);

use App\Support\CandidatureConfirmationBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trace de la confirmation d'une Face sur une mission UGC : elle reste quand la place est libérée
 * ensuite, et garde alors la commission de publication. Les confirmations déjà faites sont reprises.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('candidatures', 'confirmed_at')) {
            Schema::table('candidatures', function (Blueprint $table) {
                $table->timestamp('confirmed_at')->nullable()->after('accepted_at');
            });
        }

        CandidatureConfirmationBackfill::run();
    }

    public function down(): void
    {
        Schema::table('candidatures', function (Blueprint $table) {
            $table->dropColumn('confirmed_at');
        });
    }
};
