<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\AdminRole;
use App\Enums\FinancialEventType;
use App\Enums\ReliabilityReportStatus;
use App\Enums\UgcRefundReason;
use App\Jobs\HandleFedapayWebhook;
use App\Mail\UgcReliabilityMail;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\CommissionSupplement;
use App\Models\FaceSubscription;
use App\Models\FinancialEvent;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\ReliabilityReport;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\FedapayService;
use App\Services\Ugc\UgcRefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DispatchesFedapayWebhooks;
use Tests\TestCase;

/**
 * Sanctions de fiabilité (#318, contrat C10) : l'admin classe un écart prouvé avec la valeur réelle ;
 * le Producteur reçoit un avertissement au premier écart, un avis de blocage aux suivants, et doit un
 * complément de commission sur une sous-déclaration. Il le paie par FedaPay et retrouve l'accès aux
 * UGC dès que le webhook confirme le paiement.
 *
 * Montants, grille UGC produit seul max(2 500, 5 % de la valeur) (config/ugc.php) :
 * déclaré 30 000 → commission payée 2 500 ; réel 120 000 → commission due 6 000 ; complément 3 500.
 * Réel 45 000 → 2 250 sous le plancher, donc 2 500 : pas de complément.
 */
class UgcReliabilitySanctionTest extends TestCase
{
    use BuildsUgcDisputes;
    use DispatchesFedapayWebhooks;
    use RefreshDatabase;

    private const WARNING = "Un administrateur a constaté un écart entre la valeur déclarée et la valeur réelle de votre «\u{00A0}Coffret karité\u{00A0}» (déclaré 30\u{202F}000\u{00A0}F\u{00A0}CFA, valeur réelle 120\u{202F}000\u{00A0}F\u{00A0}CFA). Au prochain écart prouvé d'ici le 18 décembre 2027, vous ne pourrez plus proposer d'UGC.";

    private const SUPPLEMENT_DUE = "La commission aurait dû être de 6\u{202F}000\u{00A0}F\u{00A0}CFA sur la valeur réelle\u{00A0}; vous avez payé 2\u{202F}500\u{00A0}F\u{00A0}CFA. Complément à payer\u{00A0}: 3\u{202F}500\u{00A0}F\u{00A0}CFA. Tant qu'il n'est pas payé, vous ne pouvez proposer aucun nouvel UGC. Vos deals en cours continuent.";

