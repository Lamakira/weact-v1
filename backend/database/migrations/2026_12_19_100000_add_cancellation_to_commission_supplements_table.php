<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Annulation d'un complément de commission. Par l'admin : date, auteur et note (obligatoire). Par le
 * remboursement de la commission du deal : la date seule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commission_supplements', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable()->after('paid_at');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')->constrained('admins')->nullOnDelete();
            $table->text('cancel_note')->nullable()->after('cancelled_by');
        });

        // Déjà annulés, tous par un remboursement : leur dernière écriture est l'annulation.
        DB::table('commission_supplements')
            ->where('status', 'cancelled')
            ->update(['cancelled_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('commission_supplements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['cancelled_at', 'cancel_note']);
        });
    }
};
