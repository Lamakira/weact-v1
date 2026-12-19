<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sanctions de fiabilité (#318, contrat C10). `reliability_reports.actual_value` : la valeur réelle
 * constatée par l'admin quand il classe un écart prouvé. `commission_supplements` : le complément de
 * commission dû après une sous-déclaration prouvée, payé par FedaPay ; tant qu'il est impayé, le
 * Producteur ne crée aucun nouvel UGC.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reliability_reports', function (Blueprint $table) {
            $table->unsignedInteger('actual_value')->nullable()->after('declared_value');
        });

        Schema::create('commission_supplements', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('reliability_report_id')->unique()->constrained()->cascadeOnDelete();
            // Le Producteur qui doit le complément, toujours users.id.
            $table->foreignId('producer_user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('amount');
            $table->string('status', 20)->default('pending'); // pending | paid | cancelled
            $table->string('fedapay_transaction_id')->nullable()->index();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['producer_user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_supplements');

        Schema::table('reliability_reports', function (Blueprint $table) {
            $table->dropColumn('actual_value');
        });
    }
};
