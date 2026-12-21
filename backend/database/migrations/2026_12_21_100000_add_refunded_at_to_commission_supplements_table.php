<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Complément payé rendu au Producteur avec la commission du deal (décision du PO du 2026-12-21) : la date
 * du crédit sur son portefeuille.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commission_supplements', function (Blueprint $table) {
            $table->timestamp('refunded_at')->nullable()->after('cancelled_at');
        });
    }

    public function down(): void
    {
        Schema::table('commission_supplements', function (Blueprint $table) {
            $table->dropColumn('refunded_at');
        });
    }
};
