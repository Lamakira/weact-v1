<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Question de valeur et signalement de fiabilité (#317, contrat C7). `shipments.value_answer` : la
 * réponse de la Face à la confirmation de réception ou de passage, null sur un ancien deal. Un
 * « Non » crée un signalement, un seul par envoi, que l'admin classe ; il ne touche jamais à
 * l'argent du deal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->string('value_answer', 10)->nullable(); // yes | no | unknown
        });

        Schema::create('reliability_reports', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shipment_id')->unique()->constrained()->cascadeOnDelete();
            // Le deal (Booking | Candidature), morph manuel comme ugc_disputes.
            $table->string('owner_type');
            $table->unsignedBigInteger('owner_id');
            // Le Producteur visé, toujours users.id (pour une place : missions.producer_id résolu).
            $table->foreignId('producer_user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('declared_value')->nullable();
            $table->string('status', 20)->default('open'); // open | proven | not_proven
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->text('admin_note')->nullable();
            $table->timestamps();

            $table->index(['owner_type', 'owner_id']);
            $table->index(['status', 'created_at']);
            $table->index(['producer_user_id', 'status', 'decided_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reliability_reports');

        Schema::table('shipments', function (Blueprint $table) {
            $table->dropColumn('value_answer');
        });
    }
};
