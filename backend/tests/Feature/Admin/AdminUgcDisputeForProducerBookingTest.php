<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AdminRole;
use App\Enums\BookingStatus;
use App\Enums\FaceGender;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcTunnelStatus;
use App\Events\BookingCancelled;
use App\Events\BookingStatusChanged;
use App\Events\UgcCommissionRefunded;
use App\Events\UgcDisputeOpened;
use App\Events\UgcDisputeResolved;
use App\Events\UgcDisputeWithdrawn;
use App\Mail\UgcDisputeMail;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\EscrowTransaction;
use App\Models\FinancialEvent;
use App\Models\UgcDispute;
use App\Models\UgcSuspension;
use App\Models\WalletTransaction;
use App\Services\EscrowService;
use App\Services\FedapayService;
use App\Services\Ugc\UgcCommissionPaymentService;
use App\Services\Ugc\UgcRefundService;
use App\Services\Ugc\UgcSuspensionService;
use App\Services\WalletService;
use FedaPay\Transaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ImageContract\Concerns\BuildsImageContracts;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Réception contestée sur un booking, raison au Producteur (#269) : le deal est clos par litige
 * et l'argent dû revient au Producteur. Montants de référence : voir BuildsUgcDisputes.
 */
class AdminUgcDisputeForProducerBookingTest extends TestCase
{
    use BuildsImageContracts;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const NOTE = 'Le produit visible sur les photos n\'est pas celui envoyé.';

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->setUpDisputeParties();
        $this->admin = Admin::factory()->create(['role' => AdminRole::Admin, 'name' => 'Afi Mensah']);
    }

    // --- Mouvements d'argent ---

    public function test_a_paid_booking_is_closed_and_the_escrow_goes_back_to_the_producer(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $dispute = $this->makeDispute($deal);

        $this->resolve($dispute, expectedRefund: 36000)
            ->assertOk()
            ->assertJsonPath('message', 'Décision enregistrée.')
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.outcome_label', 'Le Producteur a raison')
            ->assertJsonPath('data.options', []);

        $this->assertDecided($dispute, refunded: 36000);
        $this->assertBalances(producer: 36000, face: 0);
        $this->assertClosedByDispute($deal);
        $this->assertDatabaseHas('escrow_transactions', [
            'booking_id' => $deal->id, 'amount' => 36000, 'status' => 'refunded', 'refunded_at' => now(), 'released_at' => null,
        ]);
        // WeAct garde ses frais : la commission n'est pas marquée remboursée.
        $this->assertNull($deal->fresh()->commission_refunded_at);
        $this->assertNull($deal->fresh()->commission_refund_reason);
        $this->assertSingleCredit($deal, $dispute, 36000);
    }

    public function test_a_product_only_booking_is_closed_and_the_commission_goes_back_to_the_producer(): void
    {
        $deal = $this->makeReceivedDeal('product_booking');
        $dispute = $this->makeDispute($deal);

        $this->resolve($dispute, expectedRefund: 3000)->assertOk();

        $this->assertDecided($dispute, refunded: 3000);
        $this->assertBalances(producer: 3000, face: 0);
        $this->assertClosedByDispute($deal);
        $this->assertDatabaseHas('bookings', [
            'id' => $deal->id,
            'commission_refunded_at' => now(),
            'commission_refund_reason' => 'dispute_for_producer',
        ]);
        $this->assertDatabaseCount('escrow_transactions', 0);
        $this->assertSingleCredit($deal, $dispute, 3000);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function afterASuspension(): array
    {
        return ['Face suspendue' => [false], 'puis deal repris en retard' => [true]];
    }

    #[DataProvider('afterASuspension')]
    public function test_an_escrow_already_returned_by_a_suspension_is_not_returned_twice(bool $resumed): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $dispute = $this->makeDispute($deal);
        $this->suspendFace($deal, $resumed);

        $this->resolve($dispute, expectedRefund: 0)->assertOk();

        $this->assertDecided($dispute, refunded: 0);
        $this->assertBalances(producer: 36000, face: 0);
        $this->assertClosedByDispute($deal);
        $this->assertDatabaseHas('escrow_transactions', ['booking_id' => $deal->id, 'status' => 'refunded']);
        // Le seul mouvement reste celui de la suspension, avec son libellé et son audit d'origine.
        $this->assertSame(
            'Remboursement suite à la suspension de la Face — deal UGC non livré',
            WalletTransaction::query()->sole()->description,
        );
        $this->assertEquals(
            ['refund_channel' => 'wallet', 'kind' => 'ugc_suspension'],
            FinancialEvent::query()->sole()->metadata,
        );
        $this->assertNull(UgcSuspension::query()->sole()->reactivated_at, 'La suspension posée n\'est pas levée.');
    }

    /** Ordre inverse : la suspension court encore quand le deal est clos, puis elle prend fin. */
    public function test_a_closed_deal_stays_closed_when_the_suspension_ends(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->makeDispute($deal);
        $this->suspendFace($deal);
        $this->resolve(UgcDispute::query()->sole(), expectedRefund: 0)->assertOk();
        $before = $this->moneyAndStates($deal);
        $suspension = UgcSuspension::query()->sole();

        $this->assertSame('deal_unavailable', app(UgcSuspensionService::class)->resumeForLateCompletion($suspension));
        $this->assertSame($before, $this->moneyAndStates($deal));

        app(UgcSuspensionService::class)->reactivate($suspension);
        $this->assertNotNull($suspension->fresh()->reactivated_at);
        $this->assertSame($before, $this->moneyAndStates($deal));
        $this->assertClosedByDispute($deal);
    }

    #[DataProvider('bookingForms')]
    public function test_the_deadlines_of_a_closed_deal_never_suspend_the_face(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $this->decide($deal);
        $before = $this->moneyAndStates($deal);

        $this->travel(60)->days();
        foreach (['ugc:process-deadlines', 'ugc:enforce-suspensions', 'ugc:expire-unaccepted-deals'] as $command) {
            $this->artisan($command)->assertSuccessful();
        }

        $this->assertDatabaseCount('ugc_suspensions', 0);
        $this->assertSame($before, $this->moneyAndStates($deal));
    }

    /** Une seule notification et un seul e-mail par partie : ceux de la décision (#272). */
    #[DataProvider('bookingForms')]
    public function test_the_decision_tells_each_party_once(string $form): void
    {
        Mail::fake();
        $deal = $this->makeReceivedDeal($form);

        $this->decide($deal);

        $this->assertDatabaseCount('notifications', 2);
        foreach ([$this->producerUser, $this->faceUser] as $user) {
            $this->assertDatabaseHas('notifications', ['user_id' => $user->id, 'type' => 'ugc_dispute_resolved']);
            Mail::assertQueued(UgcDisputeMail::class, fn (UgcDisputeMail $mail): bool => $mail->hasTo($user->email));
        }
        Mail::assertOutgoingCount(2);
    }

    public function test_a_commission_already_returned_outside_the_dispute_is_not_returned_twice(): void
    {
        $deal = $this->makeReceivedDeal('product_booking');
        $dispute = $this->makeDispute($deal);
        $deal->update(['commission_refunded_at' => '2026-12-12 10:00:00', 'commission_refund_reason' => 'refused']);

        $this->assertSame(
            "à rendre\u{00A0}: les 3\u{202F}000\u{00A0}F\u{00A0}CFA ont déjà été rendus le 12 décembre 2026.",
            $this->producerOption()['confirm']['consequences'][1]['text'],
        );
        $this->resolve($dispute, expectedRefund: 0)->assertOk();

        $this->assertDecided($dispute, refunded: 0);
        $this->assertBalances(producer: 0, face: 0);
        $this->assertClosedByDispute($deal);
        $this->assertSame('refused', $deal->fresh()->commission_refund_reason->value);
    }

    public function test_a_deal_that_already_ended_records_the_decision_and_moves_nothing(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', ['tunnel_status' => UgcTunnelStatus::Completed]);
        $deal->update(['status' => BookingStatus::Completed]);
        DB::transaction(fn () => app(EscrowService::class)->release($deal, app(WalletService::class)));
        $dispute = $this->makeDispute($deal);
        $before = $this->moneyAndStates($deal);

        $option = $this->producerOption();
        $this->assertFalse($option['closes_deal']);
        $this->assertSame('Enregistrer la décision', $option['confirm']['submit_label']);
        $this->resolve($dispute, expectedRefund: 0)->assertOk();

        $this->assertDecided($dispute, refunded: 0);
        $this->assertBalances(producer: 0, face: 36000);
        $this->assertSame($before, $this->moneyAndStates($deal));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function bookingForms(): array
    {
        return ['produit seul' => ['product_booking'], 'payant' => ['paid_booking']];
    }

    #[DataProvider('bookingForms')]
    public function test_a_replayed_decision_credits_nothing_more(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $dispute = $this->makeDispute($deal);
        $amount = $this->producerOption()['refund_amount'];
        $this->resolve($dispute, expectedRefund: $amount)->assertOk();
        $before = $this->moneyAndStates($deal);

        foreach ([$amount, 0] as $expected) {
            $this->resolve($dispute, expectedRefund: $expected)
                ->assertConflict()
                ->assertJsonPath('error.message', 'Vous avez déjà tranché ce litige.');
        }
        $this->resolve($dispute, outcome: 'favor_face')->assertConflict();

        $this->assertSame($before, $this->moneyAndStates($deal));
        $this->assertSingleCredit($deal, $dispute, $amount);
    }

    /**
     * L'écriture qui échoue : celle du portefeuille (le solde est déjà augmenté), ou la dernière
     * de la transaction (l'argent est déjà crédité, le deal déjà clos).
     *
     * @return array<string, array{0: string, 1: class-string<Model>}>
     */
    public static function failingWrites(): array
    {
        return [
            'payant, écriture du portefeuille' => ['paid_booking', WalletTransaction::class],
            'payant, enregistrement du litige' => ['paid_booking', UgcDispute::class],
            'produit seul, écriture du portefeuille' => ['product_booking', WalletTransaction::class],
            'produit seul, enregistrement du litige' => ['product_booking', UgcDispute::class],
        ];
    }

    /**
     * @param  class-string<Model>  $failing
     */
    #[DataProvider('failingWrites')]
    public function test_a_failed_credit_cancels_the_whole_decision(string $form, string $failing): void
    {
        $deal = $this->makeReceivedDeal($form);
        $dispute = $this->makeDispute($deal);
        $amount = $this->producerOption()['refund_amount'];
        $before = $this->moneyAndStates($deal);
        $failing::saving(fn () => throw new \RuntimeException('Base indisponible'));

        $this->resolve($dispute, expectedRefund: $amount)->assertInternalServerError();

        $failing::flushEventListeners();
        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertNull($dispute->fresh()->refunded_amount);
        $this->assertSame($before, $this->moneyAndStates($deal));

        // Rien n'est resté à moitié fait : la même décision passe ensuite.
        $this->resolve($dispute, expectedRefund: $amount)->assertOk();
        $this->assertBalances(producer: $amount, face: 0);
    }

    // --- Montant annoncé, montant crédité ---

    /**
     * @return array<string, array{0: string, 1: bool, 2: int}>
     */
    public static function announcedAmounts(): array
    {
        return [
            'payant' => ['paid_booking', false, 36000],
            'produit seul' => ['product_booking', false, 3000],
            'payant, séquestre déjà rendu' => ['paid_booking', true, 0],
            'produit seul, Face suspendue' => ['product_booking', true, 3000],
        ];
    }

    #[DataProvider('announcedAmounts')]
    public function test_the_amount_shown_before_is_exactly_the_amount_credited(string $form, bool $suspended, int $amount): void
    {
        $deal = $this->makeReceivedDeal($form);
        $dispute = $this->makeDispute($deal);
        if ($suspended) {
            $this->suspendFace($deal);
        }
        $balance = (int) $this->producerUser->fresh()->balance;

        $announced = $this->producerOption()['refund_amount'];
        $this->resolve($dispute, expectedRefund: $announced)->assertOk();

        $this->assertSame($amount, $announced);
        $this->assertSame($amount, (int) $this->producerUser->fresh()->balance - $balance);
        $this->assertSame($amount, $dispute->fresh()->refunded_amount);
    }

    public function test_an_amount_that_changed_since_the_display_is_shown_again_before_anything_is_recorded(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $dispute = $this->makeDispute($deal);
        $announced = $this->producerOption()['refund_amount'];
        $this->suspendFace($deal);
        $before = $this->moneyAndStates($deal);

        $this->resolve($dispute, expectedRefund: $announced)
            ->assertConflict()
            ->assertJsonPath('error.code', 'CONFLICT')
            ->assertJsonPath('error.message', 'Le montant à rendre a changé depuis l\'affichage de ce litige. Relisez ce qui va se passer, puis confirmez de nouveau.')
            ->assertJsonPath('error.dispute.status', 'open')
            ->assertJsonPath('error.dispute.options.0.outcome', 'favor_producer')
            ->assertJsonPath('error.dispute.options.0.refund_amount', 0)
            ->assertJsonPath('error.dispute.options.0.confirm.submit_label', 'Clore sans remboursement');

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertSame($before, $this->moneyAndStates($deal));
        $this->resolve($dispute, expectedRefund: 0)->assertOk();
    }

    public function test_money_is_never_returned_without_having_been_announced(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $dispute = $this->makeDispute($deal);

        $this->resolve($dispute)->assertConflict();
        $this->resolve($dispute, expectedRefund: 35999)->assertConflict();
        $this->resolve($dispute, expectedRefund: -1)->assertUnprocessable()->assertJsonValidationErrors(['expected_refund']);

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertBalances(producer: 0, face: 0);
    }

    // --- Argent introuvable ---

    /**
     * @return array<string, array{0: string, 1: \Closure(Booking): mixed, 2: string}>
     */
    public static function missingMoney(): array
    {
        $escrow = 'Le séquestre de ce booking n\'est ni bloqué ni déjà rendu.';
        $commission = 'La commission de ce booking n\'est pas enregistrée comme payée.';

        return [
            'payant sans séquestre' => ['paid_booking', fn (Booking $b) => $b->escrowTransaction()->delete(), $escrow],
            'séquestre en attente' => ['paid_booking', fn (Booking $b) => $b->escrowTransaction()->update(['status' => 'pending']), $escrow],
            'séquestre déjà versé, deal en cours' => ['paid_booking', fn (Booking $b) => $b->escrowTransaction()->update(['status' => 'released']), $escrow],
            'séquestre d\'un autre montant' => ['paid_booking', fn (Booking $b) => $b->escrowTransaction()->update(['amount' => 30000]), $escrow],
            'commission jamais encaissée' => ['product_booking', fn (Booking $b) => $b->update(['commission_paid_at' => null]), $commission],
        ];
    }

    /**
     * @param  \Closure(Booking): mixed  $break
     */
    #[DataProvider('missingMoney')]
    public function test_a_deal_whose_money_is_missing_is_never_closed_silently(string $form, \Closure $break, string $reason): void
    {
        /** @var Booking $deal */
        $deal = $this->makeReceivedDeal($form);
        $dispute = $this->makeDispute($deal);
        $break($deal);
        $before = $this->moneyAndStates($deal);
        $message = $reason.' Faites vérifier le booking par l\'équipe technique avant de donner raison au Producteur.';
        $log = Log::spy();

        $this->assertSame($message, $this->producerOption()['blocked_reason']);
        $log->shouldNotHaveReceived('critical');
        $this->resolve($dispute, expectedRefund: 0)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.message', $message);

        $log->shouldHaveReceived('critical', [
            'Litige UGC : argent introuvable, décision refusée, vérification requise',
            \Mockery::on(fn (array $context): bool => $context['ugc_dispute_id'] === $dispute->id && $context['owner_id'] === $deal->id),
        ]);
        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertSame($before, $this->moneyAndStates($deal));
        $this->resolve($dispute, outcome: 'favor_face')->assertOk();
    }

    public function test_the_product_only_settlement_refuses_a_paid_booking(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');

        $this->expectException(\LogicException::class);
        app(UgcRefundService::class)->settleDisputeOnProductOnlyBooking($deal, 1);
    }

    // --- Conséquences lues par l'admin ---

    public function test_the_consequences_of_a_paid_booking(): void
    {
        $this->makeDispute($this->makeReceivedDeal('paid_booking'));

        $this->assertSame([
            'outcome' => 'favor_producer',
            'title' => 'Le Producteur a raison',
            'action_label' => 'Donner raison au Producteur',
            'closes_deal' => true,
            'refund_amount' => 36000,
            'blocked_reason' => null,
            'summary' => [
                ['closed', null, 'Deal clos par litige'],
                ['wallet', '36 000 F CFA', 'rendus à Nala Cosmétiques'],
                ['fee', null, 'WeAct garde 8 000 F CFA'],
            ],
            'confirm' => [
                'title' => 'Donner raison à Nala Cosmétiques ?',
                'consequences' => [
                    ['closed', null, 'Le deal est clos. Aïcha Dossou ne livre plus de vidéo.'],
                    ['wallet', '36 000 F CFA', 'sont crédités sur le portefeuille de Nala Cosmétiques.'],
                    ['fee', null, 'WeAct garde 8 000 F CFA : 4 000 F CFA de frais et 4 000 F CFA de part de palier.'],
                    ['person', null, "Aïcha Dossou n'est pas suspendue."],
                ],
                'submit_label' => 'Clore et rendre 36 000 F CFA',
            ],
        ], $this->readable($this->producerOption()));
    }

    public function test_the_consequences_of_a_product_only_booking(): void
    {
        $this->producer->update(['agency_name' => 'Atelier Koba']);
        $this->face->update(['prenom' => 'Kossi', 'nom' => 'Amevor', 'sexe' => FaceGender::HOMME]);
        $this->makeDispute($this->makeReceivedDeal('product_booking'));

        $option = $this->readable($this->producerOption());

        $this->assertSame([
            ['closed', null, 'Deal clos par litige'],
            ['wallet', '3 000 F CFA', 'de commission rendus à Atelier Koba'],
        ], $option['summary']);
        $this->assertSame([
            ['closed', null, 'Le deal est clos. Kossi Amevor ne livre plus de vidéo.'],
            ['wallet', '3 000 F CFA', "de commission sont crédités sur le portefeuille d'Atelier Koba."],
            ['person', null, "Kossi Amevor n'est pas suspendu."],
        ], $option['confirm']['consequences']);
        $this->assertSame('Clore et rendre 3 000 F CFA', $option['confirm']['submit_label']);
    }

    public function test_the_consequences_explain_an_escrow_already_returned(): void
    {
        $this->travelTo('2026-12-22 09:00:00');
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->makeDispute($deal);
        $this->suspendFace($deal);

        $option = $this->readable($this->producerOption());

        $this->assertTrue($option['closes_deal']);
        $this->assertSame([
            ['closed', null, 'Deal clos par litige'],
            ['wallet', '0 F CFA', 'à rendre : 36 000 F CFA déjà rendus'],
        ], $option['summary']);
        $this->assertSame([
            ['closed', null, 'Le deal est clos par litige.'],
            ['wallet', '0 F CFA', "à rendre : les 36 000 F CFA ont déjà été rendus le 22 décembre 2026, à la suspension d'Aïcha Dossou."],
            ['person', null, "La suspension en cours n'est pas levée."],
        ], $option['confirm']['consequences']);
        $this->assertSame('Clore sans remboursement', $option['confirm']['submit_label']);
    }

    public function test_the_consequences_explain_an_escrow_already_paid_to_the_face(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', ['tunnel_status' => UgcTunnelStatus::Completed]);
        $deal->update(['status' => BookingStatus::Completed]);
        $deal->escrowTransaction()->update(['status' => 'released', 'released_at' => '2026-12-20 10:00:00']);
        $this->makeDispute($deal);

        $option = $this->readable($this->producerOption());

        $this->assertSame([
            ['check', null, 'Le deal est déjà terminé'],
            ['wallet', '0 F CFA', 'à rendre'],
        ], $option['summary']);
        $this->assertSame([
            ['check', null, 'Le deal est déjà terminé : il ne change pas.'],
            ['wallet', '0 F CFA', 'à rendre : les 36 000 F CFA ont déjà été versés à Aïcha Dossou le 20 décembre 2026.'],
            ['person', null, "Aïcha Dossou n'est pas suspendue."],
        ], $option['confirm']['consequences']);
    }

    // --- Rien d'autre ne bouge ---

    #[DataProvider('bookingForms')]
    public function test_the_face_is_neither_suspended_nor_penalised(string $form): void
    {
        $before = $this->face->fresh()->getAttributes();

        $this->decide($this->makeReceivedDeal($form));

        $this->assertDatabaseCount('ugc_suspensions', 0);
        $this->assertSame(0.0, $this->face->fresh()->rating_penalty);
        $this->assertSame($before, $this->face->fresh()->getAttributes());
    }

    #[DataProvider('bookingForms')]
    public function test_no_message_of_another_refund_or_cancellation_is_sent(string $form): void
    {
        Mail::fake();
        Event::fake([UgcCommissionRefunded::class, BookingCancelled::class, BookingStatusChanged::class]);
        $deal = $this->makeReceivedDeal($form);

        $this->decide($deal);

        Event::assertNotDispatched(UgcCommissionRefunded::class);
        Event::assertNotDispatched(BookingCancelled::class);
        Mail::assertOutgoingCount(2);
        Mail::assertQueued(UgcDisputeMail::class, 2);
        $this->assertDatabaseMissing('notifications', ['type' => 'ugc_commission_refunded']);
        // Les pages booking ouvertes se rafraîchissent.
        Event::assertDispatchedTimes(BookingStatusChanged::class, 1);
        Event::assertDispatched(BookingStatusChanged::class, fn (BookingStatusChanged $e): bool => $e->booking->id === $deal->id
            && $e->status === 'cancelled_by_face');
    }

    /**
     * Le rattrapage vise les bookings annulés à fedapay_transaction_id : un booking cash témoin,
     * annulé lui aussi, est bien crédité dans le même passage.
     */
    #[DataProvider('bookingForms')]
    public function test_the_catch_up_command_credits_nothing_after_the_decision(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $deal->update(['fedapay_transaction_id' => 774411]);
        $this->decide($deal);
        $before = $this->moneyAndStates($deal);

        $this->artisan('bookings:backfill-cancelled-wallet-refunds', ['--booking-id' => $deal->id])->assertSuccessful();
        $this->assertSame($before, $this->moneyAndStates($deal));

        $witness = Booking::factory()->cancelledByProducer()->withFedapayTransaction()->create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
        ]);
        EscrowTransaction::factory()->create(['booking_id' => $witness->id, 'amount' => $witness->montant_face_recoit, 'status' => 'locked']);
        $this->artisan('bookings:backfill-cancelled-wallet-refunds')->assertSuccessful();

        $this->assertSame(1, WalletTransaction::query()->where('booking_id', $witness->id)->count());
        $this->assertSame(1, WalletTransaction::query()->where('booking_id', $deal->id)->count());
    }

    /**
     * Le paiement d'origine, relu après la clôture (page de retour FedaPay rouverte, webhook
     * rejoué), n'est pas pris pour un paiement arrivé après une annulation.
     */
    #[DataProvider('bookingForms')]
    public function test_the_original_payment_seen_again_credits_nothing(string $form): void
    {
        $this->mock(FedapayService::class, fn (MockInterface $mock) => $mock->shouldReceive('retrieveTransaction')
            ->andReturn(new Transaction(['id' => 774411, 'status' => 'approved', 'reference' => 'ref_774411'])));
        $deal = $this->makeReceivedDeal($form);
        $deal->update(['fedapay_transaction_id' => 774411]);
        $this->decide($deal);
        $before = $this->moneyAndStates($deal);

        $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$deal->uuid}/payment-status")->assertOk();
        $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$deal->uuid}/commission-status")->assertOk();
        app(UgcCommissionPaymentService::class)->markBookingCommissionPaid($deal->fresh(), 'ref_774411');

        $this->assertSame($before, $this->moneyAndStates($deal));
    }

    public function test_an_image_authorisation_not_yet_effective_is_cancelled_and_an_effective_one_is_kept(): void
    {
        $pending = $this->makeReceivedDeal('paid_booking');
        $effective = $this->makeReceivedDeal('product_booking');
        $pendingContract = $this->makeSignedContract($pending);
        $effectiveContract = $this->makeSignedContract($effective, ['effective_at' => now()->subDay()]);

        $this->decide($pending);
        $this->decide($effective);

        $this->assertSame('void', $pendingContract->fresh()->status());
        $this->assertSame('effective', $effectiveContract->fresh()->status());
        $this->assertNull($effectiveContract->fresh()->voided_at);
    }

    // --- Après l'enregistrement ---

    public function test_a_failing_listener_neither_cancels_the_decision_nor_fails_the_answer(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $dispute = $this->makeDispute($deal);
        Event::listen(UgcDisputeResolved::class, function () use ($dispute): void {
            // Après le commit : la décision est déjà lisible en base.
            $this->assertSame(UgcDisputeStatus::Resolved, $dispute->fresh()->status);
            throw new \RuntimeException('Serveur d\'envoi indisponible');
        });

        $this->resolve($dispute, expectedRefund: 36000)->assertOk();

        $this->assertDecided($dispute, refunded: 36000);
        $this->assertBalances(producer: 36000, face: 0);
        $this->assertClosedByDispute($deal);
    }

    public function test_a_failing_listener_does_not_cancel_the_opening(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        Event::listen(UgcDisputeOpened::class, fn () => throw new \RuntimeException('Serveur d\'envoi indisponible'));

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/bookings/{$deal->uuid}/disputes", ['reason' => 'other', 'message' => 'Bocal cassé.'])
            ->assertCreated();

        $this->assertSame(UgcDisputeStatus::Open, UgcDispute::query()->sole()->status);
    }

    public function test_a_failing_listener_does_not_cancel_the_withdrawal(): void
    {
        $dispute = $this->makeDispute($this->makeReceivedDeal('paid_booking'));
        Event::listen(UgcDisputeWithdrawn::class, fn () => throw new \RuntimeException('Serveur d\'envoi indisponible'));

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw")
            ->assertOk();

        $this->assertSame(UgcDisputeStatus::Withdrawn, $dispute->fresh()->status);
    }

    // --- Ce que lisent les deux parties ---

    /**
     * @return array<string, array{0: string, 1: bool, 2: array<string, int|null>}>
     */
    public static function producerBalances(): array
    {
        return [
            'payant' => ['paid_booking', false, ['refunded' => 36000, 'already_refunded' => 0, 'kept' => 8000, 'paid' => 44000]],
            'payant, séquestre rendu par la suspension' => ['paid_booking', true, ['refunded' => 0, 'already_refunded' => 36000, 'kept' => 8000, 'paid' => 44000]],
            'produit seul' => ['product_booking', false, ['refunded' => 3000, 'already_refunded' => 0, 'kept' => null, 'paid' => 3000]],
        ];
    }

    /**
     * @param  array<string, int|null>  $amounts
     */
    #[DataProvider('producerBalances')]
    public function test_both_parties_read_clos_par_litige_and_only_the_producer_reads_the_amounts(string $form, bool $suspended, array $amounts): void
    {
        $deal = $this->makeReceivedDeal($form);
        if ($suspended) {
            $this->suspendFace($deal);
        }
        $this->decide($deal);

        foreach (["/api/v1/bookings/{$deal->uuid}" => 'data', '/api/v1/bookings' => 'data.0'] as $url => $path) {
            $producer = $this->actingAs($this->producerUser)->getJson($url)->assertOk()->json($path);
            $face = $this->actingAs($this->faceUser)->getJson($url)->assertOk()->json($path);

            foreach ([$producer, $face] as $booking) {
                $this->assertSame('closed_by_dispute', $booking['shipment']['tunnel_status']);
                $this->assertSame('Clos par litige', $booking['shipment']['tunnel_status_label']);
                $this->assertSame('favor_producer', $booking['ugc_dispute']['disputes'][0]['outcome']);
                $this->assertSame(self::NOTE, $booking['ugc_dispute']['disputes'][0]['admin_note']);
            }
            $this->assertSame($amounts, $producer['ugc_dispute']['disputes'][0]['amounts']);
            $this->assertNull($face['ugc_dispute']['disputes'][0]['amounts']);
        }
    }

    public function test_a_decision_that_did_not_close_the_deal_shows_no_amounts(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->resolve($this->makeDispute($deal), outcome: 'favor_face')->assertOk();

        $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonPath('data.ugc_dispute.disputes.0.amounts', null);
    }

    public function test_the_bookings_list_reads_the_escrows_in_one_query(): void
    {
        foreach (range(1, 3) as $ignored) {
            $this->decide($this->makeReceivedDeal('paid_booking'));
        }

        $this->actingAs($this->producerUser);
        DB::enableQueryLog();
        $this->getJson('/api/v1/bookings')->assertOk()->assertJsonPath('data.2.ugc_dispute.disputes.0.amounts.kept', 8000);
        $queries = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], '`escrow_transactions`'));
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
    }

    // --- Aides ---

    private function resolve(UgcDispute $dispute, ?int $expectedRefund = null, string $outcome = 'favor_producer'): TestResponse
    {
        return $this->actingAs($this->admin)->postJson("/api/v1/admin/ugc/disputes/{$dispute->uuid}/resolve", [
            'outcome' => $outcome,
            'notes' => self::NOTE,
            ...($expectedRefund === null ? [] : ['expected_refund' => $expectedRefund]),
        ]);
    }

    /** Conteste et tranche en faveur du Producteur, au montant affiché. */
    private function decide(Booking|Candidature $deal): UgcDispute
    {
        $dispute = $this->makeDispute($deal);
        $this->resolve($dispute, expectedRefund: $this->producerOption($dispute)['refund_amount'])->assertOk();

        return $dispute;
    }

    /**
     * Le choix « Le Producteur a raison » tel que la page admin le reçoit.
     *
     * @return array<string, mixed>
     */
    private function producerOption(?UgcDispute $dispute = null): array
    {
        $listed = collect($this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')->assertOk()->json('data'));
        $item = $dispute === null ? $listed->sole() : $listed->firstWhere('id', $dispute->uuid);

        return collect($item['options'])->firstWhere('outcome', 'favor_producer');
    }

    /** Vraie suspension pour délai dépassé, et sa reprise en retard le cas échéant. */
    private function suspendFace(Booking|Candidature $deal, bool $resumed = false): void
    {
        $service = app(UgcSuspensionService::class);
        $service->suspendForOverdueShipment($deal->shipment()->first());
        $this->assertSame(UgcTunnelStatus::Suspended, $deal->shipment()->first()->tunnel_status);

        if ($resumed) {
            $this->assertSame('resumed', $service->resumeForLateCompletion(UgcSuspension::query()->sole()));
            $this->assertSame(UgcTunnelStatus::Received, $deal->shipment()->first()->tunnel_status);
        }
    }

    /**
     * Deal, envoi, séquestre, soldes et journaux d'argent.
     *
     * @return array<string, mixed>
     */
    private function moneyAndStates(Booking|Candidature $deal): array
    {
        return [
            'deal' => $deal->fresh()->getAttributes(),
            'shipment' => $deal->shipment()->first()->getAttributes(),
            'escrow' => $deal->escrowTransaction()->first()?->getAttributes(),
            'balances' => [(int) $this->producerUser->fresh()->balance, (int) $this->faceUser->fresh()->balance],
            'wallet_transactions' => DB::table('wallet_transactions')->count(),
            'financial_events' => DB::table('financial_events')->count(),
        ];
    }

    /**
     * Espaces insécables rendues ordinaires, et lignes réduites à [icône, début en gras, texte].
     *
     * @param  array<string, mixed>  $option
     * @return array<string, mixed>
     */
    private function readable(array $option): array
    {
        array_walk_recursive($option, function (mixed &$value): void {
            $value = is_string($value) ? str_replace(["\u{00A0}", "\u{202F}"], ' ', $value) : $value;
        });
        $lines = fn (array $list): array => array_map(array_values(...), $list);
        $option['summary'] = $lines($option['summary']);
        $option['confirm']['consequences'] = $lines($option['confirm']['consequences']);

        return $option;
    }

    private function assertDecided(UgcDispute $dispute, int $refunded): void
    {
        $this->assertDatabaseHas('ugc_disputes', [
            'id' => $dispute->id,
            'status' => 'resolved',
            'outcome' => 'favor_producer',
            'admin_note' => self::NOTE,
            'resolved_by_admin_id' => $this->admin->id,
            'resolved_at' => now(),
            'refunded_amount' => $refunded,
        ]);
    }

    private function assertBalances(int $producer, int $face): void
    {
        $this->assertSame(
            ['producteur' => $producer, 'face' => $face],
            ['producteur' => (int) $this->producerUser->fresh()->balance, 'face' => (int) $this->faceUser->fresh()->balance],
        );
    }

    private function assertClosedByDispute(Booking|Candidature $deal): void
    {
        $fresh = $deal->fresh();
        $this->assertSame('cancelled_by_face', $fresh->status->value);
        $this->assertSame(UgcTunnelStatus::ClosedByDispute, $fresh->shipment->tunnel_status);
        $this->assertNull($fresh->cancellation_reason);
        $this->assertNull($fresh->custom_cancellation_reason);
        $this->assertNull($fresh->settlement_due_at);
    }

    /** Une seule écriture de portefeuille et une seule ligne d'audit, propres au litige. */
    private function assertSingleCredit(Booking|Candidature $deal, UgcDispute $dispute, int $amount): void
    {
        $credit = WalletTransaction::query()->sole();
        $this->assertSame(
            [$this->producerUser->id, $deal->id, 'credit', $amount, 'Remboursement suite à un litige UGC'],
            [$credit->user_id, $credit->booking_id, $credit->type, $credit->amount, $credit->description],
        );

        $event = FinancialEvent::query()->sole();
        $this->assertSame(['refund', $deal->id, $amount], [$event->type->value, $event->booking_id, $event->amount]);
        $this->assertSame('ugc_dispute', $event->metadata['kind']);
        $this->assertSame($dispute->id, $event->metadata['ugc_dispute_id']);
    }
}
