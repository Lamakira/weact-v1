<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use App\Models\Candidature;
use App\Models\FinancialEvent;
use App\Models\Notification;
use App\Models\WalletTransaction;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Règlement d'une place de mission UGC rendu au Producteur HORS litige : libellé du portefeuille,
 * audit et notifications de chaque chemin. Le litige passe par le même dénouement avec les siens
 * (AdminUgcDisputeForProducerMissionTest) : ceux-ci ne doivent pas changer.
 */
class UgcFreedPlaceRefundMessagesTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->setUpDisputeParties();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function releases(): array
    {
        return [
            'libérée par le Producteur' => ['producer', 'producer_released'],
            'refusée par la Face' => ['face', 'ugc_face_declined'],
            'jamais reconfirmée' => ['sweep', 'reconfirm_window_expired'],
        ];
    }

    #[DataProvider('releases')]
    public function test_a_freed_place_keeps_its_wallet_label_its_audit_and_its_two_notifications(string $by, string $reason): void
    {
        $candidature = $this->acceptedPlace(paid: true);
        $mission = $candidature->mission;

        $this->free($candidature, $by);

        $this->assertSame(CandidatureStatus::Cancelled, $candidature->fresh()->status);
        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
        $this->assertRefunded($candidature, $reason);
        $this->assertEquals([
            [$this->faceUser->id, 'mission_candidature_slot_released', [
                'message' => 'Votre place sur la mission a été libérée.',
                'mission_id' => $mission->id,
                'candidature_id' => $candidature->id,
                'url' => "/face/missions/{$mission->uuid}",
                'reason' => $reason,
            ]],
            [$this->producerUser->id, 'mission_candidature_refunded', [
                'message' => 'Le règlement séquestré vous a été remboursé.',
                'mission_id' => $mission->id,
                'candidature_id' => $candidature->id,
                'montant' => 36000,
                'reason' => $reason,
            ]],
        ], $this->notifications());
    }

    /** Même ordre que la décision d'un litige : candidature, mission, séquestre, portefeuille. */
    #[DataProvider('releases')]
    public function test_a_freed_place_locks_its_mission_before_moving_money(string $by): void
    {
        $candidature = $this->acceptedPlace(paid: true);
        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            $locked = preg_match('/^select .* from `(\\w+)`.* for update$/s', $query->sql, $table) === 1
                || preg_match('/^update `(users)` set `balance`/', $query->sql, $table) === 1;
            if ($locked) {
                $locks[$table[1]] ??= true;
            }
        });

        $this->free($candidature, $by);

        $this->assertSame(
            ['candidatures', 'missions', 'mission_payment_candidatures', 'users'],
            array_values(array_intersect(array_keys($locks), ['candidatures', 'missions', 'mission_payment_candidatures', 'users'])),
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function productOnlyReleases(): array
    {
        return ['libérée par le Producteur' => ['producer', 'producer_released'], 'jamais reconfirmée' => ['sweep', 'reconfirm_window_expired']];
    }

    #[DataProvider('productOnlyReleases')]
    public function test_a_freed_product_only_place_still_tells_the_face_and_moves_no_money(string $by, string $reason): void
    {
        $candidature = $this->acceptedPlace(paid: false);

        $this->free($candidature, $by);

        $this->assertSame(CandidatureStatus::Cancelled, $candidature->fresh()->status);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('financial_events', 0);
        $this->assertSame(
            [[$this->faceUser->id, 'mission_candidature_slot_released', $reason]],
            array_map(fn (array $n): array => [$n[0], $n[1], $n[2]['reason']], $this->notifications()),
        );
    }

    public function test_the_other_refunds_of_a_place_have_their_label_and_audit(): void
    {
        $suspended = $this->makeReceivedDeal('paid_mission', ['recu_le' => now()->subDays(30)]);
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertRefunded($suspended, 'ugc_suspension', label: 'Remboursement : vidéo UGC non livrée dans les délais');

        WalletTransaction::query()->delete();
        FinancialEvent::query()->delete();
        $deleted = $this->acceptedPlace(paid: true);
        $deleted->mission->update(['status' => MissionStatus::Published]);
        $entryId = $deleted->paymentEntry->id;
        $this->actingAs($this->producerUser)->deleteJson("/api/v1/producer/missions/{$deleted->mission->uuid}")->assertSuccessful();
        $this->assertRefunded($deleted, 'mission_deleted', $entryId);
    }

    /** Candidature acceptée il y a 9 jours, seule place d'une mission pleine et fermée. */
    private function acceptedPlace(bool $paid): Candidature
    {
        $candidature = $this->makeUgcMissionDeal(paid: $paid);
        $candidature->update(['status' => CandidatureStatus::Accepted]);
        $candidature->mission->update(['nombre_faces_voulu' => 1, 'status' => MissionStatus::Closed]);

        return $candidature;
    }

    private function free(Candidature $candidature, string $by): void
    {
        match ($by) {
            'producer' => $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$candidature->uuid}/release")->assertOk(),
            'face' => $this->actingAs($this->faceUser)->postJson("/api/v1/face/candidatures/{$candidature->uuid}/cancel")->assertOk(),
            default => $this->artisan('ugc:expire-unreconfirmed-candidatures')->assertSuccessful(),
        };
    }

    private function assertRefunded(
        Candidature $candidature,
        string $reason,
        ?int $entryId = null,
        string $label = 'Mission : remboursement absence Face — Appel UGC : coffret karité',
    ): void {
        $credit = WalletTransaction::query()->sole();
        $this->assertSame(
            [$this->producerUser->id, null, 'credit', 36000, $label],
            [$credit->user_id, $credit->booking_id, $credit->type, $credit->amount, $credit->description],
        );

        $event = FinancialEvent::query()->sole();
        $this->assertSame(['refund', 36000], [$event->type->value, $event->amount]);
        $this->assertEquals([
            'mission_payment_candidature_id' => $entryId ?? $candidature->paymentEntry()->firstOrFail()->id,
            'mission_payment_id' => null,
            'face_id' => $this->face->id,
            'reason' => $reason,
            'refund_percentage' => 100,
        ], $event->metadata);
    }

    /**
     * @return list<array{0: int, 1: string, 2: array<string, mixed>}>
     */
    private function notifications(): array
    {
        return Notification::query()->orderBy('id')->get()
            ->map(fn (Notification $n): array => [$n->user_id, $n->type, $n->data])
            ->all();
    }
}
