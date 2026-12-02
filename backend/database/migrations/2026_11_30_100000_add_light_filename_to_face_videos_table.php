<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Version légère 720p d'une vidéo de portfolio (lot 3) : nom de fichier seul,
 * à côté de l'original. NULL = pas (encore) de version légère, on sert l'original.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('face_videos', function (Blueprint $table): void {
            $table->string('light_filename')->nullable()->after('filename');
        });
    }

    public function down(): void
    {
        Schema::table('face_videos', function (Blueprint $table): void {
            $table->dropColumn('light_filename');
        });
    }
};
