<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc\Concerns;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Mission;
use App\Models\MissionPaymentCandidature;
use App\Models\Producer;
use App\Models\Shipment;
use App\Models\User;
use App\Services\FedapayService;
use FedaPay\Transaction;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;

/**
 * Missions UGC telles qu'elles existent en base. Payante : ni commission de publication ni
 * MissionPayment, une entry sans parent par place (44 000 payés, 36 000 bloqués). Produit seul :
 * commission de 2 500 payée à la publication, aucune entry.
 */
trait BuildsPaidUgcMissions
{
    protected User $producerUser;

    protected function setUpProducer(): void
    {
        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => Producer::factory()->create()->id,
            'balance' => 0,
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    protected function paidMission(array $overrides = []): Mission
    {
        return Mission::query()->create([
            'producer_id' => $this->producerUser->userable_id,
            'titre' => 'Appel UGC : coffret karité',
            'description' => 'Montrez le coffret en situation.',
            'profil_recherche' => 'Créatrices',
            'budget' => 40000,
            'date_limite_candidature' => now()->addWeeks(2),
            'nombre_faces_voulu' => 2,
            'type_mission' => 'ugc',
            'genre_voulu' => 'tous',
            'status' => MissionStatus::Published,
            'type_compensation' => 'hybrid',
            'nom_produit' => 'Coffret karité',
            'valeur_produit' => 50000,
            'nombre_videos' => 3,
            'montant_remuneration' => 40000,
            ...$overrides,
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    protected function productMission(array $overrides = []): Mission
    {
        return $this->paidMission([
            'budget' => 0,
            'type_compensation' => 'product',
            'nombre_videos' => 2,
            'montant_remuneration' => null,
            'commission_ugc' => 2500,
            'commission_paid_at' => now()->subDays(10),
            ...$overrides,
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    protected function place(Mission $mission, CandidatureStatus $status, array $overrides = []): Candidature
    {
        $face = Face::factory()->create();
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);

        return Candidature::factory()->create([
            'mission_id' => $mission->id,
            'face_id' => $face->id,
            'status' => $status,
            'confirmed_at' => in_array($status, [CandidatureStatus::Confirmed, CandidatureStatus::InProgress, CandidatureStatus::Completed], true) ? now()->subDay() : null,
            ...$overrides,
        ]);
    }

    protected function entry(Candidature $candidature, EscrowStatus $status = EscrowStatus::Locked): MissionPaymentCandidature
    {
        return MissionPaymentCandidature::query()->create([
            'mission_payment_id' => null,
            'candidature_id' => $candidature->id,
            'face_id' => $candidature->face_id,
            'montant_face_recoit' => 36000,
            'escrow_status' => $status,
            'locked_at' => $status === EscrowStatus::Pending ? null : now()->subDay(),
            'fedapay_transaction_id' => '70'.$candidature->id,
        ]);
    }

    protected function ship(Candidature $candidature, UgcTunnelStatus $status = UgcTunnelStatus::Shipped): Shipment
    {
        return $candidature->shipment()->create([
            'transporteur' => 'Gozem',
            'numero_suivi' => 'GZ-48213',
            'tunnel_status' => $status,
            'shipped_at' => now()->subDays(5),
            'destinataire_nom' => 'Aïcha Dossou',
            'destinataire_ville' => 'Cotonou',
            'destinataire_pays' => 'Bénin',
        ]);
    }

    /** État de toute transaction chez FedaPay ; null = FedaPay injoignable. Jamais lu dans une transaction de base. */
    protected function fedapaySays(?string $status, int $openedHoursAgo = 1): void
    {
        $level = DB::transactionLevel();
        $this->partialMock(FedapayService::class, function (MockInterface $mock) use ($status, $openedHoursAgo, $level): void {
            $mock->shouldReceive('retrieveTransaction')->andReturnUsing(function () use ($status, $openedHoursAgo, $level): Transaction {
                $this->assertSame($level, DB::transactionLevel(), 'FedaPay appelé dans une transaction de base.');
                if ($status === null) {
                    throw new \RuntimeException('FedaPay injoignable');
                }
                $transaction = \Mockery::mock(Transaction::class);
                $transaction->status = $status;
                $transaction->created_at = now()->subHours($openedHoursAgo)->toIso8601String();

                return $transaction;
            });
        });
    }

    protected function balance(): int
    {
        return (int) $this->producerUser->fresh()->balance;
    }
}
