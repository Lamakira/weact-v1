<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vérification par l'admin d'une demande UGC sans preuve de prix (#316, contrat C9). Null : pas de
 * vérification (deals existants, demandes avec preuve). Aucun rattrapage.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['bookings', 'missions'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('price_review_status', 20)->nullable()->index(); // pending | approved | refused
                $table->timestamp('price_reviewed_at')->nullable();
                $table->foreignId('price_reviewed_by')->nullable()->constrained('admins')->nullOnDelete(); // admins.id : un admin n'est pas un compte users (écart au contrat C9)
                $table->text('price_review_note')->nullable(); // motif du refus, 1 000 caractères au plus
            });
        }
    }

    public function down(): void
    {
        foreach (['missions', 'bookings'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropConstrainedForeignId('price_reviewed_by');
                $table->dropIndex(['price_review_status']);
                $table->dropColumn(['price_review_status', 'price_reviewed_at', 'price_review_note']);
            });
        }
    }
};
