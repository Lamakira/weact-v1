<?php

declare(strict_types=1);

use App\Support\CommissionGivenBackMissionsClosure;
use Illuminate\Database\Migrations\Migration;

/** Reprise des missions UGC rouvertes après le remboursement de leur commission. Rejouable. */
return new class extends Migration
{
    public function up(): void
    {
        CommissionGivenBackMissionsClosure::run();
    }

    public function down(): void
    {
        // Rien à défaire : ces missions ne devaient pas être en ligne.
    }
};
