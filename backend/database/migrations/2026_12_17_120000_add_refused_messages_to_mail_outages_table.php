<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('mail_outages', 'refused_messages')) {
            Schema::table('mail_outages', function (Blueprint $table) {
                // Empreintes des messages refusés (jamais d'adresse) : un même e-mail réessayé ne compte qu'une fois.
                $table->json('refused_messages')->nullable()->after('failure_count');
                $table->dateTime('detected_notified_at')->nullable()->after('detected_at');
                $table->dateTime('restored_notified_at')->nullable()->after('resolved_at');
            });
        }

        // Jusqu'ici, chaque panne confirmée et chaque rétablissement étaient annoncés aussitôt.
        DB::table('mail_outages')->update([
            'detected_notified_at' => DB::raw('detected_at'),
            'restored_notified_at' => DB::raw('resolved_at'),
        ]);
    }

    public function down(): void
    {
        Schema::table('mail_outages', function (Blueprint $table) {
            $table->dropColumn(['refused_messages', 'detected_notified_at', 'restored_notified_at']);
        });
    }
};
