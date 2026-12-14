<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_outages', function (Blueprint $table) {
            $table->id();
            $table->dateTime('started_at');
            $table->dateTime('detected_at')->nullable();
            $table->dateTime('last_failure_at');
            $table->unsignedInteger('failure_count')->default(0);
            $table->string('last_error')->nullable();
            $table->dateTime('last_reminded_at')->nullable();
            $table->dateTime('resolved_at')->nullable();
            // 1 tant que la panne est ouverte, NULL une fois résolue : l'unicité garantit au plus une ligne ouverte.
            $table->unsignedTinyInteger('open_key')->nullable()->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_outages');
    }
};
