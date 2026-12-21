<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Le Producteur ne doit pas apprendre la suspension d'une Face (décision PO 2026-11-12, #281) :
 * réécrit les notifications et les lignes de portefeuille déjà enregistrées avec l'ancien texte.
 *
 * Idempotent : les nouveaux textes ne correspondent plus aux motifs.
 */
return new class extends Migration
{
    private const CHUNK_SIZE = 200;

    public function up(): void
    {
        DB::table('notifications')
            ->where('type', 'ugc_face_suspended')
            ->chunkById(self::CHUNK_SIZE, function ($notifications): void {
                foreach ($notifications as $notification) {
                    $data = json_decode((string) $notification->data, true);

                    if (! is_array($data) || ! is_string($data['message'] ?? null)) {
                        continue;
                    }

                    if (preg_match('/^La Face n\'a pas livré « (.*) » dans les délais : son compte est suspendu\./us', $data['message'], $m) !== 1) {
                        continue;
                    }

                    $data['message'] = "La vidéo pour « {$m[1]} » n'a pas été livrée dans les délais."
                        .($this->moneyWasReturned((string) ($data['shipment_id'] ?? '')) ? " L'argent dû a été rendu sur votre portefeuille." : '')
                        .' Vous pouvez proposer un remplacement.';

                    DB::table('notifications')
                        ->where('id', $notification->id)
                        ->update(['data' => json_encode($data)]);
                }
            });

        DB::table('wallet_transactions')
            ->where('description', 'Remboursement suite à la suspension de la Face — deal UGC non livré')
            ->update(['description' => 'Remboursement : vidéo UGC non livrée dans les délais']);
    }

    public function down(): void
    {
        // Irréversible volontairement : l'ancien texte révélait la suspension.
    }

    private function moneyWasReturned(string $shipmentUuid): bool
    {
        $shipment = DB::table('shipments')->where('uuid', $shipmentUuid)->first(['owner_type', 'owner_id']);

        return match ($shipment?->owner_type) {
            'App\Models\Booking' => DB::table('escrow_transactions')
                ->where('booking_id', $shipment->owner_id)->where('status', 'refunded')->exists(),
            'App\Models\Candidature' => DB::table('mission_payment_candidatures')
                ->where('candidature_id', $shipment->owner_id)->where('escrow_status', 'refunded')->exists(),
            default => false,
        };
    }
};
