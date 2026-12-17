<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Les comptes déjà supprimés s'affichaient « Supprimé Utilisateur » : même nom que les suivants,
 * « Utilisateur supprimé » (AccountErasure). Un compte vivant n'est jamais touché.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('faces')->whereNotNull('anonymized_at')->where('nom', 'Utilisateur')->where('prenom', 'Supprimé')
            ->update(['prenom' => 'Utilisateur', 'nom' => 'supprimé']);

        DB::table('producers')->whereNotNull('anonymized_at')->where('last_name', 'Supprimé')
            ->update(['last_name' => 'supprimé']);
    }

    public function down(): void
    {
        // Rien à défaire : seul un nom d'affichage sans identité a changé.
    }
};