    private const UNPAID_REFUSAL = "Vous ne pouvez plus proposer d'UGC tant que le complément de commission de 3\u{202F}500\u{00A0}F\u{00A0}CFA n'est pas payé. Vos deals en cours continuent normalement.";

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-18 10:00:00');
        $this->freezeSecond();
        Storage::fake('local');
        Storage::fake('public');
        Mail::fake();
        $this->setUpDisputeParties();
        $this->face->update(['is_available' => true]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);
        $this->admin = Admin::factory()->create(['role' => AdminRole::Admin]);
    }

    // --- Classement par l'admin ---

    public function test_an_under_declaration_creates_the_supplement_and_warns_the_producer(): void
    {
        $report = $this->openReport();

        $this->decide($report, 'proven', 120000)
            ->assertOk()
            ->assertJsonPath('data.status', 'proven')
            ->assertJsonPath('data.actual_value', 120000)
            ->assertJsonPath('data.gaps_in_window', 1)
            ->assertJsonPath('data.supplement.amount', 3500)
            ->assertJsonPath('data.supplement.status', 'pending');

        $this->assertDatabaseHas('commission_supplements', [
            'reliability_report_id' => $report->id,
            'producer_user_id' => $this->producerUser->id,
            'amount' => 3500,
            'status' => 'pending',
            'paid_at' => null,
        ]);
        $this->assertSame(self::WARNING, $this->notice('ugc_reliability_warning')->data['message']);
        $this->assertSame(self::SUPPLEMENT_DUE, $this->notice('ugc_commission_supplement_due')->data['message']);
        Mail::assertQueued(UgcReliabilityMail::class, fn (UgcReliabilityMail $mail): bool => $mail->hasTo($this->producerUser->email) && $mail->text === self::WARNING);
        Mail::assertQueued(UgcReliabilityMail::class, fn (UgcReliabilityMail $mail): bool => $mail->text === self::SUPPLEMENT_DUE && $mail->action === "Payer 3\u{202F}500\u{00A0}F\u{00A0}CFA");
        Mail::assertQueuedCount(2);
    }

    public function test_a_gap_that_stays_under_the_floor_is_proven_without_supplement(): void
    {
        $report = $this->openReport();

        $this->decide($report, 'proven', 45000)->assertOk()->assertJsonPath('data.supplement', null);

        $this->assertDatabaseCount('commission_supplements', 0);
        $this->assertDatabaseHas('reliability_reports', ['id' => $report->id, 'status' => 'proven', 'actual_value' => 45000]);
        $this->notice('ugc_reliability_warning');
        $this->assertDatabaseMissing('notifications', ['type' => 'ugc_commission_supplement_due']);
    }

    public function test_an_over_declaration_is_proven_without_supplement(): void
    {
        $report = $this->openReport();

        $this->decide($report, 'proven', 20000)->assertOk()->assertJsonPath('data.supplement', null);

        $this->assertDatabaseCount('commission_supplements', 0);
    }

    /** UGC payant (commission sur le cash) et places de mission : pas de complément, l'écart compte. */
    #[DataProvider('dealsWithoutSupplement')]
    public function test_no_supplement_outside_a_product_only_booking(string $form): void
    {
        $report = $this->openReport($form);

        $this->decide($report, 'proven', 500000)
            ->assertOk()
            ->assertJsonPath('data.supplement', null)
            ->assertJsonPath('data.supplement_applies', false);

        $this->assertDatabaseCount('commission_supplements', 0);
        $this->notice('ugc_reliability_warning');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function dealsWithoutSupplement(): array
    {
        return [
            'booking payant' => ['paid_booking'],
            'mission produit seul' => ['product_mission'],
            'mission payante' => ['paid_mission'],
        ];
    }

    /**
     * Deal clos commission rendue (correctif de revue, point 25) : aucun complément, l'écart compte quand
     * même pour les sanctions.
     */
    public function test_a_gap_on_a_deal_whose_commission_was_given_back_adds_no_supplement_but_counts(): void
    {
        $report = $this->openReport();
        $this->giveCommissionBack($report);

        $this->decide($report, 'proven', 120000)
            ->assertOk()
            ->assertJsonPath('data.supplement', null)
            ->assertJsonPath('data.gaps_in_window', 1);

        $this->assertDatabaseCount('commission_supplements', 0);
        $this->assertSame(self::WARNING, $this->notice('ugc_reliability_warning')->data['message']);
        $this->assertDatabaseMissing('notifications', ['type' => 'ugc_commission_supplement_due']);
        $this->actingAs($this->producerUser)->getJson('/api/v1/producer/ugc/reliability')
            ->assertOk()
            ->assertJsonPath('data.gaps_in_window', 1)
            ->assertJsonPath('data.supplements', []);

        // Deuxième écart sur 12 mois : blocage, comme pour tout écart prouvé.
        $this->travelTo('2027-03-04 10:00:00');
        $this->decide($this->openReport(), 'proven', 45000)->assertOk();
        $this->actingAs($this->producerUser)->getJson('/api/v1/producer/ugc/reliability')
            ->assertOk()
            ->assertJsonPath('data.gaps_in_window', 2)
            ->assertJsonPath('data.blocked_until', '2027-12-18T10:00:00+00:00');
    }

    /** Commission rendue après la création du complément : le panneau ne la dit jamais « déjà payée ». */
    public function test_the_panel_never_shows_a_given_back_commission_as_paid(): void
    {
        $supplement = $this->supplementDue();
        $this->giveCommissionBack($supplement->reliabilityReport);

        $this->actingAs($this->producerUser)->getJson('/api/v1/producer/ugc/reliability')
            ->assertOk()
            ->assertJsonPath('data.supplements.0.amount', 3500)
            ->assertJsonPath('data.supplements.0.commission_paid', null);
    }

    public function test_the_second_gap_blocks_instead_of_warning_again(): void
    {
        $this->decide($this->openReport(), 'proven', 45000)->assertOk();
        $this->travelTo('2027-01-10 10:00:00');

        $this->decide($this->openReport(), 'proven', 45000)->assertOk()->assertJsonPath('data.gaps_in_window', 2);

        $this->assertSame(1, Notification::query()->where('type', 'ugc_reliability_warning')->count());
        $this->assertSame(
            "Un administrateur a constaté un écart entre la valeur déclarée et la valeur réelle de votre «\u{00A0}Coffret karité\u{00A0}» (déclaré 30\u{202F}000\u{00A0}F\u{00A0}CFA, valeur réelle 45\u{202F}000\u{00A0}F\u{00A0}CFA). 2\u{00A0}écarts de valeur ont été prouvés en 12\u{00A0}mois\u{00A0}: vous ne pouvez plus proposer d'UGC. Vous pourrez de nouveau en proposer le 18 décembre 2027. Vos deals en cours continuent normalement.",
            $this->notice('ugc_creation_blocked')->data['message'],
        );
    }

    /** Troisième écart (correctif de revue, point 28) : l'avis dit le nombre réel d'écarts. */
    public function test_the_block_notice_says_the_real_number_of_gaps(): void
    {
        $this->decide($this->openReport(), 'proven', 45000)->assertOk();
        $this->travelTo('2027-01-10 10:00:00');
        $this->decide($this->openReport(), 'proven', 45000)->assertOk();
        $this->travelTo('2027-02-10 10:00:00');

        $this->decide($this->openReport(), 'proven', 45000)->assertOk()->assertJsonPath('data.gaps_in_window', 3);

        $latest = Notification::query()->where('type', 'ugc_creation_blocked')->latest('id')->firstOrFail();
        $this->assertStringContainsString(
            "3\u{00A0}écarts de valeur ont été prouvés en 12\u{00A0}mois\u{00A0}: vous ne pouvez plus proposer d'UGC.",
            $latest->data['message'],
        );
    }

    public function test_an_unproven_report_sends_nothing(): void
    {
        $this->decide($this->openReport(), 'not_proven', 120000)->assertOk()->assertJsonPath('data.actual_value', null);

        $this->assertDatabaseCount('commission_supplements', 0);
        $this->assertSame(0, Notification::query()->where('user_id', $this->producerUser->id)->count());
        Mail::assertNothingQueued();
    }

    public function test_a_decision_already_taken_adds_no_supplement_and_no_notice(): void
    {
        $report = $this->openReport();
        $this->decide($report, 'not_proven')->assertOk();

        $this->decide($report, 'proven', 120000)->assertStatus(409);

        $this->assertDatabaseCount('commission_supplements', 0);
        $this->assertSame(0, Notification::query()->where('user_id', $this->producerUser->id)->count());
    }

    public function test_a_proven_gap_needs_the_actual_value(): void
    {
        $report = $this->openReport();

        $this->decide($report, 'proven')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['actual_value' => 'Indiquez la valeur réelle constatée, en F CFA.']);

        $this->assertDatabaseHas('reliability_reports', ['id' => $report->id, 'status' => 'open']);
    }

    public function test_the_admin_list_counts_the_producer_gaps_over_twelve_months(): void
    {
        $this->decide($this->openReport(), 'proven', 45000)->assertOk();
        $open = $this->openReport();

        $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/reliability-reports')
            ->assertOk()
            ->assertJsonPath('data.0.id', $open->uuid)
            ->assertJsonPath('data.0.gaps_in_window', 1)
            ->assertJsonPath('data.0.supplement_applies', true)
            ->assertJsonPath('data.0.commission_rule.rate', 0.05)
            ->assertJsonPath('data.0.commission_rule.floor', 2500)
            ->assertJsonPath('data.0.commission_rule.supplement_min', 500)
            ->assertJsonPath('data.0.deal.commission', 2500);
    }

    // --- Ce que voit le Producteur ---

    public function test_the_producer_sees_the_warning_and_the_supplement_due(): void
    {
        $this->decide($this->openReport(), 'proven', 120000)->assertOk();

        $this->actingAs($this->producerUser)->getJson('/api/v1/producer/ugc/reliability')
            ->assertOk()
            ->assertJsonPath('data.can_create', false)
            ->assertJsonPath('data.refusal', self::UNPAID_REFUSAL)
            ->assertJsonPath('data.gaps_in_window', 1)
            ->assertJsonPath('data.warning.product_name', 'Coffret karité')
            ->assertJsonPath('data.warning.declared_value', 30000)
            ->assertJsonPath('data.warning.actual_value', 120000)
            ->assertJsonPath('data.warning.counts_until', '2027-12-18T10:00:00+00:00')
            ->assertJsonPath('data.blocked_until', null)
            ->assertJsonPath('data.supplements.0.amount', 3500)
            ->assertJsonPath('data.supplements.0.commission_paid', 2500)
            ->assertJsonPath('data.supplements.0.commission_due', 6000);
    }

    public function test_the_producer_sees_when_the_block_ends(): void
    {
        $this->decide($this->openReport(), 'proven', 45000)->assertOk();
        $this->travelTo('2027-03-04 10:00:00');
        $this->decide($this->openReport(), 'proven', 45000)->assertOk();

        $this->actingAs($this->producerUser)->getJson('/api/v1/producer/ugc/reliability')
            ->assertOk()
            ->assertJsonPath('data.can_create', false)
            ->assertJsonPath('data.warning', null)
            ->assertJsonPath('data.blocked_until', '2027-12-18T10:00:00+00:00')
            ->assertJsonPath('data.supplements', []);
    }

    public function test_a_producer_without_gap_can_create(): void
    {
        $this->actingAs($this->producerUser)->getJson('/api/v1/producer/ugc/reliability')
            ->assertOk()
            ->assertJsonPath('data.can_create', true)
            ->assertJsonPath('data.refusal', null)
            ->assertJsonPath('data.warning', null);
    }

    // --- Paiement du complément ---

    public function test_an_unpaid_supplement_blocks_until_the_webhook_confirms_it(): void
    {
        $supplement = $this->supplementDue(transactionId: 8801);

        $this->createUgcBooking()
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'UGC_CREATION_BLOCKED')
            ->assertJsonPath('errors.ugc.0', self::UNPAID_REFUSAL);

        $this->dispatchWebhook('transaction.approved', 8801, 'ref_supplement');

        $this->assertSame('paid', $supplement->fresh()->status->value);
        $this->createUgcBooking()->assertCreated();
    }

    public function test_the_producer_starts_the_payment(): void
    {
        $supplement = $this->supplementDue();
        $this->mock(FedapayService::class, function ($mock): void {
            $mock->shouldReceive('initiatePaymentForCommissionSupplement')
                ->once()
                ->andReturn(['fedapay_transaction_id' => 8802, 'checkout_url' => 'https://fedapay.test/complement']);
        });

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/ugc/commission-supplements/{$supplement->uuid}/pay")
            ->assertOk()
            ->assertJsonPath('checkout_url', 'https://fedapay.test/complement')
            ->assertJsonPath('data.amount', 3500);

        $this->assertSame('8802', $supplement->fresh()->fedapay_transaction_id);
    }

    public function test_another_producer_cannot_pay_or_read_the_supplement(): void
    {
        $supplement = $this->supplementDue(transactionId: 8803);
        $other = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => Producer::factory()->create()->id,
        ]);

        $this->actingAs($other)->postJson("/api/v1/producer/ugc/commission-supplements/{$supplement->uuid}/pay")->assertNotFound();
        $this->actingAs($other)->getJson("/api/v1/producer/ugc/commission-supplements/{$supplement->uuid}/status")->assertNotFound();
        $this->actingAs($this->faceUser)->getJson('/api/v1/producer/ugc/reliability')->assertForbidden();
    }

    public function test_the_status_poll_settles_an_approved_payment(): void
    {
        $supplement = $this->supplementDue(transactionId: 8804);
        $transaction = \Mockery::mock(\FedaPay\Transaction::class);
        $transaction->status = 'transferred';
        $transaction->reference = 'ref_poll';
        $this->mock(FedapayService::class, fn ($mock) => $mock->shouldReceive('retrieveTransaction')->once()->with(8804)->andReturn($transaction));

        $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/ugc/commission-supplements/{$supplement->uuid}/status")
            ->assertOk()
            ->assertJsonPath('payment_status', 'paid')
            ->assertJsonPath('data.status', 'paid');
    }

    public function test_the_browser_comes_back_to_the_dashboard(): void
    {
        $supplement = $this->supplementDue(transactionId: 8805);

        $this->get('/api/v1/webhooks/fedapay?id=8805&status=approved')
            ->assertRedirect(rtrim((string) config('app.frontend_url'), '/')."/producer/dashboard?payment_return=commission_supplement&supplement={$supplement->uuid}&fedapay_status=approved");
    }

    // --- Commission rendue pendant que le complément est dû (correctif de revue, point 30) ---

    /**
     * Les deux règlements qui rendent la commission d'un booking (UgcRefundService).
     *
     * @return array<string, array{0: string}>
     */
    public static function commissionRefunds(): array
    {
        return [
            'compte de la Face supprimé' => ['account_deleted'],
            'règlement complet' => ['full_settlement'],
        ];
    }

    #[DataProvider('commissionRefunds')]
    public function test_a_due_supplement_is_cancelled_when_the_commission_is_given_back(string $refund): void
    {
        $supplement = $this->supplementDue(transactionId: 8820);

        $this->refundCommission($supplement, $refund);

        $fresh = $supplement->fresh();
        $this->assertSame('cancelled', $fresh->status->value);
        $this->assertNull($fresh->paid_at);
        $this->assertSame([now()->toIso8601String(), null, null], [$fresh->cancelled_at?->toIso8601String(), $fresh->cancelled_by, $fresh->cancel_note]);
        $this->assertSame(0, FinancialEvent::query()->where('idempotency_key', 'commission_supplement_paid:'.$supplement->id)->count());

        // Ne bloque plus et ne se voit plus.
        $this->actingAs($this->producerUser)->getJson('/api/v1/producer/ugc/reliability')
            ->assertOk()
            ->assertJsonPath('data.can_create', true)
            ->assertJsonPath('data.supplements', []);
        $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/reliability-reports')
            ->assertOk()
            ->assertJsonPath('data.0.supplement.status', 'cancelled')
            ->assertJsonPath('data.0.supplement.cancelled_by_admin', false)
            ->assertJsonPath('data.0.supplement.can_cancel', false);

        // Ne se paie plus.
        $this->mock(FedapayService::class, function ($mock): void {
            $mock->shouldNotReceive('initiatePaymentForCommissionSupplement');
            $mock->shouldNotReceive('retrieveTransaction');
        });
        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/ugc/commission-supplements/{$supplement->uuid}/pay")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', "Ce complément est annulé\u{00A0}: la commission de ce deal vous a été rendue. Vous n'avez rien à payer.");
    }

    /** Décision du PO du 2026-12-21 : un complément payé est rendu avec la commission, sur le portefeuille, une fois. */
    #[DataProvider('commissionRefunds')]
    public function test_a_paid_supplement_is_refunded_when_the_commission_is_given_back(string $refund): void
    {
        $supplement = $this->supplementDue(transactionId: 8821);
        $this->dispatchWebhook('transaction.approved', 8821, 'ref_paid');
        $balance = (int) $this->producerUser->fresh()->balance;
        Mail::fake();

        $this->refundCommission($supplement, $refund);

        $fresh = $supplement->fresh();
        $this->assertSame('refunded', $fresh->status->value);
        $this->assertSame(now()->toIso8601String(), $fresh->refunded_at?->toIso8601String());
        $this->assertNotNull($fresh->paid_at);
        $this->assertNull($fresh->cancelled_at);
        // Commission (2 500) et complément (3 500) : le complément sans booking, hors du calcul par booking des revenus.
        $this->assertSame($balance + 2500 + 3500, (int) $this->producerUser->fresh()->balance);
        $credit = WalletTransaction::query()->where('user_id', $this->producerUser->id)->whereNull('booking_id')->sole();
        $this->assertSame([3500, 'credit', 'Remboursement du complément de commission : commission du deal rendue'], [(int) $credit->amount, $credit->type, $credit->description]);
        $this->assertSame(1, FinancialEvent::query()->where('idempotency_key', 'commission_supplement_paid:'.$supplement->id)->count());
        $event = FinancialEvent::query()->where('idempotency_key', 'commission_supplement_refund:'.$supplement->id)->sole();
        $this->assertSame([FinancialEventType::Refund, null, 3500], [$event->type, $event->booking_id, (int) $event->amount]);
        $this->assertSame(['commission_supplement_refund', $supplement->id], [$event->metadata['kind'], $event->metadata['commission_supplement_id']]);

        $text = "Le complément de commission de 3\u{202F}500\u{00A0}F\u{00A0}CFA pour votre «\u{00A0}Coffret karité\u{00A0}» vous est rendu sur votre portefeuille\u{00A0}: la commission de ce deal vous a été rendue.";
        $this->assertSame($text, $this->notice('ugc_commission_supplement_refunded')->data['message']);
        Mail::assertQueued(UgcReliabilityMail::class, fn (UgcReliabilityMail $mail): bool => $mail->hasTo($this->producerUser->email)
            && $mail->text === $text && $mail->action === 'Voir mon tableau de bord');

        // Un second règlement et un webhook rejoué ne bougent rien.
        $revenue = $this->platformRevenue();
        $booking = Booking::query()->findOrFail($supplement->reliabilityReport->owner_id);
        app(UgcRefundService::class)->settleRefundForBooking($booking, UgcRefundReason::AcceptanceWindowExpired);
        $this->dispatchWebhook('transaction.transferred', 8821, 'ref_paid');
        $this->assertSame('refunded', $supplement->fresh()->status->value);
        $this->assertSame($balance + 2500 + 3500, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(1, FinancialEvent::query()->where('idempotency_key', 'commission_supplement_refund:'.$supplement->id)->count());
        $this->assertSame(1, FinancialEvent::query()->where('idempotency_key', 'commission_supplement_paid:'.$supplement->id)->count());
        $this->assertSame($revenue, $this->platformRevenue());
        $this->assertSame(1, Notification::query()->where('type', 'ugc_commission_supplement_refunded')->count());

        // Ne se paie plus.
        $this->mock(FedapayService::class, function ($mock): void {
            $mock->shouldNotReceive('initiatePaymentForCommissionSupplement');
            $mock->shouldNotReceive('retrieveTransaction');
        });
        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/ugc/commission-supplements/{$supplement->uuid}/pay")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', 'Ce complément vous a été rendu.');
        $this->getJson("/api/v1/producer/ugc/commission-supplements/{$supplement->uuid}/status")
            ->assertOk()
            ->assertJsonPath('data.status', 'refunded')
            ->assertJsonPath('payment_status', 'paid');
        $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/reliability-reports')
            ->assertOk()
            ->assertJsonPath('data.0.supplement.status', 'refunded')
            ->assertJsonPath('data.0.supplement.refunded_at', now()->toIso8601String())
            ->assertJsonPath('data.0.supplement.can_cancel', false);
    }

    /** Complément payé, commission rendue sur un autre deal : rien ne bouge sur celui-ci. */
    public function test_a_paid_supplement_of_another_deal_stays_paid(): void
    {
        $other = $this->supplementDue(transactionId: 8823);
        $this->dispatchWebhook('transaction.approved', 8823, 'ref_other');
        $supplement = $this->supplementDue();

        $this->refundCommission($supplement, 'full_settlement');

        $this->assertSame('paid', $other->fresh()->status->value);
        $this->assertSame(0, FinancialEvent::query()->where('idempotency_key', 'commission_supplement_refund:'.$other->id)->count());
    }

    /** Un autre deal du même Producteur : son complément reste dû. */
    public function test_the_supplement_of_another_deal_stays_due(): void
    {
        $other = $this->supplementDue();
        $supplement = $this->supplementDue();

        $this->refundCommission($supplement, 'full_settlement');

        $this->assertSame('cancelled', $supplement->fresh()->status->value);
        $this->assertSame('pending', $other->fresh()->status->value);
    }

    /** Argent encaissé sur un complément annulé : noté à rembourser une fois, jamais d'exception, rien dans les revenus. */
    public function test_a_payment_received_on_a_cancelled_supplement_is_reported_and_counts_nowhere(): void
    {
        $supplement = $this->supplementDue(transactionId: 8822);
        $this->refundCommission($supplement, 'full_settlement');
        $before = $this->platformRevenue();
        Log::spy();

        $this->dispatchWebhook('transaction.approved', 8822, 'ref_late');
        // Rejeu : webhook `transferred`, puis lecture de l'état au retour de FedaPay.
        $this->dispatchWebhook('transaction.transferred', 8822, 'ref_late');
        $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/ugc/commission-supplements/{$supplement->uuid}/status")
            ->assertOk()
            ->assertJsonPath('payment_status', 'cancelled_to_refund');

        $this->assertSame('cancelled', $supplement->fresh()->status->value);
        $this->assertNull($supplement->fresh()->paid_at);
        $this->assertDatabaseHas('fedapay_webhook_events', ['event_name' => 'transaction.approved', 'status' => 'processed']);
        $this->assertSame(0, FinancialEvent::query()->where('idempotency_key', 'commission_supplement_paid:'.$supplement->id)->count());
        Log::shouldHaveReceived('critical')
            ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'complément de commission annulé')
                && ! str_contains($message, 'compte supprimé')
                && $context['commission_supplement_id'] === $supplement->id
                && $context['montant'] === 3500
                && $context['transaction_fedapay'] === '8822'
                && $context['reference_fedapay'] === 'ref_late')
            ->once();
        $due = FinancialEvent::query()->where('status', 'manual_refund_due')->sole();
        $this->assertSame([3500, '8822'], [(int) $due->amount, $due->fedapay_ref]);
        $this->assertSame('commission_supplement_cancelled', $due->metadata['reason']);
        $this->assertSame($supplement->id, $due->metadata['commission_supplement_id']);
        $this->assertSame($before, $this->platformRevenue());
    }

    /** Remboursé dans FedaPay : la ligne est soldée par le chemin existant, sans alerte. */
    public function test_a_refund_from_fedapay_settles_the_payment_of_a_cancelled_supplement(): void
    {
        $supplement = $this->supplementDue(transactionId: 8826);
        $this->refundCommission($supplement, 'full_settlement');
        $this->dispatchWebhook('transaction.approved', 8826, 'ref_late');
        $before = $this->platformRevenue();
        $balance = (int) $this->producerUser->fresh()->balance;
        Log::spy();

        $this->dispatchWebhook('transaction.refunded', 8826, 'ref_late');
        $this->dispatchWebhook('transaction.refunded', 8826, 'ref_late');

        $this->assertSame(3500, (int) FinancialEvent::query()->where('status', 'manual_refund_done')->sole()->amount);
        Log::shouldNotHaveReceived('critical');
        $this->assertSame($before, $this->platformRevenue());
        $this->assertSame($balance, (int) $this->producerUser->fresh()->balance);
        $this->assertSame('cancelled', $supplement->fresh()->status->value);
    }

    /** Annulé sans paiement ouvert : état final tout de suite, FedaPay n'est pas lu. */
    public function test_the_status_of_a_cancelled_supplement_without_payment_is_final(): void
    {
        $supplement = $this->supplementDue();
        $this->refundCommission($supplement, 'full_settlement');
        $this->mock(FedapayService::class, fn ($mock) => $mock->shouldNotReceive('retrieveTransaction'));

        $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/ugc/commission-supplements/{$supplement->uuid}/status")
            ->assertOk()
            ->assertJsonPath('payment_status', 'cancelled')
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(0, FinancialEvent::query()->where('status', 'manual_refund_due')->count());
    }

    /** Retour de FedaPay sur un complément annulé : la lecture de l'état ne règle rien et n'échoue pas. */
    #[DataProvider('polledPayments')]
    public function test_the_status_poll_settles_nothing_on_a_cancelled_supplement(string $fedapayStatus, string $paymentStatus, int $toRefund): void
    {
        $supplement = $this->supplementDue(transactionId: 8825);
        $this->refundCommission($supplement, 'full_settlement');
        $transaction = \Mockery::mock(\FedaPay\Transaction::class);
        $transaction->status = $fedapayStatus;
        $transaction->reference = 'ref_poll_late';
        $this->mock(FedapayService::class, fn ($mock) => $mock->shouldReceive('retrieveTransaction')->with(8825)->andReturn($transaction));

        $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/ugc/commission-supplements/{$supplement->uuid}/status")
            ->assertOk()
            ->assertJsonPath('payment_status', $paymentStatus)
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertSame('cancelled', $supplement->fresh()->status->value);
        $this->assertSame(0, FinancialEvent::query()->where('idempotency_key', 'commission_supplement_paid:'.$supplement->id)->count());
        $this->assertSame($toRefund, (int) FinancialEvent::query()->where('status', 'manual_refund_due')->sum('amount'));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    public static function polledPayments(): array
    {
        return [
            'encaissé' => ['approved', 'cancelled_to_refund', 3500],
            'encore ouvert' => ['pending', 'cancelled', 0],
            'refusé' => ['declined', 'cancelled', 0],
        ];
    }

    /** Commission rendue pendant l'ouverture du paiement : l'adresse de paiement n'est pas donnée. */
    public function test_a_supplement_cancelled_while_its_payment_opens_gives_no_checkout(): void
    {
        $supplement = $this->supplementDue();
        $this->mock(FedapayService::class, function ($mock) use ($supplement): void {
            $mock->shouldReceive('initiatePaymentForCommissionSupplement')->once()->andReturnUsing(function () use ($supplement): array {
                $this->refundCommission($supplement, 'full_settlement');

                return ['fedapay_transaction_id' => 8823, 'checkout_url' => 'https://fedapay.test/complement'];
            });
        });

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/ugc/commission-supplements/{$supplement->uuid}/pay")
            ->assertStatus(422)
            ->assertJsonMissingPath('checkout_url');

        $this->assertSame('cancelled', $supplement->fresh()->status->value);
        $this->assertNull($supplement->fresh()->fedapay_transaction_id);
    }

    /** Paiement encore ouvert au moment de l'annulation : il peut aboutir, le compte attend comme pour un booking fermé. */
    public function test_an_open_payment_on_a_cancelled_supplement_still_holds_the_account(): void
    {
        $supplement = $this->supplementDue(transactionId: 8824);
        $this->refundCommission($supplement, 'account_deleted');
        $transaction = \Mockery::mock(\FedaPay\Transaction::class);
        $transaction->status = 'pending';
        $transaction->created_at = now()->subHour()->toIso8601String();
        $this->mock(FedapayService::class, fn ($mock) => $mock->shouldReceive('retrieveTransaction')->with(8824)->andReturn($transaction));
        DB::table('users')->where('id', $this->producerUser->id)->update(['balance' => 0]);

        $response = $this->actingAs($this->producerUser->fresh())->deleteJson('/api/v1/user/account', ['password' => 'password'])->assertStatus(409);
        $this->assertStringContainsString('paiement est ouvert', (string) $response->json('error.message'));

        $this->travel(25)->hours();
        $this->actingAs($this->producerUser->fresh())->deleteJson('/api/v1/user/account', ['password' => 'password'])->assertOk();
    }

    /** Le classement lit le booking sous verrou avant de créer le complément : un remboursement simultané passe avant ou après, jamais pendant. */
    public function test_the_decision_locks_the_booking_before_creating_the_supplement(): void
    {
        $report = $this->openReport();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->decide($report, 'proven', 120000)->assertOk();

        $locks = array_keys(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from `bookings`') && str_contains($sql, 'for update')));
        $inserts = array_keys(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'insert into `commission_supplements`')));
        $this->assertNotSame([], $locks);
        $this->assertCount(1, $inserts);
        $this->assertLessThan($inserts[0], $locks[0]);
    }

    // --- Complément minimal et annulation par l'admin (PO, 2026-12-19) ---

    /**
     * Déclaré 30 000, 2 500 payés. 5 % de 59 980 = 2 999, soit 499 ; 5 % de 60 000 = 3 000, soit 500.
     *
     * @return array<string, array{0: int, 1: int|null}>
     */
    public static function smallSupplements(): array
    {
        return ['499 F : pas réclamé' => [59980, null], '500 F : réclamé' => [60000, 500]];
    }

    #[DataProvider('smallSupplements')]
    public function test_a_supplement_under_the_minimum_is_not_claimed_but_the_gap_counts(int $actualValue, ?int $amount): void
    {
        $this->decide($this->openReport(), 'proven', $actualValue)
            ->assertOk()
            ->assertJsonPath('data.status', 'proven')
            ->assertJsonPath('data.gaps_in_window', 1)
            ->assertJsonPath('data.supplement.amount', $amount);

        $this->assertDatabaseCount('commission_supplements', $amount === null ? 0 : 1);
        $this->notice('ugc_reliability_warning');
    }

    public function test_the_admin_cancels_a_due_supplement_and_the_gap_still_counts(): void
    {
        $supplement = $this->supplementDue();
        $report = $supplement->reliabilityReport;
        Mail::fake();

        $this->cancelSupplement($report)
            ->assertOk()
            ->assertJsonPath('message', 'Complément annulé.')
            ->assertJsonPath('data.id', $report->uuid)
            ->assertJsonPath('data.status', 'proven')
            ->assertJsonPath('data.gaps_in_window', 1)
            ->assertJsonPath('data.supplement', [
                'id' => $supplement->uuid,
                'amount' => 3500,
                'status' => 'cancelled',
                'paid_at' => null,
                'cancelled_at' => '2026-12-18T10:00:00+00:00',
                'refunded_at' => null,
                'cancelled_by_admin' => true,
                'cancel_note' => 'Facture reçue après coup.',
                'can_cancel' => false,
            ]);

        $this->assertSame($this->admin->id, $supplement->fresh()->cancelled_by);
        $text = "Le complément de commission de 3\u{202F}500\u{00A0}F\u{00A0}CFA pour votre «\u{00A0}Coffret karité\u{00A0}» a été annulé par un administrateur. Vous n'avez rien à payer. L'écart de valeur constaté reste compté.";
        $this->assertSame($text, $this->notice('ugc_commission_supplement_cancelled')->data['message']);
        Mail::assertQueued(UgcReliabilityMail::class, fn (UgcReliabilityMail $mail): bool => $mail->hasTo($this->producerUser->email) && $mail->text === $text);
        Mail::assertQueuedCount(1);

        // Débloqué, l'écart compte toujours ; la note reste au back-office.
        $seen = $this->actingAs($this->producerUser)->getJson('/api/v1/producer/ugc/reliability')
            ->assertOk()
            ->assertJsonPath('data.can_create', true)
            ->assertJsonPath('data.gaps_in_window', 1)
            ->assertJsonPath('data.supplements', []);
        $status = $this->getJson("/api/v1/producer/ugc/commission-supplements/{$supplement->uuid}/status")
            ->assertOk()
            ->assertJsonPath('payment_status', 'cancelled')
            ->assertJsonPath('data.cancelled_by_admin', true)
            ->assertJsonMissingPath('data.cancel_note');
        $this->assertStringNotContainsString('Facture', $seen->getContent().$status->getContent());
        $this->postJson("/api/v1/producer/ugc/commission-supplements/{$supplement->uuid}/pay")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', 'Ce complément a été annulé par un administrateur. Vous n\'avez rien à payer.');
    }

    /** L'admin qui a annulé peut être supprimé : le Producteur ne doit pas lire que sa commission a été rendue. */
    public function test_a_supplement_cancelled_by_a_deleted_admin_still_reads_as_cancelled_by_an_admin(): void
    {
        $supplement = $this->supplementDue();
        $this->cancelSupplement($supplement->reliabilityReport)->assertOk();

        DB::table('admins')->where('id', $this->admin->id)->delete();

        $this->assertNull($supplement->fresh()->cancelled_by);
        $this->assertTrue($supplement->fresh()->cancelledByAdmin());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function supplementsNotDue(): array
    {
        return [
            'aucun complément' => ['none', 'Ce signalement n\'a pas de complément de commission à annuler.'],
            'déjà payé' => ['paid', 'Ce complément est déjà payé. Il n\'a pas été annulé.'],
            'déjà annulé' => ['cancelled', 'Ce complément est déjà annulé. Votre note n\'a pas été enregistrée.'],
            'déjà rendu' => ['refunded', 'Ce complément a été rendu au Producteur avec la commission du deal. Il n\'a pas été annulé.'],
        ];
    }

    #[DataProvider('supplementsNotDue')]
    public function test_only_a_due_supplement_can_be_cancelled(string $state, string $message): void
    {
        $report = $state === 'none' ? $this->openReport() : $this->supplementDue()->reliabilityReport;
        if ($state !== 'none') {
            $report->commissionSupplement->update(['status' => $state]);
        }

        $this->cancelSupplement($report)
            ->assertConflict()
            ->assertJsonPath('error.code', 'CONFLICT')
            ->assertJsonPath('error.message', $message)
            ->assertJsonPath('error.report.id', $report->uuid)
            ->assertJsonPath('error.report.supplement.status', $state === 'none' ? null : $state);

        $this->assertDatabaseMissing('commission_supplements', ['cancel_note' => 'Facture reçue après coup.']);
        $this->assertDatabaseMissing('notifications', ['type' => 'ugc_commission_supplement_cancelled']);
    }

    public function test_the_cancellation_needs_a_note_and_an_admin(): void
    {
        $supplement = $this->supplementDue();
        $url = "/api/v1/admin/ugc/reliability-reports/{$supplement->reliabilityReport->uuid}/supplement/cancel";

        foreach ([[], ['note' => 'Non.'], ['note' => str_repeat('a', 1001)]] as $body) {
            $this->actingAs($this->admin)->postJson($url, $body)->assertUnprocessable()->assertJsonValidationErrors(['note']);
        }
        $this->actingAs($this->producerUser)->postJson($url, ['note' => 'Je ne veux pas payer.'])->assertForbidden();

        $this->assertSame('pending', $supplement->fresh()->status->value);
    }

    /** Paiement en vol au moment de l'annulation : noté à rembourser, par le chemin existant. */
    public function test_a_payment_received_after_the_admin_cancelled_is_to_be_refunded(): void
    {
        $supplement = $this->supplementDue(transactionId: 8830);
        $this->cancelSupplement($supplement->reliabilityReport)->assertOk();

        $this->dispatchWebhook('transaction.approved', 8830, 'ref_late');

        $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/ugc/commission-supplements/{$supplement->uuid}/status")
            ->assertOk()
            ->assertJsonPath('payment_status', 'cancelled_to_refund');
        $this->assertSame('cancelled', $supplement->fresh()->status->value);
        $this->assertSame(3500, (int) FinancialEvent::query()->where('status', 'manual_refund_due')->sole()->amount);
    }

    private function cancelSupplement(ReliabilityReport $report): TestResponse
    {
        return $this->actingAs($this->admin)->postJson(
            "/api/v1/admin/ugc/reliability-reports/{$report->uuid}/supplement/cancel",
            ['note' => 'Facture reçue après coup.'],
        );
    }

    private function refundCommission(CommissionSupplement $supplement, string $refund): void
    {
        $booking = Booking::query()->findOrFail($supplement->reliabilityReport->owner_id);
        $refund === 'account_deleted'
            ? $this->actingAs($this->faceUser)->deleteJson('/api/v1/user/account', ['password' => 'password'])->assertOk()
            : app(UgcRefundService::class)->settleRefundForBooking($booking, UgcRefundReason::AcceptanceWindowExpired);

        $this->assertNotNull($booking->fresh()->commission_refunded_at);
        // Commission de 2 500 F CFA rendue une seule fois.
        $this->assertSame([2500], WalletTransaction::query()->where('booking_id', $booking->id)->pluck('amount')->map(fn ($amount): int => (int) $amount)->all());
        $this->assertSame(2500, (int) FinancialEvent::query()->where('booking_id', $booking->id)->where('type', FinancialEventType::Refund->value)->sole()->amount);
    }

    // --- Webhook FedaPay ---

    public function test_an_approved_payment_counts_in_admin_revenue_once(): void
    {
        $supplement = $this->supplementDue(transactionId: 8810);
        $before = $this->platformRevenue();

        $this->dispatchWebhook('transaction.approved', 8810, 'ref_ok');
        $this->dispatchWebhook('transaction.approved', 8810, 'ref_ok');
        $this->dispatchWebhook('transaction.transferred', 8810, 'ref_ok');

        $fresh = $supplement->fresh();
        $this->assertSame('paid', $fresh->status->value);
        $this->assertSame(now()->toIso8601String(), $fresh->paid_at?->toIso8601String());
        $this->assertSame($before + 3500, $this->platformRevenue());
        $events = FinancialEvent::query()->where('idempotency_key', 'commission_supplement_paid:'.$supplement->id)->get();
        $this->assertCount(1, $events);
        $this->assertSame(FinancialEventType::PaymentConfirmed, $events[0]->type);
        $this->assertSame(3500, $events[0]->amount);
        $this->assertSame('commission_supplement', $events[0]->metadata['kind']);
    }

    public function test_a_payment_first_seen_transferred_is_settled(): void
    {
        $supplement = $this->supplementDue(transactionId: 8811);

        $this->dispatchWebhook('transaction.transferred', 8811, 'ref_tr');

        $this->assertSame('paid', $supplement->fresh()->status->value);
        $this->assertSame(1, FinancialEvent::query()->where('idempotency_key', 'commission_supplement_paid:'.$supplement->id)->count());
    }

    /** Statut inattendu ou refus : journalisé, jamais d'exception, le complément reste dû. */
    #[DataProvider('unpaidEvents')]
    public function test_an_unexpected_status_never_throws_and_leaves_the_supplement_due(string $eventName): void
    {
        $supplement = $this->supplementDue(transactionId: 8812);

        $this->dispatchWebhook($eventName, 8812, 'ref_ko');

        $this->assertSame('pending', $supplement->fresh()->status->value);
        $this->assertDatabaseHas('fedapay_webhook_events', ['event_name' => $eventName, 'status' => 'processed']);
        $this->assertSame(0, FinancialEvent::query()->where('idempotency_key', 'commission_supplement_paid:'.$supplement->id)->count());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unpaidEvents(): array
    {
        return [
            'refusé' => ['transaction.declined'],
            'annulé' => ['transaction.canceled'],
            'remboursé' => ['transaction.refunded'],
            'en attente' => ['transaction.pending'],
        ];
    }

    public function test_the_webhook_route_checks_the_signature(): void
    {
        Queue::fake();
        $this->supplementDue(transactionId: 8813);
        $this->mock(FedapayService::class, function ($mock): void {
            $mock->shouldReceive('verifyWebhookSignature')->once()->andThrow(new \Exception('Invalid signature'));
        });

        $this->postJson('/api/v1/webhooks/fedapay', ['name' => 'transaction.approved', 'entity' => ['id' => 8813]], ['X-FEDAPAY-SIGNATURE' => 'faux'])
            ->assertStatus(403);

        Queue::assertNotPushed(HandleFedapayWebhook::class);
    }

    // --- Outils ---

    /**
     * Booking UGC produit seul déclaré 30 000 F CFA (commission payée 2 500) dont la Face a répondu
     * « Non » ; pour une autre forme, le deal du trait (valeur 60 000).
     */
    private function openReport(string $form = 'product_booking'): ReliabilityReport
    {
        $deal = $this->makeReceivedDeal($form);
        if ($form === 'product_booking') {
            // Colonnes de montant immuables par le modèle : la fixture les pose en base.
            DB::table('bookings')->where('id', $deal->id)->update(['valeur_produit' => 30000, 'commission_ugc' => 2500, 'montant_total_producteur' => 2500]);
            $deal = Booking::query()->findOrFail($deal->id);
        }

        $report = new ReliabilityReport([
            'shipment_id' => $deal->shipment()->first()?->id,
            'producer_user_id' => $this->producerUser->id,
            'declared_value' => $deal instanceof Candidature ? $deal->mission->valeur_produit : $deal->valeur_produit,
            'status' => ReliabilityReportStatus::Open,
        ]);
        $report->owner()->associate($deal);
        $report->save();

        return $report;
    }

    /** Deal clos, commission rendue au Producteur (fixture posée en base). */
    private function giveCommissionBack(ReliabilityReport $report): void
    {
        DB::table('bookings')->where('id', $report->owner_id)->update([
            'status' => 'cancelled_by_face',
            'commission_refunded_at' => now(),
            'commission_refund_reason' => 'face_account_deleted_during_deal',
        ]);
    }

    private function supplementDue(?int $transactionId = null): CommissionSupplement
    {
        $this->decide($this->openReport(), 'proven', 120000)->assertOk();
        $supplement = CommissionSupplement::query()->latest('id')->firstOrFail();
        if ($transactionId !== null) {
            $supplement->update(['fedapay_transaction_id' => (string) $transactionId]);
        }

        return $supplement->fresh();
    }

    private function decide(ReliabilityReport $report, string $status, ?int $actualValue = null): TestResponse
    {
        return $this->actingAs($this->admin)->postJson(
            "/api/v1/admin/ugc/reliability-reports/{$report->uuid}/decide",
            ['status' => $status, ...($actualValue === null ? [] : ['actual_value' => $actualValue])],
        );
    }

    private function notice(string $type): Notification
    {
        return Notification::query()->where('user_id', $this->producerUser->id)->where('type', $type)->sole();
    }

    /** Revenus plateforme lus sur la route admin des finances. */
    private function platformRevenue(): int
    {
        $this->mock(FedapayService::class, fn ($mock) => $mock->shouldReceive('getBalanceSummary')->andReturn([
            'available' => false, 'total_amount' => null, 'refreshed_at' => now()->toIso8601String(), 'error' => null,
        ]));

        $amount = (int) $this->actingAs($this->admin)->getJson('/api/v1/admin/finance/overview')->assertOk()->json('data.platform.amount');
        $this->app->forgetInstance(FedapayService::class);

        return $amount;
    }

    private function createUgcBooking(): TestResponse
    {
        return $this->actingAs($this->producerUser)->post('/api/v1/bookings', [
            'face_id' => $this->face->uuid,
            'type_contenu' => 'UGC',
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 20000,
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
            'price_proof_links' => ['https://boutique.example.com/karite'],
        ], ['Accept' => 'application/json']);
    }
}
