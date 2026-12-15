<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ugc_disputes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            // Le litige appartient au deal (Booking | Candidature), pas à l'envoi : une prestation
            // n'aura pas d'envoi. Mêmes clés morph que `shipments`.
            $table->string('owner_type');
            $table->unsignedBigInteger('owner_id');
            $table->string('type', 30);
            $table->foreignId('opened_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 40)->nullable();
            $table->text('message')->nullable();
            $table->string('status', 20);
            $table->string('outcome', 20)->nullable();
            $table->text('admin_note')->nullable();
            $table->foreignId('resolved_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            // Crédité PAR la décision (0 compris) ; null tant que le litige n'est pas tranché.
            $table->unsignedInteger('refunded_amount')->nullable();
            // Place de mission rouverte PAR la décision, jusqu'à cette date limite de candidature. Null :
            // pas de place rouverte. Écrit à la décision, car la mission change ensuite.
            $table->date('place_reopened_until')->nullable();
            $table->dateTime('opened_at');
            $table->dateTime('withdrawn_at')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();

            // Un seul litige de chaque type par deal, même retiré.
            $table->unique(['owner_type', 'owner_id', 'type'], 'ugc_disputes_owner_type_unique');
            $table->index(['status', 'opened_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ugc_disputes');
    }
};
