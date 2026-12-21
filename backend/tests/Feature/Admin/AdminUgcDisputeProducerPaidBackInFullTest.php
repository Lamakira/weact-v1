<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\CommissionSupplement;
use App\Models\FinancialEvent;
use App\Models\Notification;
use App\Models\ReliabilityReport;
use App\Models\UgcDispute;
use App\Models\WalletTransaction;
use App\Services\PlatformRevenueService;
use App\Services\Ugc\UgcRefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Booking UGC payant, litige du Producteur gagné (décision du PO du 2026-12-19) : il récupère tout ce
 * qu'il a payé, commission comprise, que la Face soit suspendue ou non. Référence : 44 000 payés,
 * séquestre 36 000, commission 8 000.
 */
class AdminUgcDisputeProducerPaidBackInFullTest extends TestCase
{
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-28 10:00:00');
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
    }

    /**
     * @return array<string, array{0: string, 1: UgcDisputeType, 2: bool, 3: int}>
     */
    public static function wonDisputes(): array
    {
        return [
            'produit, Face non suspendue' => ['product', UgcDisputeType::ReceptionContested, false, 44000],
            'produit, Face suspendue' => ['product', UgcDisputeType::ReceptionContested, true, 8000],
            'prestation, Face non suspendue' => ['prestation', UgcDisputeType::FalseVisitConfirmation, false, 44000],
            'prestation, Face suspendue' => ['prestation', UgcDisputeType::FalseVisitConfirmation, true, 8000],
        ];
    }

    #[DataProvider('wonDisputes')]
    public function test_the_producer_ends_with_everything_he_paid(string $kind, UgcDisputeType $type, bool $suspended, int $returned): void
    {
        [$deal, $dispute] = $this->disputedDeal($kind, $type, $suspended);

        $option = $this->producerOption($dispute);
        $this->assertSame($returned, $option['refund_amount']);
        $this->resolve($dispute, expectedRefund: $returned)->assertOk();

        $this->assertDecided($dispute, refunded: $returned);
        $this->assertBalances(producer: 44000, face: 0);
        $this->assertDatabaseHas('bookings', [
            'id' => $deal->id,
            'status' => 'cancelled_by_face',
            'commission_refund_requested_at' => now(),
            'commission_refunded_at' => now(),
            'commission_refund_reason' => 'dispute_for_producer',
        ]);
        $this->assertSame(UgcTunnelStatus::ClosedByDispute, $deal->shipment()->first()->tunnel_status);
        // Deux mouvements, une seule fois chacun : la part de la Face, puis la commission.
        $this->assertSame([36000, 8000], $this->amounts(WalletTransaction::query()->where('booking_id', $deal->id)));
        $this->assertSame([36000, 8000], $this->amounts(FinancialEvent::query()->where('booking_id', $deal->id)->where('type', 'refund')));
        $commission = FinancialEvent::query()->latest('id')->firstOrFail();
        $this->assertSame(['ugc_dispute', $dispute->id], [$commission->metadata['kind'], $commission->metadata['ugc_dispute_id']]);
        $this->assertSame(0, app(PlatformRevenueService::class)->fromBookings());
        $this->assertDatabaseMissing('notifications', ['type' => 'ugc_commission_refunded']);
    }

    #[DataProvider('wonDisputes')]
    public function test_nothing_more_moves_afterwards(string $kind, UgcDisputeType $type, bool $suspended, int $returned): void
    {
        [$deal, $dispute] = $this->disputedDeal($kind, $type, $suspended);
        $this->resolve($dispute, expectedRefund: $returned)->assertOk();
        $before = $this->moneyAndStates($deal);

        $this->travel(8)->days();
        foreach (range(1, 2) as $ignored) {
            $this->artisan('ugc:enforce-suspensions')->assertSuccessful();
            $this->artisan('ugc:process-deadlines')->assertSuccessful();
        }
        $this->resolve($dispute, expectedRefund: $returned)->assertConflict();

        $this->assertSame($before, $this->moneyAndStates($deal));
    }

    #[DataProvider('wonDisputes')]
    public function test_the_producer_reads_the_same_amounts(string $kind, UgcDisputeType $type, bool $suspended, int $returned): void
    {
        [$deal, $dispute] = $this->disputedDeal($kind, $type, $suspended);
        $this->resolve($dispute, expectedRefund: $returned)->assertOk();

        $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonPath('data.ugc_dispute.disputes.0.amounts', [
                'refunded' => $returned,
                'already_refunded' => 44000 - $returned,
                'kept' => 0,
                'paid' => 44000,
            ]);
        $message = str_replace(["\u{00A0}", "\u{202F}"], ' ', (string) Notification::query()
            ->where('user_id', $this->producerUser->id)->where('type', 'ugc_dispute_resolved')->sole()->data['message']);
        $this->assertStringContainsString($suspended
            ? '8 000 F CFA ont été crédités sur votre portefeuille. Les 36 000 F CFA vous avaient déjà été rendus.'
            : '44 000 F CFA ont été crédités sur votre portefeuille.', $message);
        $this->assertStringNotContainsString('WeAct garde', $message);
    }

    public function test_the_admin_reads_that_the_commission_is_returned_too(): void
    {
        [, $dispute] = $this->disputedDeal('product', UgcDisputeType::ReceptionContested, suspended: false);

        $option = $this->readable($this->producerOption($dispute));

        $this->assertSame([
            ['closed', null, 'Deal clos par litige'],
            ['wallet', '44 000 F CFA', 'rendus à Nala Cosmétiques'],
        ], $option['summary']);
        $this->assertSame([
            ['closed', null, 'Le deal est clos. Aïcha Dossou ne livre plus de vidéo.'],
            ['wallet', '44 000 F CFA', 'sont crédités sur le portefeuille de Nala Cosmétiques : tout ce qu\'il a payé, commission comprise.'],
            ['person', null, "Aïcha Dossou n'est pas suspendue."],
        ], $option['confirm']['consequences']);
        $this->assertSame('Clore et rendre 44 000 F CFA', $option['confirm']['submit_label']);
    }

    public function test_the_admin_reads_what_the_suspension_already_returned(): void
    {
        [, $dispute] = $this->disputedDeal('product', UgcDisputeType::ReceptionContested, suspended: true);

        $option = $this->readable($this->producerOption($dispute));

        $this->assertSame([
            ['closed', null, 'Deal clos par litige'],
            ['wallet', '8 000 F CFA', 'de commission rendus à Nala Cosmétiques, en plus des 36 000 F CFA déjà rendus'],
        ], $option['summary']);
        $this->assertSame([
            ['closed', null, 'Le deal est clos. Aïcha Dossou ne livre plus de vidéo.'],
            ['wallet', '8 000 F CFA', 'de commission sont crédités sur le portefeuille de Nala Cosmétiques.'],
            ['wallet', null, "Les 36 000 F CFA ont déjà été rendus le 28 décembre 2026, à la suspension d'Aïcha Dossou."],
            ['person', null, "La suspension en cours n'est pas levée."],
        ], $option['confirm']['consequences']);
        $this->assertSame('Clore et rendre 8 000 F CFA', $option['confirm']['submit_label']);
    }

    /** Raison à la Face, deal suspendu : la décision ne rend rien, mais l'admin lit ce qui suivra. */
    #[DataProvider('suspendedDealsWonByTheFace')]
    public function test_the_admin_reads_what_follows_a_suspended_deal_that_the_face_wins(string $form, UgcDisputeType $type, string $next): void
    {
        $deal = $form === 'paid_prestation' ? $this->overduePrestation() : $this->overdueProduct($form);
        $dispute = $this->makeDispute($deal, $type);
        $this->suspendFace($deal);

        $option = $this->readable($this->option('favor_face', $dispute));

        $this->assertSame([
            ['check', null, 'Le deal reste suspendu'],
            ['wallet', null, 'Aucun mouvement d\'argent avec cette décision'],
        ], $option['summary']);
        $this->assertSame([
            ['check', null, 'Le deal reste suspendu : la suspension en cours n\'est pas levée.'],
            ['wallet', null, 'Aucun mouvement d\'argent avec cette décision.'],
            ['clock', null, $next],
        ], $option['confirm']['consequences']);
    }

    /**
     * @return array<string, array{0: string, 1: UgcDisputeType, 2: string}>
     */
    public static function suspendedDealsWonByTheFace(): array
    {
        $booking = 'Si Aïcha Dossou ne reprend pas le deal avant la fin de sa fenêtre de reprise, le booking sera clos et la commission de %s sera rendue à Nala Cosmétiques.';
        $mission = 'Si Aïcha Dossou ne reprend pas le deal avant la fin de sa fenêtre de reprise, sa place sera libérée, sans mouvement d\'argent.';

        return [
            'booking payant' => ['paid_booking', UgcDisputeType::ReceptionContested, sprintf($booking, '8 000 F CFA')],
            'booking produit seul' => ['product_booking', UgcDisputeType::ReceptionContested, sprintf($booking, '3 000 F CFA')],
            'prestation payante' => ['paid_prestation', UgcDisputeType::FalseVisitConfirmation, sprintf($booking, '8 000 F CFA')],
            'mission payante' => ['paid_mission', UgcDisputeType::ReceptionContested, $mission],
            'mission produit seul' => ['product_mission', UgcDisputeType::ReceptionContested, $mission],
        ];
    }

    /** Litige tranché après la fenêtre de reprise : l'admin ne lit plus qu'une reprise est possible. */
    #[DataProvider('resumeWindowsOver')]
    public function test_the_admin_reads_that_the_resume_window_is_over(string $form, string $next): void
    {
        $deal = $this->overdueProduct($form);
        $dispute = $this->makeDispute($deal, UgcDisputeType::ReceptionContested);
        $this->suspendFace($deal);
        $this->travel(8)->days();

        $option = $this->readable($this->option('favor_face', $dispute));

        $this->assertSame(['clock', null, $next], $option['confirm']['consequences'][2]);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function resumeWindowsOver(): array
    {
        return [
            'booking payant' => ['paid_booking', 'La fenêtre de reprise est finie : le booking sera clos et la commission de 8 000 F CFA sera rendue à Nala Cosmétiques.'],
            'mission payante' => ['paid_mission', 'La fenêtre de reprise est finie : la place sera libérée, sans mouvement d\'argent.'],
        ];
    }

    /** Clos avant ce correctif : la part de la Face rendue, la commission gardée. Rien ne bouge, rien ne se relit autrement. */
    public function test_a_deal_closed_before_the_rule_is_left_as_it_is(): void
    {
        $deal = $this->overdueProduct('paid_booking');
        $this->makeDispute($deal, attributes: [
            'status' => 'resolved', 'outcome' => 'favor_producer', 'refunded_amount' => 36000, 'resolved_at' => now()->subDay(),
        ]);
        $deal->escrowTransaction()->update(['status' => 'refunded', 'refunded_at' => now()->subDay()]);
        $deal->shipment()->update(['tunnel_status' => UgcTunnelStatus::ClosedByDispute->value]);
        $deal->update(['status' => 'cancelled_by_face']);
        $before = $this->moneyAndStates($deal);

        $this->travel(8)->days();
        foreach (['ugc:enforce-suspensions', 'ugc:process-deadlines', 'ugc:expire-unaccepted-deals'] as $command) {
            $this->artisan($command)->assertSuccessful();
        }

        $this->assertSame($before, $this->moneyAndStates($deal));
        $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonPath('data.ugc_dispute.disputes.0.amounts', [
                'refunded' => 36000, 'already_refunded' => 0, 'kept' => 8000, 'paid' => 44000,
            ]);
    }

    /** Commission jamais encaissée : la décision est refusée, jamais close avec un montant partiel. */
    public function test_a_commission_never_collected_blocks_the_decision(): void
    {
        [$deal, $dispute] = $this->disputedDeal('product', UgcDisputeType::ReceptionContested, suspended: true);
        $deal->update(['commission_paid_at' => null]);

        $this->assertStringStartsWith(
            'La commission de ce booking n\'est pas enregistrée comme payée.',
            (string) $this->producerOption($dispute)['blocked_reason'],
        );
        $this->resolve($dispute, expectedRefund: 0)->assertUnprocessable();
        $this->assertBalances(producer: 36000, face: 0);
    }

    /** Filet : aucun complément n'est créé aujourd'hui sur un booking payant, mais un complément dû ne survivrait pas. */
    public function test_a_due_supplement_is_cancelled_with_the_commission(): void
    {
        [$deal, $dispute] = $this->disputedDeal('product', UgcDisputeType::ReceptionContested, suspended: false);
        $report = new ReliabilityReport(['producer_user_id' => $this->producerUser->id, 'status' => 'proven', 'decided_at' => now()]);
        $report->owner()->associate($deal);
        $report->save();
        $supplement = CommissionSupplement::query()->create([
            'reliability_report_id' => $report->id, 'producer_user_id' => $this->producerUser->id, 'amount' => 3500, 'status' => 'pending',
        ]);

        $this->resolve($dispute, expectedRefund: 44000)->assertOk();

        $this->assertSame('cancelled', $supplement->fresh()->status->value);
    }

    /** Décision du PO du 2026-12-21 : la commission rendue, le complément payé l'est aussi, une fois, hors booking. */
    public function test_a_paid_supplement_is_refunded_with_the_commission(): void
    {
        [$deal, $dispute] = $this->disputedDeal('product', UgcDisputeType::ReceptionContested, suspended: false);
        $supplement = $this->supplementOn($deal, 'paid');

        $this->resolve($dispute, expectedRefund: 44000)->assertOk();

        $this->assertDecided($dispute, refunded: 44000);
        $this->assertBalances(producer: 44000 + 3500, face: 0);
        $this->assertSupplementRefunded($supplement);
        // Les mouvements du booking ne changent pas.
        $this->assertSame([36000, 8000], $this->amounts(WalletTransaction::query()->where('booking_id', $deal->id)));
        $this->assertSame([36000, 8000], $this->amounts(FinancialEvent::query()->where('booking_id', $deal->id)->where('type', 'refund')));

        // Un second règlement ne rend rien.
        DB::transaction(fn () => $this->assertSame(0, app(UgcRefundService::class)
            ->settleDisputeOnPaidBooking(Booking::query()->lockForUpdate()->findOrFail($deal->id), $dispute->id)));
        $this->resolve($dispute, expectedRefund: 44000)->assertConflict();
        $this->assertBalances(producer: 44000 + 3500, face: 0);
        $this->assertSupplementRefunded($supplement);
    }

    /** Booking produit seul : commission et complément rendus, WeAct ne garde rien de ce booking. */
    public function test_a_product_only_booking_paid_back_with_its_supplement_leaves_no_revenue(): void
    {
        $deal = $this->overdueProduct('product_booking');
        $dispute = $this->makeDispute($deal, UgcDisputeType::ReceptionContested);
        $supplement = $this->supplementOn($deal, 'paid');
        $revenue = app(PlatformRevenueService::class);
        $this->assertSame(3500, $revenue->fromBookings());

        $this->resolve($dispute, expectedRefund: 3000)->assertOk();

        $this->assertBalances(producer: 3000 + 3500, face: 0);
        $this->assertSupplementRefunded($supplement);
        $this->assertSame(0, $revenue->fromBookings());
    }

    /** Un complément encore dû est seulement annulé : rien n'est crédité pour lui. */
    public function test_a_pending_supplement_is_cancelled_not_refunded(): void
    {
        $deal = $this->overdueProduct('product_booking');
        $dispute = $this->makeDispute($deal, UgcDisputeType::ReceptionContested);
        $supplement = $this->supplementOn($deal, 'pending');

        $this->resolve($dispute, expectedRefund: 3000)->assertOk();

        $this->assertBalances(producer: 3000, face: 0);
        $fresh = $supplement->fresh();
        $this->assertSame(['cancelled', null], [$fresh->status->value, $fresh->refunded_at]);
        $this->assertSame(0, FinancialEvent::query()->where('idempotency_key', 'commission_supplement_refund:'.$supplement->id)->count());
        $this->assertDatabaseMissing('notifications', ['type' => 'ugc_commission_supplement_refunded']);
    }

    public function test_the_admin_reads_that_the_paid_supplement_is_returned_too(): void
    {
        [, $dispute] = $this->disputedDeal('product', UgcDisputeType::ReceptionContested, suspended: false);
        $this->supplementOn(Booking::query()->findOrFail($dispute->owner_id), 'paid');

        $option = $this->readable($this->producerOption($dispute));

        $this->assertSame([
            ['closed', null, 'Deal clos par litige'],
            ['wallet', '44 000 F CFA', 'rendus à Nala Cosmétiques'],
        ], $option['summary']);
        $this->assertSame([
            ['closed', null, 'Le deal est clos. Aïcha Dossou ne livre plus de vidéo.'],
            ['wallet', '44 000 F CFA', 'sont crédités sur le portefeuille de Nala Cosmétiques : tout ce qu\'il a payé, commission comprise.'],
            ['wallet', null, 'Le complément de commission payé (3 500 F CFA) lui est aussi rendu.'],
            ['person', null, "Aïcha Dossou n'est pas suspendue."],
        ], $option['confirm']['consequences']);
        $this->assertSame(44000, $option['refund_amount']);
    }

    /** Complément dû, ou raison à la Face sur un booking payant (la commission est gardée) : pas de ligne. */
    public function test_the_admin_reads_no_supplement_line_when_none_is_returned(): void
    {
        [$deal, $dispute] = $this->disputedDeal('product', UgcDisputeType::ProductDamaged, suspended: false);
        $supplement = $this->supplementOn($deal, 'paid');

        $line = 'Le complément de commission payé (3 500 F CFA) lui est aussi rendu.';

        $faceWins = $this->readable($this->option('favor_face', $dispute));
        $this->assertNotContains($line, array_column($faceWins['confirm']['consequences'], 2));

        [$other, $otherDispute] = $this->disputedDeal('product', UgcDisputeType::ReceptionContested, suspended: false);
        $this->supplementOn($other, 'pending');
        $producerWins = $this->readable($this->producerOption($otherDispute));
        $this->assertNotContains($line, array_column($producerWins['confirm']['consequences'], 2));
        $this->assertSame('paid', $supplement->fresh()->status->value);
    }

    /** Deal suspendu, raison à la Face : la commission sera rendue à la fin de la fenêtre, le complément payé aussi. */
    public function test_the_admin_reads_that_the_paid_supplement_follows_the_commission_after_the_resume_window(): void
    {
        $deal = $this->overdueProduct('product_booking');
        $dispute = $this->makeDispute($deal, UgcDisputeType::ReceptionContested);
        $this->suspendFace($deal);
        $this->supplementOn($deal, 'paid');

        $option = $this->readable($this->option('favor_face', $dispute));

        $this->assertSame([
            ['check', null, 'Le deal reste suspendu : la suspension en cours n\'est pas levée.'],
            ['wallet', null, 'Aucun mouvement d\'argent avec cette décision.'],
            ['clock', null, 'Si Aïcha Dossou ne reprend pas le deal avant la fin de sa fenêtre de reprise, le booking sera clos et la commission de 3 000 F CFA sera rendue à Nala Cosmétiques.'],
            ['wallet', null, 'Le complément de commission payé (3 500 F CFA) lui sera aussi rendu.'],
        ], $option['confirm']['consequences']);
    }

    public function test_the_paid_settlement_refuses_a_product_only_booking(): void
    {
        $deal = $this->makeReceivedDeal('product_booking');

        $this->expectException(\LogicException::class);
        app(UgcRefundService::class)->settleDisputeOnPaidBooking($deal, 1);
    }

    /** Complément sur un signalement prouvé du booking ; payé : payé maintenant, par FedaPay. */
    private function supplementOn(Booking $deal, string $status): CommissionSupplement
    {
        $report = new ReliabilityReport(['producer_user_id' => $this->producerUser->id, 'status' => 'proven', 'decided_at' => now()]);
        $report->owner()->associate($deal);
        $report->save();

        return CommissionSupplement::query()->create([
            'reliability_report_id' => $report->id,
            'producer_user_id' => $this->producerUser->id,
            'amount' => 3500,
            'status' => $status,
            ...($status === 'paid' ? ['paid_at' => now(), 'fedapay_transaction_id' => '9900'] : []),
        ]);
    }

    /** Rendu une seule fois : statut, date, un crédit sans booking, un événement, un avis. */
    private function assertSupplementRefunded(CommissionSupplement $supplement): void
    {
        $fresh = $supplement->fresh();
        $this->assertSame(['refunded', now()->toIso8601String()], [$fresh->status->value, $fresh->refunded_at?->toIso8601String()]);
        $this->assertSame([3500], $this->amounts(WalletTransaction::query()->where('user_id', $this->producerUser->id)->whereNull('booking_id')));
        $event = FinancialEvent::query()->where('idempotency_key', 'commission_supplement_refund:'.$supplement->id)->sole();
        $this->assertSame(['refund', null, 3500, null, 'commission_supplement_refund', $supplement->id], [
            $event->type->value, $event->booking_id, (int) $event->amount, $event->fedapay_ref, $event->metadata['kind'], $event->metadata['commission_supplement_id'],
        ]);
        $this->assertSame(1, Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'ugc_commission_supplement_refunded')->count());
    }

    /**
     * @return array{0: Booking, 1: UgcDispute}
     */
    private function disputedDeal(string $kind, UgcDisputeType $type, bool $suspended): array
    {
        $deal = $kind === 'prestation' ? $this->overduePrestation() : $this->overdueProduct('paid_booking');
        $dispute = $this->makeDispute($deal, $type);
        if ($suspended) {
            $this->suspendFace($deal);
        }

        return [$deal, $dispute];
    }

    private function overdueProduct(string $form): mixed
    {
        return $this->makeReceivedDeal($form, ['recu_le' => now()->subDays(8)]);
    }

    private function overduePrestation(): Booking
    {
        return $this->makeVisitedPrestation('paid_prestation', ['recu_le' => now()->subDays(4)]);
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @return list<int>
     */
    private function amounts(\Illuminate\Database\Eloquent\Builder $query): array
    {
        return array_values($query->orderBy('id')->pluck('amount')->map(intval(...))->all());
    }
}
