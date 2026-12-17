<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reprise des comptes supprimés avant #300 : leur exclusivité Élite est rendue, leur numéro WhatsApp
 * est effacé du compte et du journal des envois (`wamid` contient le numéro, encodé), et leurs codes de
 * signature jamais utilisés sont retirés.
 *
 * Rejouable. `updated_at` n'est pas touché : il a daté la suppression (migration précédente).
 */
return new class extends Migration
{
    /** Même règle que User::scopeDeletedAccounts. */
    private const DELETED_ACCOUNT = "users.email = CONCAT('deleted_', users.id, '@anonymized.weact.bj')";

    public function up(): void
    {
        DB::table('faces')->whereNotNull('anonymized_at')->where('is_exclusive', true)->update(['is_exclusive' => false]);

        DB::table('users')
            ->whereRaw(self::DELETED_ACCOUNT)
            ->update(['whatsapp_opt_in_at' => null, 'whatsapp_opt_in_number' => null]);

        // Sans compte : l'ancienne suppression par l'admin retirait la ligne `users`, le journal restait.
        DB::table('whatsapp_messages')
            ->where(fn ($q) => $q
                ->whereNull('user_id')
                ->orWhereIn('user_id', DB::table('users')->whereRaw(self::DELETED_ACCOUNT)->select('id')))
            ->update(['to' => '[supprimé]', 'wamid' => null, 'error_message' => null]);

        DB::table('signature_challenges')
            ->whereNull('consumed_at')
            ->whereIn('user_id', DB::table('users')->whereRaw(self::DELETED_ACCOUNT)->select('id'))
            ->delete();
    }

    /** Les numéros effacés ne reviennent pas. */
    public function down(): void {}
};
