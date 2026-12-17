<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Events\BookingCancelled;
use App\Events\BookingStatusChanged;
use App\Events\UgcCommissionRefunded;
use App\Mail\UgcDisputeMail;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\Shipment;
use App\Models\UgcDispute;
use App\Models\UgcSuspension;
use App\Models\WalletTransaction;
use App\Services\EscrowService;
use App\Services\FedapayService;
use App\Services\MissionPaymentService;
use App\Services\Ugc\UgcCommissionPaymentService;
use App\Services\WalletService;
use FedaPay\Transaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ImageContract\Concerns\BuildsImageContracts;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Produit non reçu, raison à la Face (#271) : le deal est clos par litige comme pour une réception
 * contestée, sauf que la commission d'un booking produit seul n'est pas rendue. Montants de
 * référence : voir BuildsUgcDisputes.
 */
class AdminUgcDisputeNotReceivedForFaceTest extends TestCase
{
    use BuildsImageContracts;
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
    }

    // --- Mouvements d'argent ---

    /**
     * @return array<string, array{0: string, 1: int, 2: string, 3: string|null}>
     */
    public static function closures(): array
    {
        return [
            'booking produit seul : commission non rendue' => ['product_booking', 0, 'cancelled_by_producer', null],
            'booking payant' => ['paid_booking', 36000, 'cancelled_by_producer', 'refunded'],
            'mission produit seul' => ['product_mission', 0, 'cancelled', null],
            'mission payante' => ['paid_mission', 36000, 'cancelled', 'refunded'],
        ];
    }

    #[DataProvider('closures')]
    public function test_the_deal_is_closed_and_only_the_escrow_goes_back_to_the_producer(string $form, int $refund, string $status, ?string $escrow): void
    {
        $deal = $this->makeShippedDeal($form);
        $dispute = $this->report($deal);

        $this->giveReason($dispute, $refund)
            ->assertOk()
            ->assertJsonPath('message', 'Décision enregistrée.')
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.outcome_label', 'La Face a raison')
            ->assertJsonPath('data.options', []);

        $this->assertDecided($dispute, refunded: $refund, outcome: 'favor_face');
        $this->assertBalances(producer: $refund, face: 0);
        $this->assertClosed($deal, $status);
        $this->assertSame($escrow, $this->escrowStatus($deal));
        $this->assertMoneyWrites($dispute, $refund);
        $this->assertCommissionNotReturned($deal);
        $this->assertDatabaseCount('ugc_suspensions', 0);
        $this->assertDatabaseCount('product_photos', 0);
    }

    /** Témoin : le même booking, réception contestée et raison au Producteur, rend la commission. */
    public function test_the_same_product_only_booking_gets_its_commission_back_when_the_reception_is_contested(): void
    {
        $this->decide($this->makeReceivedDeal('product_booking'));

        $this->assertBalances(producer: 3000, face: 0);
    }

    public function test_a_commission_not_recorded_as_paid_does_not_block_a_closure_that_returns_nothing(): void
    {
        $deal = $this->makeShippedDeal('product_booking');
        $deal->update(['commission_paid_at' => null]);

        $this->decideForFace($deal);

        $this->assertBalances(producer: 0, face: 0);
        $this->assertClosed($deal, 'cancelled_by_producer');
    }

    public function test_a_place_marked_in_progress_is_closed_the_same_way(): void
    {
        $deal = $this->makeShippedDeal('paid_mission');
        $deal->update(['status' => CandidatureStatus::InProgress]);

        $this->decideForFace($deal);

        $this->assertBalances(producer: 36000, face: 0);
        $this->assertClosed($deal, 'cancelled');
    }

    public function test_a_deal_that_already_ended_records_the_decision_and_moves_nothing(): void
    {
        $deal = $this->makeShippedDeal('paid_booking');
        $dispute = $this->report($deal);
        $deal->update(['status' => BookingStatus::CancelledByProducer]);
        $before = $this->moneyAndStates($deal);

        $option = $this->readable($this->option('favor_face'));
        $this->assertFalse($option['closes_deal']);
        $this->assertSame('Enregistrer la décision', $option['confirm']['submit_label']);
        $this->assertSame(['check', null, 'Le deal est déjà terminé : il ne change pas.'], $option['confirm']['consequences'][0]);
        $this->giveReason($dispute, 0)->assertOk();

        $this->assertDecided($dispute, refunded: 0, outcome: 'favor_face');
        $this->assertSame($before, $this->moneyAndStates($deal));
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_replayed_decision_moves_nothing_more(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $dispute = $this->decideForFace($deal);
        $before = $this->moneyAndStates($deal);

        foreach ([0, 36000] as $expected) {
            $this->giveReason($dispute, $expected)
                ->assertConflict()
                ->assertJsonPath('error.message', 'Vous avez déjà tranché ce litige.');
        }
        $this->resolve($dispute, outcome: 'favor_producer')->assertConflict();

        $this->assertSame($before, $this->moneyAndStates($deal));
    }

    /**
     * @return array<string, array{0: string, 1: class-string<Model>}>
     */
    public static function failingWrites(): array
    {
        return [
            'booking payant, portefeuille' => ['paid_booking', WalletTransaction::class],
            'booking payant, booking' => ['paid_booking', Booking::class],
            'booking payant, litige' => ['paid_booking', UgcDispute::class],
            'booking produit seul, envoi' => ['product_booking', Shipment::class],
            'booking produit seul, litige' => ['product_booking', UgcDispute::class],
            'mission payante, portefeuille' => ['paid_mission', WalletTransaction::class],
            'mission payante, litige' => ['paid_mission', UgcDispute::class],
            'mission produit seul, réouverture' => ['product_mission', Mission::class],
        ];
    }

    /**
     * @param  class-string<Model>  $failing
     */
    #[DataProvider('failingWrites')]
    public function test_a_failed_write_cancels_the_whole_decision(string $form, string $failing): void
    {
        $deal = $this->makeShippedDeal($form);
        $this->fillMission($deal);
        $dispute = $this->report($deal);
        $amount = $this->option('favor_face')['refund_amount'];
        $before = $this->moneyAndStates($deal);
        $broken = true;
        $failing::saving(function () use (&$broken): void {
            if ($broken) {
                throw new \RuntimeException('Base indisponible');
            }
        });

        $this->giveReason($dispute, $amount)->assertInternalServerError();

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertNull($dispute->fresh()->refunded_amount);
        $this->assertSame($before, $this->moneyAndStates($deal));

        $broken = false;
        $this->giveReason($dispute, $amount)->assertOk();
        $this->assertBalances(producer: $amount, face: 0);
    }

    // --- Montant annoncé, montant crédité ---

    /**
     * @return array<string, array{0: string}>
     */
    public static function paidForms(): array
    {
        return ['booking payant' => ['paid_booking'], 'mission payante' => ['paid_mission']];
    }

    #[DataProvider('paidForms')]
    public function test_an_amount_that_changed_since_the_display_is_shown_again_before_anything_is_recorded(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $dispute = $this->report($deal);
        $this->assertSame(36000, $this->option('favor_face')['refund_amount']);
        $this->returnEscrow($deal);
        $before = $this->moneyAndStates($deal);

        $this->giveReason($dispute, 36000)
            ->assertConflict()
            ->assertJsonPath('error.dispute.status', 'open')
            ->assertJsonPath('error.dispute.options.1.outcome', 'favor_face')
            ->assertJsonPath('error.dispute.options.1.refund_amount', 0);
        $this->assertSame($before, $this->moneyAndStates($deal));

        $this->giveReason($dispute, 0)->assertOk();
        $this->assertBalances(producer: 36000, face: 0);
        $this->assertClosed($deal, $deal instanceof Booking ? 'cancelled_by_producer' : 'cancelled');
    }

    #[DataProvider('paidForms')]
    public function test_money_is_never_returned_without_having_been_announced(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $dispute = $this->report($deal);

        $this->resolve($dispute, outcome: 'favor_face')->assertConflict();
        $this->giveReason($dispute, 35999)->assertConflict();

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertBalances(producer: 0, face: 0);
    }

    /**
     * @return array<string, array{0: string, 1: \Closure(Booking|Candidature): mixed, 2: string}>
     */
    public static function missingMoney(): array
    {
        return [
            'booking sans séquestre' => [
                'paid_booking',
                fn (Booking $b) => $b->escrowTransaction()->delete(),
                'Le séquestre de ce booking n\'est ni bloqué ni déjà rendu. Faites vérifier le booking par l\'équipe technique avant de donner raison à la Face.',
            ],
            'place sans séquestre' => [
                'paid_mission',
                fn (Candidature $c) => $c->paymentEntry()->delete(),
                'Le séquestre de cette place est introuvable ou ne correspond pas à la mission. Faites vérifier la mission par l\'équipe technique avant de donner raison à la Face.',
            ],
        ];
    }

    /**
     * @param  \Closure(Booking|Candidature): mixed  $break
     */
    #[DataProvider('missingMoney')]
    public function test_a_deal_whose_money_is_missing_is_never_closed_silently(string $form, \Closure $break, string $message): void
    {
        $deal = $this->makeShippedDeal($form);
        $dispute = $this->report($deal);
        $break($deal);
        $before = $this->moneyAndStates($deal);

        $this->assertSame($message, $this->option('favor_face')['blocked_reason']);
        $this->giveReason($dispute, 0)->assertUnprocessable()->assertJsonPath('error.message', $message);

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertSame($before, $this->moneyAndStates($deal));
    }

    // --- La place de mission ---

    /**
     * Mêmes conditions que pour une réception contestée. Cotonou est à UTC+1.
     *
     * @return array<string, array{0: string, 1: MissionStatus, 2: int, 3: MissionStatus, 4: string|null}>
     */
    public static function places(): array
    {
        [$closed, $published, $completed] = [MissionStatus::Closed, MissionStatus::Published, MissionStatus::Completed];

        return [
            'mission pleine, dernière minute du dernier jour' => ['2026-12-20 22:59:59', $closed, 1, $published, '2026-12-20'],
            'mission pleine, première seconde du lendemain' => ['2026-12-20 23:00:00', $closed, 1, $closed, null],
            'mission encore ouverte' => ['2026-12-16 10:00:00', $published, 2, $published, '2026-12-20'],
            'mission déjà terminée' => ['2026-12-16 10:00:00', $completed, 1, $completed, null],
        ];
    }

    #[DataProvider('places')]
    public function test_the_place_reopens_as_announced(string $now, MissionStatus $status, int $places, MissionStatus $after, ?string $openUntil): void
    {
        $this->travelTo($now);
        foreach (['product_mission', 'paid_mission'] as $form) {
            $deal = $this->makeShippedDeal($form);
            $deal->mission->update(['status' => $status, 'nombre_faces_voulu' => $places, 'date_limite_candidature' => '2026-12-20']);

            $dispute = $this->report($deal);
            $announced = array_column($this->readable($this->option('favor_face', $dispute))['confirm']['consequences'], 2, 0)['place'];
            $this->giveReason($dispute, $form === 'paid_mission' ? 36000 : 0)->assertOk();

            $this->assertSame($openUntil !== null, str_starts_with($announced, 'La place est rouverte'), $announced);
            $this->assertSame($openUntil, $dispute->fresh()->place_reopened_until?->toDateString());
            $this->assertSame($after, $deal->mission()->firstOrFail()->status);
        }
    }

    // --- Conséquences lues par l'admin ---

    public function test_the_consequences_of_a_paid_booking(): void
    {
        $this->report($this->makeShippedDeal('paid_booking'));

        $this->assertSame([
            'outcome' => 'favor_face',
            'title' => 'La Face a raison',
            'action_label' => 'Donner raison à la Face',
            'closes_deal' => true,
            'refund_amount' => 36000,
            'blocked_reason' => null,
            'summary' => [
                ['closed', null, 'Deal clos par litige'],
                ['wallet', '36 000 F CFA', 'rendus à Nala Cosmétiques'],
                ['fee', null, 'WeAct garde 8 000 F CFA'],
            ],
            'confirm' => [
                'title' => 'Donner raison à Aïcha Dossou ?',
                'consequences' => [
                    ['closed', null, "Le deal est clos. Aïcha Dossou n'a pas de vidéo à livrer et garde son accès à l'UGC."],
                    ['wallet', '36 000 F CFA', 'sont crédités sur le portefeuille de Nala Cosmétiques.'],
                    ['fee', null, 'WeAct garde 8 000 F CFA : 4 000 F CFA de frais et 4 000 F CFA de part de palier.'],
                ],
                'submit_label' => 'Clore et rendre 36 000 F CFA',
            ],
        ], $this->readable($this->option('favor_face')));
    }

    public function test_the_consequences_of_a_product_only_booking_say_that_the_commission_is_kept(): void
    {
        $this->report($this->makeShippedDeal('product_booking'));

        $option = $this->readable($this->option('favor_face'));

        $this->assertSame(0, $option['refund_amount']);
        $this->assertSame([
            ['closed', null, 'Deal clos par litige'],
            ['wallet', '0 F CFA', 'à rendre : commission non rendue'],
        ], $option['summary']);
        $this->assertSame([
            ['closed', null, "Le deal est clos. Aïcha Dossou n'a pas de vidéo à livrer et garde son accès à l'UGC."],
            ['wallet', '0 F CFA', 'à rendre : WeAct garde la commission de 3 000 F CFA.'],
        ], $option['confirm']['consequences']);
        $this->assertSame('Clore sans remboursement', $option['confirm']['submit_label']);
    }

    public function test_the_consequences_of_a_product_only_place(): void
    {
        $deal = $this->makeShippedDeal('product_mission');
        $deal->mission->update(['date_limite_candidature' => '2099-12-20']);
        $this->report($deal);

        $this->assertSame([
            ['closed', null, "Le deal est clos. Aïcha Dossou n'a pas de vidéo à livrer et garde son accès à l'UGC."],
            ['wallet', '0 F CFA', 'à rendre : la commission couvre toutes les places de la mission.'],
            ['place', null, 'La place est rouverte aux candidatures jusqu\'au 20 décembre 2099.'],
        ], $this->readable($this->option('favor_face'))['confirm']['consequences']);
    }

    /** Suspendue par un autre deal : lui promettre son accès serait faux. */
    public function test_a_suspended_face_is_not_said_to_keep_her_access(): void
    {
        $late = $this->makeReceivedDeal('product_booking', ['recu_le' => now()->subDays(8)]);
        $this->suspendFace($late);
        $deal = $this->makeShippedDeal('paid_booking');
        $dispute = $this->report($deal);

        $this->assertSame([
            ['closed', null, "Le deal est clos. Aïcha Dossou n'a pas de vidéo à livrer."],
            ['wallet', '36 000 F CFA', 'sont crédités sur le portefeuille de Nala Cosmétiques.'],
            ['fee', null, 'WeAct garde 8 000 F CFA : 4 000 F CFA de frais et 4 000 F CFA de part de palier.'],
            ['person', null, "La suspension en cours n'est pas levée."],
        ], $this->readable($this->option('favor_face'))['confirm']['consequences']);

        $this->giveReason($dispute, 36000)->assertOk();
        $this->assertNull(UgcSuspension::query()->sole()->reactivated_at);
        $this->assertClosed($deal, 'cancelled_by_producer');
    }

    /** Un envoi jamais reçu ne suspend pas la Face : le séquestre déjà rendu ne lui est pas imputé. */
    public function test_an_escrow_already_returned_is_not_blamed_on_a_suspension(): void
    {
        $this->travelTo('2026-12-22 09:00:00');
        $deal = $this->makeShippedDeal('paid_booking');
        $this->report($deal);
        $this->returnEscrow($deal);

        $option = $this->readable($this->option('favor_face'));

        $this->assertSame([
            ['closed', null, 'Le deal est clos par litige.'],
            ['wallet', '0 F CFA', 'à rendre : les 36 000 F CFA ont déjà été rendus le 22 décembre 2026.'],
            ['person', null, "Aïcha Dossou n'est pas suspendue."],
        ], $option['confirm']['consequences']);
        $this->assertSame('Clore sans remboursement', $option['confirm']['submit_label']);
    }

    // --- Ce que les parties apprennent de la vraie décision ---

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function producerMessages(): array
    {
        return [
            'booking produit seul : commission gardée' => ['product_booking', 'La commission de 3 000 F CFA n\'est pas rendue.'],
            'booking payant' => ['paid_booking', '36 000 F CFA ont été crédités sur votre portefeuille. WeAct garde 8 000 F CFA sur les 44 000 F CFA payés.'],
            'mission produit seul' => ['product_mission', 'La commission de la mission couvre toutes les places, elle n\'est donc pas rendue.'],
            'mission payante' => ['paid_mission', '36 000 F CFA ont été crédités sur votre portefeuille. WeAct garde 8 000 F CFA sur les 44 000 F CFA payés.'],
        ];
    }

    #[DataProvider('producerMessages')]
    public function test_the_producer_is_told_what_was_really_returned(string $form, string $money): void
    {
        $this->decideForFace($this->makeShippedDeal($form));

        $message = fn (int $userId): string => str_replace(["\u{00A0}", "\u{202F}"], ' ', Notification::query()
            ->where('user_id', $userId)->where('type', 'ugc_dispute_resolved')->sole()->data['message']);
        $this->assertStringContainsString($money, $message($this->producerUser->id));
        $this->assertStringContainsString('Vous n\'avez pas de vidéo à envoyer.', $message($this->faceUser->id));
        $this->assertStringNotContainsString('F CFA', $message($this->faceUser->id));
    }

    // --- Rien d'autre ne bouge ---

    #[DataProvider('ugcDealForms')]
    public function test_no_message_of_another_refund_or_cancellation_is_sent(string $form): void
    {
        Mail::fake();
        Event::fake([UgcCommissionRefunded::class, BookingCancelled::class, BookingStatusChanged::class]);
        $deal = $this->makeShippedDeal($form);

        $this->decideForFace($deal);

        Event::assertNotDispatched(UgcCommissionRefunded::class);
        Event::assertNotDispatched(BookingCancelled::class);
        foreach (['mission_candidature_slot_released', 'mission_candidature_refunded', 'ugc_commission_refunded', 'booking_cancelled'] as $type) {
            $this->assertDatabaseMissing('notifications', ['type' => $type]);
        }
        Event::assertDispatchedTimes(BookingStatusChanged::class, $deal instanceof Booking ? 1 : 0);
    }

    /**
     * Un booking produit seul clos sans remboursement ressemble à un booking annulé jamais
     * remboursé : aucune commande ne doit le « rattraper ».
     */
    #[DataProvider('ugcDealForms')]
    public function test_no_command_moves_anything_after_the_decision(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $this->fillMission($deal);
        if ($deal instanceof Booking) {
            $deal->update(['fedapay_transaction_id' => 774411]);
        }
        $this->decideForFace($deal);
        $before = $this->moneyAndStates($deal);

        foreach ([1, 60] as $days) {
            $this->travel($days)->days();
            foreach ([
                'bookings:backfill-cancelled-wallet-refunds',
                'bookings:settle-disputes',
                'ugc:expire-unaccepted-deals',
                'ugc:expire-unreconfirmed-candidatures',
                'ugc:process-deadlines',
                'ugc:enforce-suspensions',
                'missions:complete-finished-ugc',
            ] as $command) {
                $this->artisan($command)->assertSuccessful();
            }
        }

        // Date limite passée, plus aucune place engagée : la mission se clôture (#290), rien d'autre ne bouge.
        if ($deal instanceof Candidature) {
            $before['mission'] = [...$before['mission'], 'status' => 'closed', 'updated_at' => $deal->mission()->firstOrFail()->getAttributes()['updated_at']];
        }
        $this->assertSame($before, $this->moneyAndStates($deal));
        $this->assertDatabaseCount('ugc_suspensions', 0);
    }

    /** Le paiement d'origine relu après la clôture n'est pas un paiement arrivé trop tard. */
    #[DataProvider('ugcDealForms')]
    public function test_the_original_payment_seen_again_credits_nothing(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $id = $deal instanceof Booking ? 774411 : (int) "99{$deal->id}";
        $this->mock(FedapayService::class, fn (MockInterface $mock) => $mock->shouldReceive('retrieveTransaction')
            ->andReturn(new Transaction(['id' => $id, 'status' => 'approved', 'reference' => 'ref', 'amount' => 44000])));
        if ($deal instanceof Booking) {
            $deal->update(['fedapay_transaction_id' => $id]);
        }
        $this->decideForFace($deal);
        $before = $this->moneyAndStates($deal);

        $this->actingAs($this->producerUser);
        if ($deal instanceof Booking) {
            $this->getJson("/api/v1/bookings/{$deal->uuid}/payment-status")->assertOk();
            $this->getJson("/api/v1/bookings/{$deal->uuid}/commission-status")->assertOk();
            app(UgcCommissionPaymentService::class)->markBookingCommissionPaid($deal->fresh(), 'ref');
        } elseif ($form === 'paid_mission') {
            $this->getJson("/api/v1/producer/candidatures/{$deal->uuid}/payment-status")->assertOk();
            app(MissionPaymentService::class)->markUgcMissionCandidaturePaid($deal->paymentEntry()->first(), 'ref', 44000);
        } else {
            app(UgcCommissionPaymentService::class)->markMissionCommissionPaid($deal->mission()->first(), 'ref');
        }

        $this->assertSame($before, $this->moneyAndStates($deal));
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_image_authorisation_is_cancelled(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $contract = $deal instanceof Booking ? $this->makeSignedContract($deal) : $this->makeCandidatureContract($deal);

        $this->decideForFace($deal);

        $this->assertSame('void', $contract->fresh()->status());
    }

    // --- Ce que lisent les deux parties ---

    /**
     * @return array<string, array{0: string, 1: array<string, int|null>}>
     */
    public static function producerBalances(): array
    {
        return [
            'booking produit seul' => ['product_booking', ['refunded' => 0, 'already_refunded' => 0, 'kept' => 3000, 'paid' => 3000]],
            'booking payant' => ['paid_booking', ['refunded' => 36000, 'already_refunded' => 0, 'kept' => 8000, 'paid' => 44000]],
            'mission produit seul' => ['product_mission', ['refunded' => 0, 'already_refunded' => 0, 'kept' => null, 'paid' => null]],
            'mission payante' => ['paid_mission', ['refunded' => 36000, 'already_refunded' => 0, 'kept' => 8000, 'paid' => 44000]],
        ];
    }

    /**
     * @param  array<string, int|null>  $amounts
     */
    #[DataProvider('producerBalances')]
    public function test_both_parties_read_clos_par_litige_and_only_the_producer_reads_the_amounts(string $form, array $amounts): void
    {
        $deal = $this->makeShippedDeal($form);
        $this->decideForFace($deal);

        $producer = $this->dealSeenBy($deal, producer: true);
        $face = $this->dealSeenBy($deal, producer: false);

        foreach ([$producer, $face] as $seen) {
            $this->assertSame('Clos par litige', $seen['shipment']['tunnel_status_label']);
            $this->assertSame('favor_face', $seen['ugc_dispute']['disputes'][0]['outcome']);
            $this->assertSame(self::NOTE, $seen['ugc_dispute']['disputes'][0]['admin_note']);
        }
        $this->assertSame($amounts, $producer['ugc_dispute']['disputes'][0]['amounts']);
        $this->assertNull($face['ugc_dispute']['disputes'][0]['amounts']);
        $this->assertSame('already_used', $face['ugc_dispute']['report']['blocked_reason']);
    }

    /** Inventaire complet, sans doublure d'événement : un message de litige par partie, rien d'autre. */
    #[DataProvider('ugcDealForms')]
    public function test_each_party_receives_the_dispute_message_and_nothing_else(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $dispute = $this->makeDispute($deal, UgcDisputeType::ProductNotReceived);
        $amount = $this->option('favor_face', $dispute)['refund_amount'];
        $before = (int) Notification::query()->max('id');
        $sent = Mail::fake();

        $this->resolve($dispute, $amount, 'favor_face')->assertOk();

        $received = Notification::query()->where('id', '>', $before)->get();
        $this->assertEqualsCanonicalizing(
            [[$this->producerUser->id, 'ugc_dispute_resolved'], [$this->faceUser->id, 'ugc_dispute_resolved']],
            $received->map(fn (Notification $notification): array => [$notification->user_id, $notification->type])->all(),
        );
        Mail::assertQueued(UgcDisputeMail::class, 2);
        $sent->assertOutgoingCount(2);
    }

    // --- Aides ---

    private function report(Booking|Candidature $deal): UgcDispute
    {
        return $this->makeDispute($deal, UgcDisputeType::ProductNotReceived);
    }

    private function giveReason(UgcDispute $dispute, int $expectedRefund): \Illuminate\Testing\TestResponse
    {
        return $this->resolve($dispute, $expectedRefund, 'favor_face');
    }

    private function decideForFace(Booking|Candidature $deal): UgcDispute
    {
        return $this->decide($deal, UgcDisputeType::ProductNotReceived, 'favor_face');
    }

    /** Séquestre rendu hors du litige, par le vrai service : la suspension ne vise pas un envoi non reçu. */
    private function returnEscrow(Booking|Candidature $deal): void
    {
        DB::transaction(fn () => $deal instanceof Booking
            ? app(EscrowService::class)->refundUgcSuspensionToProducer($deal->fresh(), app(WalletService::class))
            : app(MissionPaymentService::class)->refundUgcCandidatureEscrow($deal->fresh(), 'ugc_suspension'));
        $this->assertBalances(producer: 36000, face: 0);
    }

    private function fillMission(Booking|Candidature $deal): void
    {
        if ($deal instanceof Candidature) {
            $deal->mission->update(['nombre_faces_voulu' => 1, 'status' => MissionStatus::Closed]);
        }
    }

    private function escrowStatus(Booking|Candidature $deal): ?string
    {
        return $deal instanceof Booking
            ? $deal->escrowTransaction()->first()?->status
            : $deal->paymentEntry()->first()?->escrow_status->value;
    }

    private function assertClosed(Booking|Candidature $deal, string $status): void
    {
        $fresh = $deal->fresh();
        $this->assertSame($status, $fresh->status->value);
        $this->assertSame(UgcTunnelStatus::ClosedByDispute, $fresh->shipment->tunnel_status);
        $this->assertNull($fresh->shipment->recu_le);
        if ($deal instanceof Booking) {
            $this->assertSame([null, null, null], [$fresh->cancellation_reason, $fresh->custom_cancellation_reason, $fresh->settlement_due_at]);
        }
    }

    private function assertCommissionNotReturned(Booking|Candidature $deal): void
    {
        $holder = $deal instanceof Booking ? $deal->fresh() : $deal->mission()->firstOrFail();
        $this->assertNull($holder->commission_refunded_at);
        $this->assertNull($holder->commission_refund_requested_at);
    }

    private function assertMoneyWrites(UgcDispute $dispute, int $refund): void
    {
        if ($refund === 0) {
            $this->assertDatabaseCount('wallet_transactions', 0);
            $this->assertDatabaseCount('financial_events', 0);

            return;
        }

        $credit = WalletTransaction::query()->sole();
        $this->assertSame(
            [$this->producerUser->id, 'credit', $refund, 'Remboursement suite à un litige UGC'],
            [$credit->user_id, $credit->type, $credit->amount, $credit->description],
        );
        $event = FinancialEvent::query()->sole();
        $this->assertSame(['refund', $refund, $dispute->id], [$event->type->value, $event->amount, $event->metadata['ugc_dispute_id']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function dealSeenBy(Booking|Candidature $deal, bool $producer): array
    {
        [$url, $path] = match (true) {
            $deal instanceof Booking => ["/api/v1/bookings/{$deal->uuid}", 'data'],
            $producer => ["/api/v1/producer/missions/{$deal->mission->uuid}/candidatures", 'data.0'],
            default => ['/api/v1/face/candidatures', 'data.0'],
        };

        return $this->actingAs($producer ? $this->producerUser : $this->faceUser)->getJson($url)->assertOk()->json($path);
    }
}
