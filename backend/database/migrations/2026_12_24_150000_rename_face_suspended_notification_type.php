<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Le champ `type` part au navigateur du Producteur : l'ancien nom lui disait que la Face est suspendue
 * (décision PO 2026-11-12). Seul le type change : ni le texte, ni la date, ni l'état lu. Rejouable.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('notifications')
            ->where('type', 'ugc_face_suspended')
            ->update(['type' => 'ugc_video_not_delivered']);
    }

    public function down(): void
    {
        // Irréversible volontairement : l'ancien type révélait la suspension.
    }
};
