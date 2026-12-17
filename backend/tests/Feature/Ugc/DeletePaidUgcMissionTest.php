<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\MissionPaymentCandidature;
use App\Services\PlatformRevenueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPaidUgcMissions;
use Tests\Feature\Ugc\Concerns\DispatchesFedapayWebhooks;
use Tests\TestCase;

/**
 * Mission UGC sur laquelle le Producteur a payé : jamais supprimable, même remboursée (#299).
 * L'effacer faisait disparaître la part de WeAct des revenus.
 */
class DeletePaidUgcMissionTest extends TestCase
{
    use BuildsPaidUgcMissions;
    use DispatchesFedapayWebhooks;
    use RefreshDatabase;

    private const ALREADY_PAID = "Vous avez déjà payé sur cette mission\u{00A0}: elle ne peut plus être supprimée. Vous pouvez la clôturer pour ne plus recevoir de candidatures.";

    private const PAYMENT_OPEN = 'Un paiement est en cours sur cette mission. Attendez son résultat avant de la supprimer.';

    private const UNREACHABLE = "Impossible de vérifier un paiement en cours auprès de FedaPay\u{00A0}: réessayez dans quelques minutes.";

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProducer();
    }

    /** @return array<string, array{0: EscrowStatus, 1: CandidatureStatus}> */
    public static function paidPlaces(): array
    {
        return [
            'bloquée' => [EscrowStatus::Locked, CandidatureStatus::Confirmed],
            'versée' => [EscrowStatus::Released, CandidatureStatus::Completed],
            'remboursée' => [EscrowStatus::Refunded, CandidatureStatus::Cancelled],
        ];
    }

    #[DataProvider('paidPlaces')]
    public function test_a_mission_with_a_paid_place_is_not_deletable(EscrowStatus $escrow, CandidatureStatus $status): void
    {
        $mission = $this->paidMission();
        $entry = $this->entry($this->place($mission, $status), $escrow);
        $revenue = app(PlatformRevenueService::class)->fromMissions();

        $this->assertRefused($this->deleteMission($mission), $mission, self::ALREADY_PAID);

        $this->assertSame($escrow, $entry->fresh()->escrow_status);
        $this->assertSame($status, $entry->candidature()->first()->status);
        $this->assertSame($revenue, app(PlatformRevenueService::class)->fromMissions());
        $this->assertSame(8000, $revenue);
        $this->assertNoMoneyMoved();
    }

    /** @return array<string, array{0: bool}> */
    public static function commissions(): array
    {
        return ['gardée' => [false], 'rendue' => [true]];
    }

    #[DataProvider('commissions')]
    public function test_a_product_only_mission_whose_commission_was_paid_is_not_deletable(bool $refunded): void
    {
        $mission = $this->productMission(['commission_refunded_at' => $refunded ? now() : null]);

        $this->assertRefused($this->deleteMission($mission), $mission, self::ALREADY_PAID);
        $this->assertNoMoneyMoved();
    }

    public function test_a_published_paid_formula_mission_without_any_payment_stays_deletable(): void
    {
        $mission = $this->paidMission();
        $this->place($mission, CandidatureStatus::Pending);

        $this->deleteMission($mission)->assertOk();

        $this->assertModelMissing($mission);
        $this->assertNoMoneyMoved();
    }

    /** @return array<string, array{0: string|null, 1: int, 2: string}> */
    public static function blockingPayments(): array
    {
        return [
            'ouvert depuis une heure' => ['pending', 1, self::PAYMENT_OPEN],
            'approuvé, pas encore enregistré' => ['approved', 30, self::PAYMENT_OPEN],
            'transféré, pas encore enregistré' => ['transferred', 30, self::PAYMENT_OPEN],
            'FedaPay injoignable' => [null, 1, self::UNREACHABLE],
        ];
    }

    #[DataProvider('blockingPayments')]
    public function test_an_open_place_payment_blocks_the_deletion(?string $status, int $hours, string $message): void
    {
        $mission = $this->paidMission();
        $entry = $this->entry($this->place($mission, CandidatureStatus::Pending), EscrowStatus::Pending);
        // Une place ancienne ne dit rien du paiement quand FedaPay ne répond pas.
        MissionPaymentCandidature::query()->whereKey($entry->id)->update(['created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)]);
        $this->fedapaySays($status, $hours);

        $this->assertRefused($this->deleteMission($mission), $mission, $message);

        $this->assertSame(EscrowStatus::Pending, $entry->fresh()->escrow_status);
        $this->assertNoMoneyMoved();
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function deadPayments(): array
    {
        return [
            'refusé' => ['declined', 1],
            'annulé' => ['canceled', 1],
            'expiré' => ['expired', 1],
            'abandonné' => ['pending', 25],
        ];
    }

    #[DataProvider('deadPayments')]
    public function test_a_dead_place_payment_no_longer_blocks_and_a_late_approval_is_given_back(string $status, int $hours): void
    {
        $mission = $this->paidMission();
        $entry = $this->entry($this->place($mission, CandidatureStatus::Pending), EscrowStatus::Pending);
        $this->fedapaySays($status, $hours);

        $this->deleteMission($mission)->assertOk();

        $this->assertModelMissing($mission);
        $this->assertModelMissing($entry);
        $this->assertDatabaseHas('financial_events', ['type' => 'payment_detached', 'fedapay_ref' => $entry->fedapay_transaction_id]);
        $this->assertSame(0, $this->balance());

        $this->dispatchWebhook('transaction.approved', (int) $entry->fedapay_transaction_id, 'ref_late', 'approved', 44000);
        $this->dispatchWebhook('transaction.approved', (int) $entry->fedapay_transaction_id, 'ref_late', 'approved', 44000);

        $this->assertSame(44000, $this->balance(), 'Le paiement tardif est rendu en entier, une seule fois.');
    }

    public function test_the_open_payment_of_a_cancelled_candidature_is_checked_too(): void
    {
        $mission = $this->paidMission();
        $this->entry($this->place($mission, CandidatureStatus::Cancelled), EscrowStatus::Pending);
        $this->fedapaySays('pending', 1);

        $this->assertRefused($this->deleteMission($mission), $mission, self::PAYMENT_OPEN);
    }

    public function test_the_abandoned_payment_of_a_cancelled_candidature_is_detached_too(): void
    {
        $mission = $this->paidMission();
        $entry = $this->entry($this->place($mission, CandidatureStatus::Cancelled), EscrowStatus::Pending);
        $this->fedapaySays('pending', 25);

        $this->deleteMission($mission)->assertOk();
        $this->assertDatabaseHas('financial_events', ['type' => 'payment_detached', 'fedapay_ref' => $entry->fedapay_transaction_id]);
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function deletability(): array
    {
        return [
            'payante, aucun paiement' => ['free', true],
            'payante, paiement ouvert' => ['open_payment', true],
            'payante, place bloquée' => ['locked', false],
            'payante, place remboursée' => ['refunded', false],
            'produit seul, commission payée' => ['commission', false],
            'produit envoyé' => ['shipped', false],
            'litige ouvert' => ['dispute', false],
            'clôturée' => ['closed', false],
            'classique publiée' => ['classic', true],
            'brouillon' => ['draft', true],
        ];
    }

    #[DataProvider('deletability')]
    public function test_the_button_follows_what_the_server_would_do(string $case, bool $expected): void
    {
        $mission = $this->missionFor($case);
        $this->fedapaySays('pending', 25);

        $this->actingAs($this->producerUser)->getJson('/api/v1/producer/missions')
            ->assertOk()->assertJsonPath('data.0.can_delete', $expected);
        $this->getJson("/api/v1/producer/missions/{$mission->uuid}")
            ->assertOk()->assertJsonPath('data.can_delete', $expected);

        $this->assertSame($expected, $this->deleteMission($mission)->isOk());
    }

    public function test_the_list_does_not_query_per_mission(): void
    {
        $this->missionFor('locked');
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->producerUser)->getJson('/api/v1/producer/missions')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $small = $count();
        foreach (['locked', 'commission', 'shipped', 'dispute', 'free', 'open_payment'] as $case) {
            $this->missionFor($case);
        }

        $this->assertSame($small, $count());
    }

    private function missionFor(string $case): Mission
    {
        if (in_array($case, ['classic', 'draft'], true)) {
            return Mission::factory()->create([
                'producer_id' => $this->producerUser->userable_id,
                'status' => $case === 'draft' ? MissionStatus::Draft : MissionStatus::Published,
            ]);
        }
        if ($case === 'commission') {
            return $this->productMission();
        }

        $mission = $this->paidMission(['status' => $case === 'closed' ? MissionStatus::Closed : MissionStatus::Published]);
        match ($case) {
            'open_payment' => $this->entry($this->place($mission, CandidatureStatus::Pending), EscrowStatus::Pending),
            'locked' => $this->entry($this->place($mission, CandidatureStatus::Confirmed)),
            'refunded' => $this->entry($this->place($mission, CandidatureStatus::Cancelled), EscrowStatus::Refunded),
            'shipped' => $this->ship($this->place($mission, CandidatureStatus::Confirmed)),
            'dispute' => $this->openDispute($mission),
            default => null,
        };

        return $mission;
    }

    private function openDispute(Mission $mission): void
    {
        $deal = $this->place($mission, CandidatureStatus::Cancelled);
        $this->ship($deal, UgcTunnelStatus::Received);
        $deal->ugcDisputes()->create([
            'type' => UgcDisputeType::ProductNotReceived,
            'opened_by_user_id' => $this->producerUser->id,
            'message' => 'Rien reçu.',
            'status' => UgcDisputeStatus::Open,
            'opened_at' => now(),
        ]);
    }

    private function deleteMission(Mission $mission): TestResponse
    {
        return $this->actingAs($this->producerUser)->deleteJson("/api/v1/producer/missions/{$mission->uuid}");
    }

    private function assertRefused(TestResponse $response, Mission $mission, string $message): void
    {
        $response->assertUnprocessable()->assertJsonPath('error.details.mission.0', $message);
        $this->assertModelExists($mission);
        $this->assertDatabaseMissing('notifications', ['type' => 'mission_deleted_candidature_cancelled']);
    }

    private function assertNoMoneyMoved(): void
    {
        $this->assertSame(0, $this->balance());
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertSame(0, FinancialEvent::query()->count());
    }
}
