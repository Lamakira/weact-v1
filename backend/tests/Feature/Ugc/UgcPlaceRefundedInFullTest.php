<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionPaymentStatus;
use App\Enums\PlaceClosedReason;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Enums\WalletCreditMotif;
use App\Exceptions\UgcPlaceRefundFailed;
use App\Models\Candidature;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\MissionPayment;
use App\Models\Notification;
use App\Models\UgcDispute;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\MissionPaymentService;
use App\Services\MissionSummaryService;
use App\Services\PlatformRevenueService;
use App\Services\Ugc\UgcDisputeAmounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Socle argent de l'étape 3 (#330) : tout ce que le Producteur a payé pour une place UGC payante et n'a
 * pas encore récupéré lui est rendu. Valeurs de la spec : payé 44 000, séquestre 36 000, WeAct 8 000.
 */
class UgcPlaceRefundedInFullTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-28 10:00:00');
        $this->setUpDisputeParties();
    }

    public function test_a_locked_place_gives_back_everything_paid_in_one_credit(): void
    {
        $place = $this->awaitedPlace();
        $this->assertSame(8000, $this->revenue());
        $this->assertSame(44000, $this->totalPaid($place));

        $this->assertSame(44000, $this->refundInFull($place));

        $this->assertProducerReceived([[44000, "Remboursement sur votre portefeuille WeAct\u{00A0}: la Face n'est pas venue"]]);
        $this->assertRefundEvents($place, ['mission_attendance_refund:' => 44000]);
        $this->assertEntry($place, EscrowStatus::Refunded, 44000);
        $this->assertSame(0, $this->revenue());
        $this->assertSame(0, $this->totalPaid($place));
    }

    public function test_a_second_refund_in_full_gives_nothing_more(): void
    {
        $place = $this->awaitedPlace();
        $this->refundInFull($place);
        $before = $this->moneyAndStates($place);

        $this->assertSame(0, $this->refundInFull($place));

        $this->assertSame($before, $this->moneyAndStates($place));
    }

    /** Suspension pour retard (36 000 rendus), puis tout le reste : 8 000, jamais 44 000 une deuxième fois. */
    public function test_a_place_whose_escrow_is_already_returned_gives_back_only_the_rest(): void
    {
        $place = $this->makeReceivedDeal('paid_mission');
        assert($place instanceof Candidature);
        $this->suspendFace($place);
        $returnedAt = $place->paymentEntry()->firstOrFail()->refunded_at;
        $this->assertBalances(producer: 36000, face: 0);
        $this->assertSame(8000, $this->revenue());
        $this->travel(2)->days();

        $this->assertSame(8000, $this->refundInFull($place));

        $this->assertProducerReceived([
            [36000, 'Remboursement : vidéo UGC non livrée dans les délais'],
            [8000, "Remboursement sur votre portefeuille WeAct\u{00A0}: la Face n'est pas venue"],
        ]);
        $this->assertRefundEvents($place, ['mission_attendance_refund:' => 36000, 'mission_place_fee_refund:' => 8000]);
        $this->assertEntry($place, EscrowStatus::Refunded, 44000);
        $this->assertEquals($returnedAt, $place->paymentEntry()->firstOrFail()->refunded_at);
        $this->assertSame(0, $this->revenue());
        $this->assertSame(0, $this->totalPaid($place));

        $before = $this->moneyAndStates($place);
        $this->assertSame(0, $this->refundInFull($place));
        $this->assertSame($before, $this->moneyAndStates($place));
    }

    public function test_a_payment_that_came_too_late_was_already_returned_in_full(): void
    {
        $place = $this->awaitedPlace();
        $place->update(['status' => CandidatureStatus::Cancelled]);
        $entry = $place->paymentEntry()->firstOrFail();
        $entry->update(['escrow_status' => EscrowStatus::Pending, 'locked_at' => null]);
        $this->payments()->markUgcMissionCandidaturePaid($entry, 'trx-late', 44000);
        $this->assertBalances(producer: 44000, face: 0);
        $this->assertEntry($place, EscrowStatus::Refunded, null);
        $before = $this->moneyAndStates($place);

        $this->assertSame(0, $this->refundInFull($place));

        $this->assertSame($before, $this->moneyAndStates($place));
        $this->assertSame(0, $this->revenue());
        $this->assertSame(0, $this->totalPaid($place));
    }

    #[DataProvider('settledOrUnpaidPlaces')]
    public function test_a_place_with_nothing_to_give_back_is_left_alone(EscrowStatus $status): void
    {
        $place = $this->awaitedPlace();
        $place->paymentEntry()->firstOrFail()->update(['escrow_status' => $status]);
        $before = $this->moneyAndStates($place);

        $this->assertSame(0, $this->refundInFull($place));

        $this->assertSame($before, $this->moneyAndStates($place));
    }

    /**
     * @return array<string, array{0: EscrowStatus}>
     */
    public static function settledOrUnpaidPlaces(): array
    {
        return [
            'versée à la Face' => [EscrowStatus::Released],
            'paiement en attente' => [EscrowStatus::Pending],
        ];
    }

    public function test_a_place_without_any_escrow_gives_nothing_back(): void
    {
        $place = $this->makeReceivedDeal('product_mission');
        assert($place instanceof Candidature);
        $before = $this->moneyAndStates($place);

        $this->assertSame(0, $this->refundInFull($place));

        $this->assertSame($before, $this->moneyAndStates($place));
    }

    public function test_the_selection_payment_of_a_cash_mission_is_never_touched(): void
    {
        $place = $this->awaitedPlace();
        $payment = MissionPayment::create([
            'mission_id' => $place->mission_id,
            'producer_id' => $this->producer->id,
            'budget_par_face' => 40000,
            'nombre_faces_retenues' => 1,
            'montant_sous_total' => 40000,
            'commission_producteur' => 4000,
            'montant_total_producteur' => 44000,
            'commission_faces_total' => 4000,
            'montant_total_faces' => 36000,
            'status' => MissionPaymentStatus::Paid,
            'paid_at' => now(),
        ]);
        $place->paymentEntry()->firstOrFail()->update(['mission_payment_id' => $payment->id]);
        $before = $this->moneyAndStates($place);

        $this->assertSame(0, $this->refundInFull($place));

        $this->assertSame($before, $this->moneyAndStates($place));
    }

    /** Sans compte Producteur à créditer, rien n'est noté comme rendu : ni sur le séquestre, ni sur le reste. */
    #[DataProvider('suspendedOrNot')]
    public function test_nothing_is_recorded_when_the_producer_cannot_be_found(bool $suspended): void
    {
        $place = $this->makeReceivedDeal('paid_mission');
        assert($place instanceof Candidature);
        if ($suspended) {
            $this->suspendFace($place);
        }
        $this->producerUser->update(['userable_id' => 0]);
        $before = $this->moneyAndStates($place);

        $this->assertSame(0, $this->refundInFull($place));

        $this->assertSame($before, $this->moneyAndStates($place));
        $this->assertEntry($place, $suspended ? EscrowStatus::Refunded : EscrowStatus::Locked, null);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function suspendedOrNot(): array
    {
        return ['séquestre bloqué' => [false], 'séquestre déjà rendu' => [true]];
    }

    /** Face absente ou qui renonce : la place est close et tout est rendu, y compris après une suspension. */
    #[DataProvider('fullUnwinds')]
    public function test_closing_a_place_can_give_back_everything_paid(bool $suspended, WalletCreditMotif $motif, string $label, int $credited): void
    {
        $place = $suspended ? $this->makeReceivedDeal('paid_mission') : $this->awaitedPlace();
        assert($place instanceof Candidature);
        if ($suspended) {
            $this->suspendFace($place);
        }
        Notification::query()->delete();

        $this->assertTrue($this->payments()->unwindUgcCandidatureSlot($place, PlaceClosedReason::VisitNotConfirmed, fullRefundMotif: $motif));

        $this->assertBalances(producer: 44000, face: 0);
        $credit = WalletTransaction::query()->latest('id')->firstOrFail();
        $this->assertSame([$credited, $label], [(int) $credit->amount, $credit->description]);
        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()?->status);
        $this->assertEntry($place, EscrowStatus::Refunded, 44000);
        $this->assertSame(0, $this->revenue());
        $this->assertSame(0, $this->totalPaid($place));
        $told = Notification::query()->where('user_id', $this->producerUser->id)->sole();
        $this->assertSame($credited, $told->data['montant']);
        $this->assertStringContainsString('ont été crédités sur votre portefeuille WeAct', $told->data['message']);

        $before = $this->moneyAndStates($place);
        $this->assertFalse($this->payments()->unwindUgcCandidatureSlot($place, PlaceClosedReason::VisitNotConfirmed, fullRefundMotif: $motif));
        $this->assertSame($before, $this->moneyAndStates($place));
        $this->assertSame(2, Notification::query()->count());
    }

    /**
     * @return array<string, array{0: bool, 1: WalletCreditMotif, 2: string, 3: int}>
     */
    public static function fullUnwinds(): array
    {
        return [
            'Face non venue' => [false, WalletCreditMotif::UgcFaceDidNotCome, "Remboursement sur votre portefeuille WeAct\u{00A0}: la Face n'est pas venue", 44000],
            'Face qui a renoncé' => [false, WalletCreditMotif::UgcFaceRenounced, "Remboursement sur votre portefeuille WeAct\u{00A0}: la Face a renoncé à sa place", 44000],
            'séquestre déjà rendu' => [true, WalletCreditMotif::UgcFaceDidNotCome, "Remboursement sur votre portefeuille WeAct\u{00A0}: la Face n'est pas venue", 8000],
        ];
    }

    /** Libérée par le Producteur : règle actuelle, WeAct garde sa part. */
    public function test_a_place_released_by_the_producer_gives_back_the_escrow_only(): void
    {
        $place = $this->awaitedPlace();
        $place->shipment()->delete();

        $this->assertTrue($this->payments()->unwindUgcCandidatureSlot($place, PlaceClosedReason::ProducerReleased, onlyBeforeShipment: true));

        $this->assertBalances(producer: 36000, face: 0);
        $this->assertRefundEvents($place, ['mission_attendance_refund:' => 36000]);
        $this->assertEntry($place, EscrowStatus::Refunded, null);
        $this->assertSame(8000, $this->revenue());
        $this->assertSame(44000, $this->totalPaid($place));

        $this->assertFalse($this->payments()->unwindUgcCandidatureSlot($place, PlaceClosedReason::ProducerReleased, onlyBeforeShipment: true));
        $this->assertProducerReceived([[36000, 'Mission : remboursement absence Face — Appel UGC : coffret karité']]);
        $this->assertRefundEvents($place, ['mission_attendance_refund:' => 36000]);
    }

    /** Place prestation : la Face n'était pas absente, sa place a été libérée. Le produit garde son libellé. */
    #[DataProvider('escrowOnlyReleases')]
    public function test_a_released_prestation_place_has_its_own_wallet_label(string $reason): void
    {
        $this->travelTo('2026-12-23 10:00:00');
        $place = $this->makePrestationPlace('paid_prestation', $this->producer, $this->face);

        $this->assertTrue($this->payments()->unwindUgcCandidatureSlot($place, PlaceClosedReason::from($reason)));

        $this->assertProducerReceived([[36000, "Remboursement sur votre portefeuille WeAct\u{00A0}: place libérée"]]);
    }

    /** @return array<string, array{0: string}> */
    public static function escrowOnlyReleases(): array
    {
        return [
            'par le Producteur' => ['producer_released'],
            'jamais confirmée' => ['reconfirm_window_expired'],
            'refusée par la Face' => ['ugc_face_declined'],
            'compte de la Face supprimé' => ['face_account_deleted'],
        ];
    }

    /** L'appelant envoie ses propres messages : il reçoit le montant crédité, et rien ne part ici. */
    public function test_the_caller_can_send_its_own_messages_with_the_amount_credited(): void
    {
        $place = $this->awaitedPlace();
        $close = fn (): ?int => $this->payments()->closeUgcCandidatureSlot(
            $place, PlaceClosedReason::VisitNotConfirmed, fullRefundMotif: WalletCreditMotif::UgcFaceDidNotCome, notify: false);

        $this->assertSame(44000, $close());
        $this->assertNull($close());

        $this->assertBalances(producer: 44000, face: 0);
        $this->assertSame(0, Notification::query()->count());
    }

    /** Argent attendu et non rendu : la place ne se ferme pas, quel que soit le montant à rendre. */
    #[DataProvider('refundsThatCannotBePaid')]
    public function test_a_place_is_never_closed_without_the_money_it_owes(bool $suspended, ?WalletCreditMotif $motif): void
    {
        $place = $suspended ? $this->makeReceivedDeal('paid_mission') : $this->awaitedPlace();
        assert($place instanceof Candidature);
        if ($suspended) {
            $this->suspendFace($place);
        }
        Notification::query()->delete();
        $this->producerUser->update(['userable_id' => 0]);
        $before = $this->moneyAndStates($place);

        try {
            $this->payments()->closeUgcCandidatureSlot($place, PlaceClosedReason::VisitNotConfirmed, fullRefundMotif: $motif);
            $this->fail('La place a été close sans rendre son argent.');
        } catch (UgcPlaceRefundFailed) {
        }

        $this->assertSame($before, $this->moneyAndStates($place));
        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()?->status);
        $this->assertSame(0, Notification::query()->count());
    }

    /**
     * @return array<string, array{0: bool, 1: WalletCreditMotif|null}>
     */
    public static function refundsThatCannotBePaid(): array
    {
        return [
            'tout à rendre' => [false, WalletCreditMotif::UgcFaceDidNotCome],
            'séquestre seul' => [false, null],
            'reste seul, séquestre déjà rendu' => [true, WalletCreditMotif::UgcFaceDidNotCome],
        ];
    }

    /** Suppression du compte d'une Face : sa place est libérée tant que le deal n'a pas commencé. */
    public function test_a_place_can_be_closed_only_if_its_deal_has_not_started(): void
    {
        $started = $this->makeShippedDeal('paid_mission');
        assert($started instanceof Candidature);
        $before = $this->moneyAndStates($started);
        $this->assertFalse($this->payments()->unwindUgcCandidatureSlot($started, PlaceClosedReason::FaceAccountDeleted, onlyIfNotStarted: true));
        $this->assertSame($before, $this->moneyAndStates($started));

        $started->shipment()->delete();
        $this->assertTrue($this->payments()->unwindUgcCandidatureSlot($started, PlaceClosedReason::FaceAccountDeleted, onlyIfNotStarted: true));
        $this->assertBalances(producer: 36000, face: 0);
    }

    /** Fausse confirmation gagnée par le Producteur : tout le reste dû, y compris après une suspension. */
    #[DataProvider('suspendedOrNot')]
    public function test_a_false_visit_won_by_the_producer_gives_back_everything_paid(bool $suspended): void
    {
        $credited = $suspended ? 8000 : 44000;
        [$place, $dispute] = $this->disputedPlace(UgcDisputeType::FalseVisitConfirmation, $suspended);

        $this->assertSame($credited, $this->producerOption($dispute)['refund_amount']);
        $this->resolve($dispute, expectedRefund: $credited)->assertOk();

        $this->assertDecided($dispute, refunded: $credited);
        $this->assertProducerReceived($suspended
            ? [[36000, 'Remboursement : vidéo UGC non livrée dans les délais'], [8000, 'Remboursement suite à un litige UGC']]
            : [[44000, 'Remboursement suite à un litige UGC']]);
        $this->assertRefundEvents($place, $suspended
            ? ['mission_attendance_refund:' => 36000, 'mission_place_fee_refund:' => 8000]
            : ['mission_attendance_refund:' => 44000]);
        $event = FinancialEvent::query()->latest('id')->firstOrFail();
        $this->assertSame(['ugc_dispute', $dispute->id], [$event->metadata['kind'], $event->metadata['ugc_dispute_id']]);
        $this->assertEntry($place, EscrowStatus::Refunded, 44000);
        $this->assertSame(0, $this->revenue());
        $this->assertSame(0, $this->totalPaid($place));
        $this->assertPlaceClosedByDispute($place);
        $this->assertSame(
            ['refunded' => $credited, 'already_refunded' => 44000 - $credited, 'kept' => 0, 'paid' => 44000],
            $this->amountsReadByTheProducer($place, $dispute),
        );
        $this->assertBothPartiesTold($suspended ? '8 000 F CFA ont été crédités' : '44 000 F CFA ont été crédités');

        $before = $this->moneyAndStates($place);
        $this->resolve($dispute, expectedRefund: $credited)->assertConflict();
        $this->assertSame($before, $this->moneyAndStates($place));
    }

    /** Prestation non assurée gagnée par la Face : le séquestre seul, WeAct garde sa part. */
    public function test_a_prestation_not_provided_won_by_the_face_gives_back_the_escrow_only(): void
    {
        [$place, $dispute] = $this->disputedPlace(UgcDisputeType::PrestationNotProvided);

        $this->assertSame(36000, $this->option('favor_face', $dispute)['refund_amount']);
        $this->resolve($dispute, expectedRefund: 36000, outcome: 'favor_face')->assertOk();

        $this->assertDecided($dispute, refunded: 36000, outcome: 'favor_face');
        $this->assertProducerReceived([[36000, 'Remboursement suite à un litige UGC']]);
        $this->assertRefundEvents($place, ['mission_attendance_refund:' => 36000]);
        $this->assertEntry($place, EscrowStatus::Refunded, null);
        $this->assertSame(8000, $this->revenue());
        $this->assertSame(44000, $this->totalPaid($place));
        $this->assertPlaceClosedByDispute($place);
        $this->assertSame(
            ['refunded' => 36000, 'already_refunded' => 0, 'kept' => 8000, 'paid' => 44000],
            $this->amountsReadByTheProducer($place, $dispute),
        );
        $this->assertBothPartiesTold('36 000 F CFA ont été crédités');

        $before = $this->moneyAndStates($place);
        $this->resolve($dispute, expectedRefund: 36000, outcome: 'favor_face')->assertConflict();
        $this->assertSame($before, $this->moneyAndStates($place));
    }

    /** L'annonce ne peut pas être tenue : la décision est refusée, le litige reste ouvert. */
    #[DataProvider('suspendedOrNot')]
    public function test_a_decision_that_cannot_credit_what_it_announces_changes_nothing(bool $suspended): void
    {
        $credited = $suspended ? 8000 : 44000;
        [$place, $dispute] = $this->disputedPlace(UgcDisputeType::FalseVisitConfirmation, $suspended);
        $this->producerUser->update(['userable_id' => 0]);
        $before = $this->moneyAndStates($place);

        $this->assertSame(422, $this->resolve($dispute, expectedRefund: $credited)->status());

        $this->assertSame($before, $this->moneyAndStates($place));
        $this->assertSame('open', $dispute->fresh()?->status->value);
    }

    /**
     * @return array{0: Candidature, 1: UgcDispute}
     */
    private function disputedPlace(UgcDisputeType $type, bool $suspended = false): array
    {
        $this->setUpDisputeAdmin();
        $place = $type === UgcDisputeType::PrestationNotProvided ? $this->awaitedPlace() : $this->makeReceivedDeal('paid_mission');
        assert($place instanceof Candidature);
        if ($suspended) {
            $this->suspendFace($place);
        }

        return [$place, $this->makeDispute($place, $type)];
    }

    private function assertPlaceClosedByDispute(Candidature $place): void
    {
        $this->assertSame(
            [CandidatureStatus::Cancelled, UgcTunnelStatus::ClosedByDispute],
            [$place->fresh()?->status, $place->shipment()->firstOrFail()->tunnel_status],
        );
    }

    /**
     * Bilan que lit le Producteur. Lu à sa source : la réponse de l'API ne le montre sur une place sans envoi
     * qu'une fois la mission reconnue comme prestation (#332).
     *
     * @return array{refunded: int, already_refunded: int, kept: int|null, paid: int|null}|null
     */
    private function amountsReadByTheProducer(Candidature $place, UgcDispute $dispute): ?array
    {
        return app(UgcDisputeAmounts::class)->closingBalance($place->fresh() ?? $place, $dispute->refresh());
    }

    /** Une seule notification de la décision par partie ; l'argent n'est dit qu'au Producteur. */
    private function assertBothPartiesTold(string $money): void
    {
        $told = fn (User $user): string => str_replace(["\u{00A0}", "\u{202F}"], ' ',
            Notification::query()->where('user_id', $user->id)->where('type', 'ugc_dispute_resolved')->sole()->data['message']);

        $this->assertStringContainsString($money, $told($this->producerUser));
        $this->assertStringNotContainsString('F CFA', $told($this->faceUser));
    }

    /** Place confirmée d'une mission payante, Face attendue : rien n'est parti, rien n'est reçu. */
    private function awaitedPlace(): Candidature
    {
        $place = $this->makeReceivedDeal('paid_mission', [
            'tunnel_status' => UgcTunnelStatus::AwaitingVisit,
            'transporteur' => null,
            'numero_suivi' => null,
            'shipped_at' => null,
            'recu_le' => null,
            'destinataire_nom' => null,
            'destinataire_ville' => null,
            'destinataire_pays' => null,
        ]);
        assert($place instanceof Candidature);

        return $place;
    }

    /** Comme un appelant : candidature et mission verrouillées, dans sa transaction. */
    private function refundInFull(Candidature $place, WalletCreditMotif $motif = WalletCreditMotif::UgcFaceDidNotCome): int
    {
        return DB::transaction(function () use ($place, $motif): int {
            $locked = Candidature::query()->lockForUpdate()->findOrFail($place->id);
            Mission::query()->lockForUpdate()->findOrFail($locked->mission_id);

            return $this->payments()->refundUgcPlaceInFull($locked, 'visit_not_confirmed', $motif);
        });
    }

    private function payments(): MissionPaymentService
    {
        return app(MissionPaymentService::class);
    }

    private function revenue(): int
    {
        return app(PlatformRevenueService::class)->fromMissions();
    }

    private function totalPaid(Candidature $place): int
    {
        return app(MissionSummaryService::class)->summarize($place->mission()->firstOrFail(), 0)['ugc_places']['total_regle'];
    }

    /** @param  list<array{0: int, 1: string}>  $credits  Montant et libellé, dans l'ordre */
    private function assertProducerReceived(array $credits): void
    {
        $this->assertSame($credits, WalletTransaction::query()->orderBy('id')->get()
            ->map(fn (WalletTransaction $credit): array => [(int) $credit->amount, $credit->description])->all());
        $this->assertBalances(producer: array_sum(array_column($credits, 0)), face: 0);
    }

    /** @param  array<string, int>  $expected  Début de clé d'idempotence => montant, dans l'ordre */
    private function assertRefundEvents(Candidature $place, array $expected): void
    {
        $entry = $place->paymentEntry()->firstOrFail();
        $this->assertSame(
            array_combine(array_map(fn (string $prefix): string => $prefix.$entry->id, array_keys($expected)), array_values($expected)),
            FinancialEvent::query()->where('type', 'refund')->orderBy('id')->pluck('amount', 'idempotency_key')->all(),
        );
    }

    private function assertEntry(Candidature $place, EscrowStatus $status, ?int $refundedTotal): void
    {
        $entry = $place->paymentEntry()->firstOrFail();
        $this->assertSame([$status, $refundedTotal], [$entry->escrow_status, $entry->refunded_total]);
    }
}
