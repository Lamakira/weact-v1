<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcTunnelStatus;
use App\Events\UgcCommissionRefunded;
use App\Exceptions\UgcDisputeSettlementRefused;
use App\Mail\UgcDisputeMail;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\MissionPayment;
use App\Models\MissionPaymentCandidature;
use App\Models\Shipment;
use App\Models\UgcDispute;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\FedapayService;
use App\Services\MissionPaymentService;
use FedaPay\Transaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ImageContract\Concerns\BuildsImageContracts;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Réception contestée sur une place de mission, raison au Producteur (#270) : le deal est clos par
 * litige, le séquestre de cette Face revient au Producteur (rien en produit seul) et la place est
 * rouverte si la mission accepte encore des candidatures. Montants : voir BuildsUgcDisputes.
 */
class AdminUgcDisputeForProducerMissionTest extends TestCase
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

    public function test_a_paid_place_is_closed_and_its_escrow_goes_back_to_the_producer(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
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
        $this->assertDatabaseHas('mission_payment_candidatures', [
            'candidature_id' => $deal->id, 'montant_face_recoit' => 36000, 'escrow_status' => 'refunded', 'refunded_at' => now(), 'released_at' => null,
        ]);
        $this->assertSingleCredit($deal, $dispute);
    }

    public function test_a_place_marked_in_progress_is_closed_the_same_way(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $deal->update(['status' => CandidatureStatus::InProgress]);

        $this->decide($deal);

        $this->assertBalances(producer: 36000, face: 0);
        $this->assertClosedByDispute($deal);
    }

    public function test_a_product_only_place_is_closed_and_nothing_is_returned(): void
    {
        $deal = $this->makeReceivedDeal('product_mission');
        $dispute = $this->makeDispute($deal);

        $this->resolve($dispute, expectedRefund: 0)->assertOk();

        $this->assertDecided($dispute, refunded: 0);
        $this->assertBalances(producer: 0, face: 0);
        $this->assertClosedByDispute($deal);
        $this->assertNull($deal->mission()->first()->commission_refunded_at);
        $this->assertNoMoneyMoved();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function missionForms(): array
    {
        return ['produit seul' => ['product_mission'], 'payante' => ['paid_mission']];
    }

    #[DataProvider('missionForms')]
    public function test_the_other_place_of_the_mission_does_not_change(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $other = $this->otherPlace($deal, ['tunnel_status' => UgcTunnelStatus::Received]);
        $deal->mission->update(['status' => MissionStatus::Closed]);
        $before = $this->placeState($other);

        $this->decide($deal);

        $this->assertClosedByDispute($deal);
        $this->assertSame($before, $this->placeState($other));
        $this->assertSame(0, (int) $other->face->user->fresh()->balance);
        $this->assertMissionStatus(MissionStatus::Published, $deal);
        $this->assertSame(2, $deal->mission()->first()->nombre_faces_voulu);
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
        $deal = $this->makeReceivedDeal('paid_mission');
        $deal->mission->update(['commission_paid_at' => now()->subDays(12)]);
        $dispute = $this->makeDispute($deal);
        $this->suspendFace($deal, $resumed);

        $this->resolve($dispute, expectedRefund: 0)->assertOk();

        $this->assertDecided($dispute, refunded: 0);
        $this->assertBalances(producer: 36000, face: 0);
        $this->assertClosedByDispute($deal);
        $this->assertDatabaseHas('mission_payment_candidatures', ['candidature_id' => $deal->id, 'escrow_status' => 'refunded']);
        // Le seul mouvement reste celui de la suspension, avec son libellé et son audit d'origine.
        $this->assertSame(
            'Remboursement : vidéo UGC non livrée dans les délais',
            WalletTransaction::query()->sole()->description,
        );
        $this->assertSame('ugc_suspension', FinancialEvent::query()->sole()->metadata['reason']);
        $this->assertNull(UgcSuspension::query()->sole()->reactivated_at, 'La suspension posée n\'est pas levée.');
    }

    public function test_a_place_that_already_ended_records_the_decision_and_moves_nothing(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission', ['tunnel_status' => UgcTunnelStatus::Completed]);
        DB::transaction(fn () => app(MissionPaymentService::class)->releaseUgcCandidatureEscrow($deal));
        $dispute = $this->makeDispute($deal);
        $before = $this->moneyAndStates($deal);

        $option = $this->readable($this->producerOption());
        $this->assertFalse($option['closes_deal']);
        $this->assertSame([
            ['check', null, 'Le deal est déjà terminé'],
            ['wallet', '0 F CFA', 'à rendre'],
        ], $option['summary'], 'Aucune place ne se libère.');
        $this->resolve($dispute, expectedRefund: 0)->assertOk();

        $this->assertDecided($dispute, refunded: 0);
        $this->assertNull($dispute->fresh()->place_reopened_until);
        $this->assertBalances(producer: 0, face: 36000);
        $this->assertSame($before, $this->moneyAndStates($deal));
    }

    #[DataProvider('missionForms')]
    public function test_a_replayed_decision_credits_nothing_more(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $dispute = $this->makeDispute($deal);
        $amount = $this->producerOption()['refund_amount'];
        $this->resolve($dispute, expectedRefund: $amount)->assertOk();
        $before = $this->moneyAndStates($deal);

        foreach ([$amount, 0, 36000] as $expected) {
            $this->resolve($dispute, expectedRefund: $expected)
                ->assertConflict()
                ->assertJsonPath('error.message', 'Vous avez déjà tranché ce litige.');
        }
        $this->resolve($dispute, outcome: 'favor_face')->assertConflict();

        $this->assertSame($before, $this->moneyAndStates($deal));
        $this->assertDecided($dispute, refunded: $amount);
    }

    /**
     * Chaque écriture de la décision, de la première à la dernière.
     *
     * @return array<string, array{0: string, 1: class-string<Model>}>
     */
    public static function failingWrites(): array
    {
        return [
            'écriture du portefeuille' => ['paid_mission', WalletTransaction::class],
            'séquestre' => ['paid_mission', MissionPaymentCandidature::class],
            'audit' => ['paid_mission', FinancialEvent::class],
            'candidature' => ['paid_mission', Candidature::class],
            'réouverture de la mission' => ['paid_mission', Mission::class],
            'envoi' => ['paid_mission', Shipment::class],
            'enregistrement du litige' => ['paid_mission', UgcDispute::class],
            'produit seul, réouverture de la mission' => ['product_mission', Mission::class],
            'produit seul, enregistrement du litige' => ['product_mission', UgcDispute::class],
        ];
    }

    /**
     * @param  class-string<Model>  $failing
     */
    #[DataProvider('failingWrites')]
    public function test_a_failed_write_cancels_the_whole_decision(string $form, string $failing): void
    {
        $deal = $this->makeReceivedDeal($form);
        $this->fillMission($deal);
        $dispute = $this->makeDispute($deal);
        $amount = $this->producerOption()['refund_amount'];
        $before = $this->moneyAndStates($deal);
        // Pas de flushEventListeners : il retirerait aussi ceux de Candidature.
        $broken = true;
        $failing::saving(function () use (&$broken): void {
            if ($broken) {
                throw new \RuntimeException('Base indisponible');
            }
        });

        $this->resolve($dispute, expectedRefund: $amount)->assertInternalServerError();

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertNull($dispute->fresh()->refunded_amount);
        $this->assertNull($dispute->fresh()->place_reopened_until);
        $this->assertSame($before, $this->moneyAndStates($deal));

        // Rien n'est resté à moitié fait : la même décision passe ensuite.
        $broken = false;
        $this->resolve($dispute, expectedRefund: $amount)->assertOk();
        $this->assertBalances(producer: $amount, face: 0);
    }

    public function test_a_place_that_cannot_be_freed_cancels_the_whole_decision(): void
    {
        $deal = $this->makeReceivedDeal('product_mission');
        $dispute = $this->makeDispute($deal);
        $before = $this->moneyAndStates($deal);
        $this->partialMock(MissionPaymentService::class)->shouldReceive('unwindUgcCandidatureSlot')->andReturnFalse();

        $this->resolve($dispute, expectedRefund: 0)
            ->assertUnprocessable()
            ->assertJsonPath('error.message', UgcDisputeSettlementRefused::MESSAGE);

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertSame($before, $this->moneyAndStates($deal));
    }

    /** Le remboursement d'une place sort en silence sans Producteur : la décision ne doit pas le croire fait. */
    public function test_a_credit_that_silently_does_nothing_cancels_the_whole_decision(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $dispute = $this->makeDispute($deal);
        $this->producerUser->update(['userable_id' => 999999]);
        $before = $this->moneyAndStates($deal);
        Log::spy();

        $this->resolve($dispute, expectedRefund: 36000)
            ->assertUnprocessable()
            ->assertJsonPath('error.message', UgcDisputeSettlementRefused::MESSAGE);

        Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context): bool => $context['ugc_dispute_id'] === $dispute->id
            && str_contains($context['error'], '36000 F annoncés, 0 F crédités'));

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertSame($before, $this->moneyAndStates($deal));
    }

    // --- Montant annoncé, montant crédité ---

    /**
     * @return array<string, array{0: string, 1: bool, 2: int}>
     */
    public static function announcedAmounts(): array
    {
        return [
            'payante' => ['paid_mission', false, 36000],
            'produit seul' => ['product_mission', false, 0],
            'payante, séquestre déjà rendu' => ['paid_mission', true, 0],
            'produit seul, Face suspendue' => ['product_mission', true, 0],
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
        $this->assertClosedByDispute($deal);
    }

    public function test_an_amount_that_changed_since_the_display_is_shown_again_before_anything_is_recorded(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $dispute = $this->makeDispute($deal);
        $this->suspendFace($deal);
        $before = $this->moneyAndStates($deal);

        $this->resolve($dispute, expectedRefund: 36000)
            ->assertConflict()
            ->assertJsonPath('error.dispute.status', 'open')
            ->assertJsonPath('error.dispute.options.0.refund_amount', 0);
        $this->resolve($dispute)->assertOk();

        $this->assertSame(36000, $before['balances'][0]);
        $this->assertBalances(producer: 36000, face: 0);
    }

    // --- Argent introuvable ---

    /**
     * @return array<string, array{0: string, 1: \Closure(Candidature): mixed}>
     */
    public static function missingMoney(): array
    {
        return [
            'payante sans séquestre' => ['paid_mission', fn (Candidature $c) => $c->paymentEntry()->delete()],
            'séquestre en attente' => ['paid_mission', fn (Candidature $c) => $c->paymentEntry()->update(['escrow_status' => 'pending'])],
            'séquestre déjà versé, deal en cours' => ['paid_mission', fn (Candidature $c) => $c->paymentEntry()->update(['escrow_status' => 'released'])],
            'séquestre plus grand que la rémunération' => ['paid_mission', fn (Candidature $c) => $c->paymentEntry()->update(['montant_face_recoit' => 40001])],
            'séquestre vide' => ['paid_mission', fn (Candidature $c) => $c->paymentEntry()->update(['montant_face_recoit' => 0])],
            'séquestre d\'un paiement de mission cash' => ['paid_mission', fn (Candidature $c) => $c->paymentEntry()->update([
                'mission_payment_id' => MissionPayment::create([
                    'mission_id' => $c->mission_id, 'producer_id' => $c->mission->producer_id, 'nombre_faces_retenues' => 1, 'budget_par_face' => 40000,
                    'montant_sous_total' => 40000, 'commission_producteur' => 4000, 'montant_total_producteur' => 44000,
                    'commission_faces_total' => 4000, 'montant_total_faces' => 36000, 'status' => 'paid',
                ])->id,
            ])],
            'produit seul avec un séquestre' => ['product_mission', fn (Candidature $c) => MissionPaymentCandidature::create([
                'candidature_id' => $c->id, 'face_id' => $c->face_id, 'montant_face_recoit' => 36000, 'escrow_status' => 'locked',
            ])],
        ];
    }

    /**
     * @param  \Closure(Candidature): mixed  $break
     */
    #[DataProvider('missingMoney')]
    public function test_a_place_whose_money_is_missing_is_never_closed_silently(string $form, \Closure $break): void
    {
        /** @var Candidature $deal */
        $deal = $this->makeReceivedDeal($form);
        $dispute = $this->makeDispute($deal);
        $break($deal);
        $before = $this->moneyAndStates($deal);
        $message = 'Le séquestre de cette place est introuvable ou ne correspond pas à la mission. Faites vérifier la mission par l\'équipe technique avant de donner raison au Producteur.';

        $this->assertSame($message, $this->producerOption()['blocked_reason']);
        $this->resolve($dispute, expectedRefund: 0)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.message', $message);

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertSame($before, $this->moneyAndStates($deal));
        $this->resolve($dispute, outcome: 'favor_face')->assertOk();
    }

    // --- La place ---

    /**
     * Cotonou est à UTC+1 : le 20 décembre s'y termine à 23 h UTC.
     *
     * @return array<string, array{0: string, 1: MissionStatus, 2: int, 3: string, 4: string|null}>
     */
    public static function places(): array
    {
        [$closed, $published] = [MissionStatus::Closed, MissionStatus::Published];

        return [
            'mission pleine, avant la date limite' => ['2026-12-16 10:00:00', $closed, 1, 'published', '2026-12-20'],
            'mission pleine, dernière minute du dernier jour' => ['2026-12-20 22:59:59', $closed, 1, 'published', '2026-12-20'],
            'mission pleine, première seconde du lendemain' => ['2026-12-20 23:00:00', $closed, 1, 'closed', null],
            'mission encore ouverte, avant la date limite' => ['2026-12-16 10:00:00', $published, 2, 'published', '2026-12-20'],
            'mission encore ouverte, après la date limite' => ['2026-12-24 10:00:00', $published, 2, 'published', null],
            'mission déjà terminée' => ['2026-12-16 10:00:00', MissionStatus::Completed, 1, 'completed', null],
        ];
    }

    #[DataProvider('places')]
    public function test_the_place_reopens_as_announced(string $now, MissionStatus $status, int $places, string $after, ?string $openUntil): void
    {
        $this->travelTo($now);
        $deal = $this->makeReceivedDeal('paid_mission');
        $deal->mission->update(['status' => $status, 'nombre_faces_voulu' => $places, 'date_limite_candidature' => '2026-12-20']);

        $option = $this->readable($this->producerOption($dispute = $this->makeDispute($deal)));
        $this->resolve($dispute, expectedRefund: 36000)->assertOk();

        [$summary, $detail] = match (true) {
            $openUntil !== null => ['Place rouverte jusqu\'au 20 décembre 2026', 'La place est rouverte aux candidatures jusqu\'au 20 décembre 2026.'],
            $status === MissionStatus::Completed => ['Place non rouverte', 'La place n\'est pas rouverte aux candidatures.'],
            default => ['Place non rouverte', 'La place n\'est pas rouverte : les candidatures sont closes depuis le 20 décembre 2026.'],
        };
        $this->assertSame(['place', null, $summary], $option['summary'][3]);
        $this->assertSame(['place', null, $detail], $option['confirm']['consequences'][3]);
        $this->assertSame($openUntil, $dispute->fresh()->place_reopened_until?->toDateString());
        $this->assertMissionStatus(MissionStatus::from($after), $deal);
    }

    /** Décision du 2026-12-17 (#289) : la page, la décision et le message au Producteur disent la même chose. */
    public function test_a_mission_closed_by_its_producer_is_not_reopened_nor_announced_as_such(): void
    {
        $this->travelTo('2026-12-16 10:00:00');
        $deal = $this->makeReceivedDeal('paid_mission');
        $deal->mission->update(['date_limite_candidature' => '2026-12-20']);
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/missions/{$deal->mission->uuid}/close")->assertOk();

        $option = $this->readable($this->producerOption($dispute = $this->makeDispute($deal)));
        $this->resolve($dispute, expectedRefund: 36000)->assertOk();

        $this->assertSame(['place', null, 'Place non rouverte'], $option['summary'][3]);
        $this->assertSame(['place', null, 'La place n\'est pas rouverte aux candidatures.'], $option['confirm']['consequences'][3]);
        $this->assertNull($dispute->fresh()->place_reopened_until);
        $this->assertMissionStatus(MissionStatus::Closed, $deal);
        $this->assertStringNotContainsString('rouverte', (string) json_encode(
            \App\Models\Notification::query()->where('user_id', $this->producerUser->id)->pluck('data'),
        ));
    }

    public function test_another_face_takes_the_reopened_place_and_the_first_one_cannot_come_back(): void
    {
        $deal = $this->makeReceivedDeal('product_mission');
        $this->fillMission($deal);
        [$other] = $this->otherFace();
        foreach ([$this->face, $other] as $face) {
            FaceSubscription::factory()->elite()->active()->create(['face_id' => $face->id]);
        }
        $apply = "/api/v1/face/missions/{$deal->mission->uuid}/apply";
        $letter = ['message_motivation' => 'Je connais bien ce type de produit et je peux filmer cette semaine.'];
        $this->actingAs($other->user)->postJson($apply, $letter)->assertNotFound();

        $this->decide($deal);

        $this->actingAs($this->faceUser)->postJson($apply, $letter)->assertUnprocessable()->assertJsonPath('error.code', 'ALREADY_APPLIED');
        $this->actingAs($other->user)->postJson($apply, $letter)->assertCreated();
        $accepted = Candidature::query()->where('face_id', $other->id)->sole();
        $this->actingAs($this->producerUser);
        $this->postJson("/api/v1/producer/candidatures/{$accepted->uuid}/accept")->assertOk();
        // La candidature close ne se reprend par aucun geste du Producteur.
        foreach (['accept' => 422, 'reject' => 400, 'release' => 400] as $action => $status) {
            $this->postJson("/api/v1/producer/candidatures/{$deal->uuid}/{$action}")->assertStatus($status);
        }
        $this->assertClosedByDispute($deal);
        $this->assertMissionStatus(MissionStatus::Closed, $deal);
    }

    // --- Conséquences lues par l'admin ---

    public function test_the_consequences_of_a_paid_place(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $deal->mission->update(['date_limite_candidature' => '2099-12-20']);
        $this->makeDispute($deal);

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
                ['place', null, 'Place rouverte jusqu\'au 20 décembre 2099'],
            ],
            'confirm' => [
                'title' => 'Donner raison à Nala Cosmétiques ?',
                'consequences' => [
                    ['closed', null, 'Le deal est clos. Aïcha Dossou ne livre plus de vidéo.'],
                    ['wallet', '36 000 F CFA', 'sont crédités sur le portefeuille de Nala Cosmétiques.'],
                    ['fee', null, 'WeAct garde 8 000 F CFA : 4 000 F CFA de frais et 4 000 F CFA de part de palier.'],
                    ['place', null, 'La place est rouverte aux candidatures jusqu\'au 20 décembre 2099.'],
                    ['person', null, "Aïcha Dossou n'est pas suspendue."],
                ],
                'submit_label' => 'Clore et rendre 36 000 F CFA',
            ],
        ], $this->readable($this->producerOption()));
    }

    public function test_the_consequences_of_a_product_only_place_explain_the_0_f(): void
    {
        $deal = $this->makeReceivedDeal('product_mission');
        $deal->mission->update(['date_limite_candidature' => '2099-12-20']);
        $this->makeDispute($deal);

        $option = $this->readable($this->producerOption());

        $this->assertSame([
            ['closed', null, 'Deal clos par litige'],
            ['wallet', '0 F CFA', 'à rendre : la commission couvre toutes les places'],
            ['place', null, 'Place rouverte jusqu\'au 20 décembre 2099'],
        ], $option['summary']);
        $this->assertSame([
            ['closed', null, 'Le deal est clos. Aïcha Dossou ne livre plus de vidéo.'],
            ['wallet', '0 F CFA', 'à rendre : la commission couvre toutes les places de la mission.'],
            ['place', null, 'La place est rouverte aux candidatures jusqu\'au 20 décembre 2099.'],
            ['person', null, "Aïcha Dossou n'est pas suspendue."],
        ], $option['confirm']['consequences']);
        $this->assertSame('Clore sans remboursement', $option['confirm']['submit_label']);
    }

    public function test_the_consequences_explain_an_escrow_already_returned(): void
    {
        $this->travelTo('2026-12-22 09:00:00');
        $deal = $this->makeReceivedDeal('paid_mission');
        $deal->mission->update(['date_limite_candidature' => '2026-12-30']);
        $this->makeDispute($deal);
        $this->suspendFace($deal);

        $option = $this->readable($this->producerOption());

        $this->assertSame([
            ['closed', null, 'Le deal est clos par litige.'],
            ['wallet', '0 F CFA', "à rendre : les 36 000 F CFA ont déjà été rendus le 22 décembre 2026, à la suspension d'Aïcha Dossou."],
            ['place', null, 'La place est rouverte aux candidatures jusqu\'au 30 décembre 2026.'],
            ['person', null, "La suspension en cours n'est pas levée."],
        ], $option['confirm']['consequences']);
        $this->assertSame('Clore sans remboursement', $option['confirm']['submit_label']);
    }

    // --- Rien d'autre ne bouge ---

    #[DataProvider('missionForms')]
    public function test_the_decision_sends_no_notification_of_a_freed_place_or_of_a_refund(string $form): void
    {
        Mail::fake();
        Event::fake([UgcCommissionRefunded::class]);
        $deal = $this->makeReceivedDeal($form);
        $this->fillMission($deal);

        $this->decide($deal);

        foreach (['mission_candidature_slot_released', 'mission_candidature_refunded', 'mission_candidature_payment_failed', 'ugc_commission_refunded'] as $type) {
            $this->assertDatabaseMissing('notifications', ['type' => $type]);
        }
        Event::assertNotDispatched(UgcCommissionRefunded::class);
    }

    /** Une seule notification et un seul e-mail par partie, avec le lien de sa mission (#272). */
    #[DataProvider('missionForms')]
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

    #[DataProvider('missionForms')]
    public function test_the_face_is_neither_suspended_nor_penalised(string $form): void
    {
        $before = $this->face->fresh()->getAttributes();

        $this->decide($this->makeReceivedDeal($form));

        $this->assertDatabaseCount('ugc_suspensions', 0);
        $this->assertSame($before, $this->face->fresh()->getAttributes());
    }

    public function test_an_image_authorisation_not_yet_effective_is_cancelled_and_an_effective_one_is_kept(): void
    {
        $pending = $this->makeReceivedDeal('paid_mission');
        $effective = $this->makeReceivedDeal('product_mission');
        $pendingContract = $this->makeCandidatureContract($pending);
        $effectiveContract = $this->makeCandidatureContract($effective, ['effective_at' => now()->subDay()]);

        $this->decide($pending);
        $this->decide($effective);

        $this->assertSame('void', $pendingContract->fresh()->status());
        $this->assertSame('effective', $effectiveContract->fresh()->status());
        $this->assertNull($effectiveContract->fresh()->voided_at);
    }

    // --- Ce qui passe après la décision ---

    /**
     * Le paiement d'origine de la place, relu après la clôture, n'est pas pris pour un paiement
     * arrivé trop tard.
     */
    public function test_the_original_payment_seen_again_credits_nothing(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $this->mock(FedapayService::class, fn (MockInterface $mock) => $mock->shouldReceive('retrieveTransaction')
            ->andReturn(new Transaction(['id' => (int) "99{$deal->id}", 'status' => 'approved', 'reference' => 'ref_99', 'amount' => 44000])));
        $this->decide($deal);
        $before = $this->moneyAndStates($deal);

        $this->actingAs($this->producerUser)->getJson("/api/v1/producer/candidatures/{$deal->uuid}/payment-status")->assertOk();
        app(MissionPaymentService::class)->markUgcMissionCandidaturePaid($deal->paymentEntry()->first(), 'ref_99', 44000);

        $this->assertSame($before, $this->moneyAndStates($deal));
    }

    /**
     * Toutes les commandes qui règlent, ferment ou relancent, longtemps après la décision. La
     * commission d'une mission produit seul reste acquise même si sa seule place est close :
     * « Mission terminée sans participant » ne s'applique pas à un produit expédié et reçu.
     */
    #[DataProvider('missionForms')]
    public function test_no_command_moves_money_after_the_decision(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $this->fillMission($deal);
        $this->decide($deal);
        $before = $this->moneyAndStates($deal);

        $this->travel(60)->days();
        foreach ([
            'bookings:backfill-cancelled-wallet-refunds',
            'ugc:expire-unaccepted-deals',
            'ugc:expire-unreconfirmed-candidatures',
            'ugc:process-deadlines',
            'ugc:enforce-suspensions',
            'missions:complete-finished-ugc',
        ] as $command) {
            $this->artisan($command)->assertSuccessful();
        }

        // Date limite passée, plus aucune place engagée : la mission se clôture (#290), rien d'autre ne bouge.
        $before['mission'] = [...$before['mission'], 'status' => 'closed', 'updated_at' => $deal->mission()->firstOrFail()->getAttributes()['updated_at']];
        $this->assertSame($before, $this->moneyAndStates($deal));
        $this->assertDatabaseCount('ugc_suspensions', 0);
    }

    /** Témoin du test précédent : sans aucun deal engagé, la commission revient toujours au Producteur. */
    public function test_a_mission_nobody_engaged_in_still_gets_its_commission_back(): void
    {
        $candidature = $this->makeUgcMissionDeal(paid: false);
        $candidature->update(['status' => CandidatureStatus::Cancelled]);

        $this->travel(60)->days();
        $this->artisan('ugc:expire-unaccepted-deals')->assertSuccessful();

        $this->assertBalances(producer: 3000, face: 0);
        $this->assertMissionStatus(MissionStatus::Closed, $candidature);
    }

    #[DataProvider('missionForms')]
    public function test_the_mission_ends_by_itself_with_a_place_closed_by_dispute_and_a_finished_one(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $other = $this->otherPlace($deal, ['tunnel_status' => UgcTunnelStatus::Completed], CandidatureStatus::Completed);
        $deal->mission->update(['status' => MissionStatus::Closed]);
        $this->decide($deal);

        // Place rouverte : la mission attend encore une Face.
        $this->artisan('missions:complete-finished-ugc')->assertSuccessful();
        $this->assertMissionStatus(MissionStatus::Published, $deal);

        $this->travel(15)->days();
        $money = $this->moneyAndStates($deal)['balances'];
        $this->artisan('missions:complete-finished-ugc')->assertSuccessful();

        $this->assertMissionStatus(MissionStatus::Completed, $deal);
        $this->assertClosedByDispute($deal);
        $this->assertSame(CandidatureStatus::Completed, $other->fresh()->status);
        $this->assertSame($money, $this->moneyAndStates($deal)['balances']);
    }

    /** Aucune livraison terminée : la mission est clôturée (#290), jamais dite terminée. */
    public function test_a_mission_whose_places_are_all_closed_by_dispute_is_closed_not_finished(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $this->fillMission($deal);
        $this->decide($deal);

        $this->travel(15)->days();
        $this->artisan('missions:complete-finished-ugc')->assertSuccessful();

        $this->assertMissionStatus(MissionStatus::Closed, $deal);
        $this->assertClosedByDispute($deal);
    }

    // --- Ce que lisent les deux parties ---

    /**
     * @return array<string, array{0: string, 1: bool, 2: array<string, int|null>}>
     */
    public static function producerBalances(): array
    {
        return [
            'payante' => ['paid_mission', false, ['refunded' => 36000, 'already_refunded' => 0, 'kept' => 8000, 'paid' => 44000]],
            'payante, séquestre rendu par la suspension' => ['paid_mission', true, ['refunded' => 0, 'already_refunded' => 36000, 'kept' => 8000, 'paid' => 44000]],
            'produit seul' => ['product_mission', false, ['refunded' => 0, 'already_refunded' => 0, 'kept' => null, 'paid' => null]],
        ];
    }

    /**
     * @param  array<string, int|null>  $amounts
     */
    #[DataProvider('producerBalances')]
    public function test_only_the_producer_reads_the_amounts_and_the_place(string $form, bool $suspended, array $amounts): void
    {
        $deal = $this->makeReceivedDeal($form);
        $deal->mission->update(['date_limite_candidature' => '2099-12-20']);
        if ($suspended) {
            $this->suspendFace($deal);
        }
        $this->decide($deal);

        $producer = $this->producerCandidatures($deal)[0];
        $face = $this->actingAs($this->faceUser)->getJson('/api/v1/face/candidatures')->assertOk()->json('data.0');

        foreach ([$producer, $face] as $candidature) {
            $this->assertSame('cancelled', $candidature['status']);
            $this->assertSame('closed_by_dispute', $candidature['shipment']['tunnel_status']);
            $this->assertSame('favor_producer', $candidature['ugc_dispute']['disputes'][0]['outcome']);
            $this->assertSame(self::NOTE, $candidature['ugc_dispute']['disputes'][0]['admin_note']);
        }
        $this->assertSame($amounts, $producer['ugc_dispute']['disputes'][0]['amounts']);
        $this->assertSame(['reopened' => true, 'apply_until' => '2099-12-20'], $producer['ugc_dispute']['disputes'][0]['place']);
        $this->assertNull($face['ugc_dispute']['disputes'][0]['amounts']);
        $this->assertNull($face['ugc_dispute']['disputes'][0]['place']);
    }

    /**
     * @return array<string, array{0: int, 1: array{reopened: bool, apply_until: string|null}}>
     */
    public static function placesAtTheDecision(): array
    {
        return [
            'rouverte, puis date limite passée et mission fermée' => ['2026-12-16 10:00:00', ['reopened' => true, 'apply_until' => '2026-12-20']],
            'pas rouverte, puis date limite repoussée' => ['2026-12-24 10:00:00', ['reopened' => false, 'apply_until' => null]],
        ];
    }

    /**
     * @param  array{reopened: bool, apply_until: string|null}  $place
     */
    #[DataProvider('placesAtTheDecision')]
    public function test_the_producer_reads_the_place_of_the_day_of_the_decision_long_after(string $now, array $place): void
    {
        $this->travelTo($now);
        $deal = $this->makeReceivedDeal('product_mission');
        $deal->mission->update(['date_limite_candidature' => '2026-12-20']);
        $this->fillMission($deal);
        $this->decide($deal);

        $this->travel(90)->days();
        $deal->mission()->first()->update(
            $place['reopened'] ? ['status' => MissionStatus::Closed] : ['status' => MissionStatus::Published, 'date_limite_candidature' => '2027-06-30'],
        );

        $this->assertSame($place, $this->producerCandidatures($deal)[0]['ugc_dispute']['disputes'][0]['place']);
    }

    public function test_a_decision_that_did_not_close_the_deal_shows_neither_amounts_nor_place(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $this->resolve($this->makeDispute($deal), outcome: 'favor_face')->assertOk();

        $dispute = $this->producerCandidatures($deal)[0]['ugc_dispute']['disputes'][0];

        $this->assertNull($dispute['amounts']);
        $this->assertNull($dispute['place']);
    }

    // --- Requêtes ---

    public function test_the_producer_list_runs_as_many_queries_for_three_closed_places_as_for_one(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $this->decide($deal);
        $one = $this->countQueries(fn () => $this->producerCandidatures($deal));
        foreach (range(1, 2) as $ignored) {
            $this->decide($this->otherPlace($deal, ['tunnel_status' => UgcTunnelStatus::Received]));
        }

        $three = $this->countQueries(function () use ($deal): void {
            $this->assertSame([8000, 8000, 8000], array_map(
                fn (array $c): int => $c['ugc_dispute']['disputes'][0]['amounts']['kept'],
                $this->producerCandidatures($deal),
            ));
        });

        $this->assertSame($one, $three);
    }

    public function test_the_admin_list_runs_as_many_queries_for_three_disputed_places_as_for_one(): void
    {
        $list = fn () => $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')->assertOk();
        $this->makeDispute($this->makeReceivedDeal('paid_mission'));
        $one = $this->countQueries($list);
        $this->makeDispute($this->makeReceivedDeal('paid_mission'));
        $this->makeDispute($this->makeReceivedDeal('product_mission'));

        $this->assertSame($one, $this->countQueries($list));
    }

    // --- Verrous ---

    /** Ordre commun à tous les chemins du deal : un autre ordre ouvrirait un interblocage. */
    public function test_the_decision_locks_the_deal_in_the_agreed_order(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $dispute = $this->makeDispute($deal);
        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            if (str_ends_with($query->sql, 'for update') && preg_match('/from `(\w+)`/', $query->sql, $table) === 1) {
                $locks[$table[1]] = true;
            }
        });

        $this->resolve($dispute, expectedRefund: 36000)->assertOk();

        $this->assertSame(
            ['shipments', 'ugc_disputes', 'candidatures', 'missions', 'mission_payment_candidatures'],
            array_keys($locks),
        );
    }

    // --- Aides ---

    /** Seule place d'une mission pleine, donc fermée. */
    private function fillMission(Candidature $deal): void
    {
        $deal->mission->update(['nombre_faces_voulu' => 1, 'status' => MissionStatus::Closed]);
    }

    /**
     * @return array{0: Face, 1: User}
     */
    private function otherFace(): array
    {
        $face = Face::factory()->create();
        $user = User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id, 'balance' => 0]);

        return [$face, $user];
    }

    /**
     * Seconde Face de la même mission, sur la même formule.
     *
     * @param  array<string, mixed>  $shipment
     */
    private function otherPlace(Candidature $deal, array $shipment, CandidatureStatus $status = CandidatureStatus::Confirmed): Candidature
    {
        [$face] = $this->otherFace();
        $other = Candidature::create([
            'face_id' => $face->id,
            'mission_id' => $deal->mission_id,
            'status' => $status,
            'accepted_at' => now()->subDays(9),
        ]);
        if ($deal->mission->montant_remuneration !== null) {
            MissionPaymentCandidature::create([
                'mission_payment_id' => null,
                'candidature_id' => $other->id,
                'face_id' => $face->id,
                'montant_face_recoit' => 36000,
                'escrow_status' => $status === CandidatureStatus::Completed ? EscrowStatus::Released : EscrowStatus::Locked,
                'locked_at' => now()->subDays(9),
                'fedapay_transaction_id' => '98'.$other->id,
            ]);
        }
        $this->shipDeal($other, $shipment);

        return $other;
    }

    /**
     * @return array<string, mixed>
     */
    private function placeState(Candidature $deal): array
    {
        return [
            $deal->fresh()->getAttributes(),
            $deal->shipment()->first()->getAttributes(),
            $deal->paymentEntry()->first()?->getAttributes(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function producerCandidatures(Candidature $deal): array
    {
        return $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/missions/{$deal->mission->uuid}/candidatures")
            ->assertOk()
            ->json('data');
    }

    private function countQueries(\Closure $request): int
    {
        // Premier passage à vide : le contrôle d'accès de la première requête a les siennes.
        $request();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function assertNoMoneyMoved(): void
    {
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('financial_events', 0);
    }

    private function assertClosedByDispute(Candidature $deal): void
    {
        $fresh = $deal->fresh();
        $this->assertSame('cancelled', $fresh->status->value);
        $this->assertSame(UgcTunnelStatus::ClosedByDispute, $fresh->shipment->tunnel_status);
    }

    private function assertMissionStatus(MissionStatus $expected, Candidature $deal): void
    {
        $this->assertSame($expected, $deal->mission()->firstOrFail()->status);
    }

    /** Une seule écriture de portefeuille et une seule ligne d'audit, propres au litige. */
    private function assertSingleCredit(Candidature $deal, UgcDispute $dispute): void
    {
        $credit = WalletTransaction::query()->sole();
        $this->assertSame(
            [$this->producerUser->id, null, 'credit', 36000, 'Remboursement suite à un litige UGC'],
            [$credit->user_id, $credit->booking_id, $credit->type, $credit->amount, $credit->description],
        );

        $event = FinancialEvent::query()->sole();
        $this->assertSame(['refund', 36000], [$event->type->value, $event->amount]);
        $this->assertEquals([
            'mission_payment_candidature_id' => $deal->paymentEntry()->firstOrFail()->id,
            'mission_payment_id' => null,
            'face_id' => $this->face->id,
            'reason' => 'ugc_dispute',
            'refund_percentage' => 100,
            'refund_channel' => 'wallet',
            'kind' => 'ugc_dispute',
            'ugc_dispute_id' => $dispute->id,
        ], $event->metadata);
    }
}
