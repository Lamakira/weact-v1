<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Version légère 720p de la vidéo de présentation (lot 3) : nom de fichier seul,
 * à côté de l'original. NULL = pas (encore) de version légère, on sert l'original.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faces', function (Blueprint $table): void {
            $table->string('presentation_video_light')->nullable()->after('presentation_video');
        });
    }

    public function down(): void
    {
        Schema::table('faces', function (Blueprint $table): void {
            $table->dropColumn('presentation_video_light');
        });
    }
};
