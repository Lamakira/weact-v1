<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\BookingStatus;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcSuspensionReason;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\FinancialEvent;
use App\Models\Notification;
use App\Models\UgcDispute;
use App\Models\UgcSuspension;
use App\Models\WalletTransaction;
use App\Services\PlatformRevenueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Litiges d'un booking prestation (#321), décision de l'admin.
 *
 * Fausse confirmation de passage : raison au Producteur, comme une réception contestée gagnée par
 * le Producteur (deal clos, commission rendue dans les deux formules, séquestre d'un UGC payant
 * rendu, vidéo validée retirée) ; raison à la Face, le deal continue.
 *
 * Prestation non assurée : raison à la Face, deal clos sans sanction, WeAct garde sa commission dans
 * les deux formules, le séquestre d'un UGC payant revient au Producteur ; raison au Producteur, le
 * deal continue et la Face peut encore confirmer son passage pendant la période.
 *
 * Montants calculés à la main (BuildsUgcDisputes) : prestation seule, 3 000 de commission (5 % de
 * 60 000), seul montant payé ; prestation payante, 44 000 payés, 36 000 de séquestre, 8 000
 * de commission (4 000 de frais et 4 000 de part de palier), gardée seulement quand la Face a raison.
 */
class AdminUgcPrestationDisputeTest extends TestCase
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
        $this->producer->update(['agency_name' => 'Spa Lumière']);
    }

    // ================================================================
    // Fausse confirmation de passage, raison au Producteur
    // ================================================================

    public function test_false_visit_paid_prestation_everything_paid_goes_back_to_the_producer(): void
    {
        $deal = $this->makeVisitedPrestation('paid_prestation');
        $dispute = $this->makeDispute($deal, UgcDisputeType::FalseVisitConfirmation);

        $this->resolve($dispute, 44000)
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.outcome_label', 'Le Producteur a raison');

        $this->assertDecided($dispute, refunded: 44000);
        $this->assertBalances(producer: 44000, face: 0);
        $this->assertClosed($deal, 'cancelled_by_face');
        $this->assertSame('refunded', $deal->escrowTransaction()->first()->status);
        $this->assertSame('dispute_for_producer', $deal->fresh()->commission_refund_reason->value);
        $this->assertCredits($deal, $dispute, [36000, 8000]);
        $this->assertSame(0, app(PlatformRevenueService::class)->fromBookings());
        $message = $this->resolvedMessage($this->producerUser->id);
        $this->assertStringContainsString('44 000 F CFA ont été crédités sur votre portefeuille.', $message);
        $this->assertStringNotContainsString('WeAct garde', $message);
    }

    public function test_false_visit_prestation_only_the_commission_goes_back_to_the_producer(): void
    {
        $deal = $this->makeVisitedPrestation('prestation_only');
        $dispute = $this->makeDispute($deal, UgcDisputeType::FalseVisitConfirmation);

        $this->resolve($dispute, 3000)->assertOk();

        $this->assertDecided($dispute, refunded: 3000);
        $this->assertBalances(producer: 3000, face: 0);
        $this->assertClosed($deal, 'cancelled_by_face');
        $this->assertDatabaseHas('bookings', [
            'id' => $deal->id,
            'commission_refunded_at' => now(),
            'commission_refund_reason' => 'dispute_for_producer',
        ]);
        $this->assertCredits($deal, $dispute, [3000]);
        // La commission rendue sort des revenus admin.
        $this->assertSame(0, app(PlatformRevenueService::class)->fromBookings());
        $this->assertStringContainsString(
            'Votre commission de 3 000 F CFA a été créditée sur votre portefeuille.',
            $this->resolvedMessage($this->producerUser->id),
        );
        $this->assertStringContainsString(
            'Le booking est clos. Vous n\'avez pas de vidéo à envoyer.',
            $this->resolvedMessage($this->faceUser->id),
        );
    }

    public function test_false_visit_the_admin_reads_the_consequences_before_confirming(): void
    {
        $this->makeDispute($this->makeVisitedPrestation('paid_prestation'), UgcDisputeType::FalseVisitConfirmation);

        $this->assertSame([
            'outcome' => 'favor_producer',
            'title' => 'Le Producteur a raison',
            'action_label' => 'Donner raison au Producteur',
            'closes_deal' => true,
            'refund_amount' => 44000,
            'blocked_reason' => null,
            'summary' => [
                ['closed', null, 'Deal clos par litige'],
                ['wallet', '44 000 F CFA', 'rendus à Spa Lumière'],
            ],
            'confirm' => [
                'title' => 'Donner raison à Spa Lumière ?',
                'consequences' => [
                    ['closed', null, 'Le deal est clos. Aïcha Dossou ne livre plus de vidéo.'],
                    ['wallet', '44 000 F CFA', 'sont crédités sur le portefeuille de Spa Lumière : tout ce qu\'il a payé, commission comprise.'],
                    ['person', null, 'Aïcha Dossou n\'est pas suspendue.'],
                ],
                'submit_label' => 'Clore et rendre 44 000 F CFA',
            ],
        ], $this->readable($this->option('favor_producer')));
    }

    public function test_false_visit_the_validated_video_is_withdrawn_and_the_admin_is_warned_before(): void
    {
        $deal = $this->makeVisitedPrestation('paid_prestation', ['tunnel_status' => UgcTunnelStatus::AvisPending]);
        $video = $deal->deliverables()->create([
            'kind' => DeliverableKind::Unboxing,
            'validation_status' => DeliverableValidationStatus::Validated,
            'chrono_started_at' => '2026-12-26 09:20:00',
            'deadline_at' => '2026-12-29 09:20:00',
            'submitted_at' => '2026-12-27 08:00:00',
            'validated_at' => '2026-12-27 15:00:00',
            'video_path' => 'ugc/videos/sur-place.mp4',
            'duree_seconds' => 42,
        ]);
        $this->makeDispute($deal, UgcDisputeType::FalseVisitConfirmation);

        $this->assertSame('Cette décision retire une vidéo', $this->option('favor_producer')['confirm']['warning']['title']);
        $this->assertArrayNotHasKey('warning', $this->option('favor_face')['confirm']);

        $this->resolve($this->dispute(), 44000)->assertOk();

        $this->assertSame('2026-12-28 10:00:00', $video->fresh()->withdrawn_at?->toDateTimeString());
    }

    // ================================================================
    // Fausse confirmation de passage, raison à la Face
    // ================================================================

    #[DataProvider('prestationForms')]
    public function test_false_visit_the_face_is_right_the_deal_continues_and_no_money_moves(string $form): void
    {
        $deal = $this->makeVisitedPrestation($form);
        $dispute = $this->makeDispute($deal, UgcDisputeType::FalseVisitConfirmation);
        $option = $this->readable($this->option('favor_face'));
        $this->assertSame(0, $option['refund_amount']);
        $this->assertFalse($option['closes_deal']);
        $this->assertSame('Confirmer le passage', $option['confirm']['submit_label']);

        $this->resolve($dispute, 0, 'favor_face')->assertOk();

        $this->assertDecided($dispute, refunded: 0, outcome: 'favor_face');
        $this->assertNothingMoved($deal);
        $this->assertSame(UgcTunnelStatus::Received, $deal->shipment()->first()->tunnel_status);
        $this->assertStringContainsString(
            'Un administrateur vous a donné raison sur « Soin visage éclat 60 min ». Le passage reste confirmé et le deal continue.',
            $this->resolvedMessage($this->faceUser->id),
        );
        $this->assertStringContainsString(
            'Le passage reste confirmé et le deal continue. Vous pouvez de nouveau valider la vidéo Avis.',
            $this->resolvedMessage($this->producerUser->id),
        );
    }

    // ================================================================
    // Prestation non assurée, raison à la Face
    // ================================================================

    public function test_not_provided_paid_prestation_the_escrow_goes_back_and_weact_keeps_its_commission(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $dispute = $this->makeDispute($deal, UgcDisputeType::PrestationNotProvided);

        $this->resolve($dispute, 36000, 'favor_face')->assertOk();

        $this->assertDecided($dispute, refunded: 36000, outcome: 'favor_face');
        $this->assertBalances(producer: 36000, face: 0);
        $this->assertClosed($deal, 'cancelled_by_producer');
        $this->assertSame('refunded', $deal->escrowTransaction()->first()->status);
        $this->assertNull($deal->fresh()->commission_refunded_at);
        $this->assertCredits($deal, $dispute, [36000]);
        $this->assertSame(8000, app(PlatformRevenueService::class)->fromBookings());
        $this->assertDatabaseCount('ugc_suspensions', 0);
    }

    public function test_not_provided_prestation_only_no_money_moves_and_weact_keeps_its_commission(): void
    {
        $deal = $this->makePrestationDeal('prestation_only');
        $dispute = $this->makeDispute($deal, UgcDisputeType::PrestationNotProvided);

        $this->resolve($dispute, 0, 'favor_face')->assertOk();

        $this->assertDecided($dispute, refunded: 0, outcome: 'favor_face');
        $this->assertBalances(producer: 0, face: 0);
        $this->assertClosed($deal, 'cancelled_by_producer');
        $this->assertNull($deal->fresh()->commission_refunded_at);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('financial_events', 0);
        $this->assertSame(3000, app(PlatformRevenueService::class)->fromBookings());
        $this->assertDatabaseCount('ugc_suspensions', 0);
        $this->assertStringContainsString(
            'La commission de 3 000 F CFA n\'est pas rendue.',
            $this->resolvedMessage($this->producerUser->id),
        );
    }

    /** Maquette A6 : la Face n'est pas sanctionnée, les montants viennent du deal. */
    public function test_not_provided_the_admin_reads_the_consequences_before_confirming(): void
    {
        $this->makeDispute($this->makePrestationDeal('paid_prestation'), UgcDisputeType::PrestationNotProvided);

        $option = $this->readable($this->option('favor_face'));

        $this->assertSame('Donner raison à Aïcha Dossou ?', $option['confirm']['title']);
        $this->assertSame([
            ['closed', null, 'Le deal est clos. Aïcha Dossou n\'est pas sanctionnée.'],
            ['wallet', '36 000 F CFA', 'sont crédités sur le portefeuille de Spa Lumière.'],
            ['fee', null, 'WeAct garde 8 000 F CFA : 4 000 F CFA de frais et 4 000 F CFA de part de palier.'],
        ], $option['confirm']['consequences']);
        $this->assertSame('Clore et rendre 36 000 F CFA', $option['confirm']['submit_label']);
        $this->assertSame(36000, $option['refund_amount']);
    }

    public function test_not_provided_prestation_only_the_admin_is_told_the_commission_is_kept(): void
    {
        $this->makeDispute($this->makePrestationDeal('prestation_only'), UgcDisputeType::PrestationNotProvided);

        $option = $this->readable($this->option('favor_face'));

        $this->assertSame([
            ['closed', null, 'Le deal est clos. Aïcha Dossou n\'est pas sanctionnée.'],
            ['wallet', '0 F CFA', 'à rendre : WeAct garde la commission de 3 000 F CFA.'],
        ], $option['confirm']['consequences']);
        $this->assertSame('Clore sans remboursement', $option['confirm']['submit_label']);
    }

    // ================================================================
    // Prestation non assurée, raison au Producteur
    // ================================================================

    #[DataProvider('prestationForms')]
    public function test_not_provided_the_producer_is_right_the_deal_continues_without_a_visit(string $form): void
    {
        $deal = $this->makePrestationDeal($form);
        $dispute = $this->makeDispute($deal, UgcDisputeType::PrestationNotProvided);

        $this->assertSame([
            'outcome' => 'favor_producer',
            'title' => 'Le Producteur a raison',
            'action_label' => 'Donner raison au Producteur',
            'closes_deal' => false,
            'refund_amount' => 0,
            'blocked_reason' => null,
            'summary' => [
                ['check', null, 'Le deal continue'],
                ['clock', null, 'Passage possible jusqu\'au 5 janvier 2027'],
                ['wallet', null, 'Aucun mouvement d\'argent'],
            ],
            'confirm' => [
                'title' => 'Donner raison à Spa Lumière ?',
                'consequences' => [
                    ['check', null, 'Le deal continue. Aucun passage n\'est enregistré.'],
                    ['clock', null, 'Aïcha Dossou peut confirmer son passage jusqu\'au 5 janvier 2027.'],
                    ['wallet', null, 'Aucun mouvement d\'argent avec cette décision.'],
                    ['closed', null, 'Sans passage confirmé 48 h après la fin de la période, le booking est clos, Aïcha Dossou est suspendue 7 jours et Spa Lumière est remboursé de tout ce qu\'il a payé.'],
                ],
                'submit_label' => 'Enregistrer la décision',
            ],
        ], $this->readable($this->option('favor_producer')));

        $this->resolve($dispute, 0)->assertOk();

        $this->assertDecided($dispute, refunded: 0);
        $this->assertNothingMoved($deal);
        $shipment = $deal->shipment()->first();
        $this->assertSame(UgcTunnelStatus::AwaitingVisit, $shipment->tunnel_status);
        $this->assertNull($shipment->recu_le);
        $this->assertStringContainsString(
            'Le deal continue : confirmez votre passage au plus tard le 5 janvier 2027, dernier jour de la période de validité.',
            $this->resolvedMessage($this->faceUser->id),
        );
        $this->assertStringContainsString(
            'Un administrateur vous a donné raison sur « Soin visage éclat 60 min ». Le deal continue : Aïcha Dossou peut confirmer son passage jusqu\'au 5 janvier 2027.',
            $this->resolvedMessage($this->producerUser->id),
        );
    }

    public function test_not_provided_decided_after_the_period_does_not_promise_a_visit(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $dispute = $this->makeDispute($deal, UgcDisputeType::PrestationNotProvided);
        $this->travelTo('2027-01-05 23:00:00');

        $option = $this->readable($this->option('favor_producer'));
        $this->assertSame(['closed', null, 'Le booking sera clos automatiquement'], $option['summary'][0]);
        $this->assertSame(['check', null, 'Aucun passage n\'est enregistré.'], $option['confirm']['consequences'][0]);
        $this->assertSame(
            ['clock', null, 'La période de validité s\'est terminée le 5 janvier 2027 : Aïcha Dossou ne peut plus confirmer son passage.'],
            $option['confirm']['consequences'][1],
        );

        $this->resolve($dispute, 0)->assertOk();

        $message = $this->resolvedMessage($this->faceUser->id);
        $this->assertStringContainsString(
            '« Soin visage éclat 60 min ». La période de validité est terminée sans passage confirmé : le booking sera clos et votre accès à l\'UGC suspendu 7 jours. Motif',
            $message,
        );
        $this->assertStringNotContainsString('confirmez votre passage', $message);

        // Le Producteur lit ce qu'il récupère, jamais la suspension de la Face.
        $producer = $this->resolvedMessage($this->producerUser->id);
        $this->assertStringContainsString(
            'La période de validité est terminée sans passage confirmé : le booking sera clos et vous serez remboursé de tout ce que vous avez payé. Motif',
            $producer,
        );
        $this->assertStringNotContainsString('suspen', $producer);
    }

    /**
     * La règle des 48 h de #322 attend la fin du litige, puis s'applique : payé 44 000, tout est rendu
     * (36 000 de séquestre et 8 000 de commission), la Face est suspendue.
     */
    public function test_not_provided_the_producer_is_right_after_the_period_then_the_48_hour_rule_applies(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $dispute = $this->makeDispute($deal, UgcDisputeType::PrestationNotProvided);

        // 48 h après la fin de la période (5 janvier 2027 à 23:59:59 au Bénin) : le litige ouvert arrête tout.
        $this->travelTo('2027-01-07 23:00:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(BookingStatus::Accepted, $deal->fresh()->status);
        $this->assertSame(0, UgcSuspension::query()->count());

        $this->resolve($dispute, 0)->assertOk();
        $this->assertSame(BookingStatus::Accepted, $deal->fresh()->status);
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);

        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(BookingStatus::CancelledByFace, $deal->fresh()->status);
        $this->assertSame(44000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(UgcSuspensionReason::VisitNotConfirmed, UgcSuspension::query()->sole()->reason);
    }

    // ================================================================
    // Communs
    // ================================================================

    /**
     * @return array<string, array{0: UgcDisputeType, 1: string, 2: string, 3: int}>
     */
    public static function closingDecisions(): array
    {
        return [
            'fausse confirmation, prestation seule' => [UgcDisputeType::FalseVisitConfirmation, 'prestation_only', 'favor_producer', 3000],
            'fausse confirmation, payante' => [UgcDisputeType::FalseVisitConfirmation, 'paid_prestation', 'favor_producer', 44000],
            'non assurée, prestation seule' => [UgcDisputeType::PrestationNotProvided, 'prestation_only', 'favor_face', 0],
            'non assurée, payante' => [UgcDisputeType::PrestationNotProvided, 'paid_prestation', 'favor_face', 36000],
        ];
    }

    #[DataProvider('closingDecisions')]
    public function test_a_replayed_decision_moves_nothing_more(UgcDisputeType $type, string $form, string $outcome, int $refund): void
    {
        $deal = $type === UgcDisputeType::FalseVisitConfirmation ? $this->makeVisitedPrestation($form) : $this->makePrestationDeal($form);
        $dispute = $this->makeDispute($deal, $type);
        $this->resolve($dispute, $refund, $outcome)->assertOk();
        $before = $this->moneyAndStates($deal);

        $this->resolve($dispute, $refund, $outcome)->assertConflict();

        $this->assertSame($before, $this->moneyAndStates($deal));
        // 44 000 : la part de la Face, puis la commission.
        $movements = match ($refund) {
            0 => 0,
            44000 => 2,
            default => 1,
        };
        $this->assertDatabaseCount('wallet_transactions', $movements);
        $this->assertDatabaseCount('financial_events', $movements);
        $this->assertSame(2, Notification::query()->where('type', 'ugc_dispute_resolved')->count());
    }

    #[DataProvider('closingDecisions')]
    public function test_a_stale_amount_is_refused(UgcDisputeType $type, string $form, string $outcome, int $refund): void
    {
        $deal = $type === UgcDisputeType::FalseVisitConfirmation ? $this->makeVisitedPrestation($form) : $this->makePrestationDeal($form);
        $dispute = $this->makeDispute($deal, $type);

        $this->resolve($dispute, $refund + 1, $outcome)->assertConflict();

        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertSame('open', $dispute->fresh()->status->value);
    }

    public function test_the_admin_sees_a_prestation_with_its_period_and_the_message(): void
    {
        $this->makeDispute($this->makeVisitedPrestation('prestation_only'), UgcDisputeType::FalseVisitConfirmation);

        $item = $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')->assertOk()->json('data.0');

        $this->assertSame('false_visit_confirmation', $item['type']);
        $this->assertSame('Fausse confirmation de passage', $item['type_label']);
        $this->assertSame('producer', $item['opened_by']);
        $this->assertSame('La Face n’est pas venue', $item['reason_label']);
        $this->assertSame('Aucun rendez-vous à son nom le 26 décembre.', $item['message']);
        $this->assertSame('prestation', $item['deal']['nature']);
        $this->assertSame('UGC prestation seule', $item['deal']['formula_label']);
        $this->assertSame(['2026-12-24', '2027-01-05'], [$item['deal']['validity_starts_on'], $item['deal']['validity_ends_on']]);
        $this->assertSame('Vidéo sur place attendue', $item['shipment']['step_label']);
        $this->assertSame('2026-12-26T09:20:00+00:00', $item['shipment']['recu_le']);
    }

    /** La première vidéo d'une prestation se nomme « Vidéo sur place », jamais « Unboxing » (#340). */
    public function test_the_admin_reads_the_video_of_a_prestation_as_filmed_on_site(): void
    {
        $deal = $this->makeVisitedPrestation('paid_prestation', ['tunnel_status' => UgcTunnelStatus::UnboxingInReview]);
        $deal->deliverables()->create([
            'kind' => DeliverableKind::Unboxing,
            'validation_status' => DeliverableValidationStatus::InReview,
            'chrono_started_at' => '2026-12-26 09:20:00',
            'deadline_at' => '2026-12-29 09:20:00',
            'submitted_at' => '2026-12-27 08:00:00',
            'video_path' => 'ugc/videos/sur-place.mp4',
            'duree_seconds' => 42,
        ]);
        $this->makeDispute($deal, UgcDisputeType::FalseVisitConfirmation);

        $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')->assertOk()
            ->assertJsonPath('data.0.videos.0.kind_label', 'Vidéo sur place');
    }

    public function test_a_withdrawn_report_reads_as_abandoned_in_the_history(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $dispute = $this->makeDispute($deal, UgcDisputeType::PrestationNotProvided);
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/disputes/{$dispute->uuid}/withdraw")->assertOk();

        $history = $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes/history')->assertOk()->json('data.0');
        $this->assertStringContainsString('signalement abandonné', str_replace("\u{00A0}", ' ', json_encode($history, JSON_UNESCAPED_UNICODE) ?: ''));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function prestationForms(): array
    {
        return [
            'prestation seule' => ['prestation_only'],
            'prestation payante' => ['paid_prestation'],
        ];
    }

    private function dispute(): UgcDispute
    {
        return UgcDispute::query()->sole();
    }

    private function assertClosed(Booking $deal, string $status): void
    {
        $fresh = $deal->fresh();
        $this->assertSame($status, $fresh->status->value);
        $this->assertSame(UgcTunnelStatus::ClosedByDispute, $fresh->shipment->tunnel_status);
        $this->assertNull($fresh->cancellation_reason);
        $this->assertNull($fresh->settlement_due_at);
    }

    private function assertNothingMoved(Booking $deal): void
    {
        $this->assertBalances(producer: 0, face: 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('financial_events', 0);
        $this->assertSame('accepted', $deal->fresh()->status->value);
        $this->assertNull($deal->fresh()->commission_refunded_at);
        if ($deal->montant_remuneration !== null) {
            $this->assertSame('locked', $deal->escrowTransaction()->first()->status);
        }
    }

    /**
     * Les écritures de portefeuille et les lignes d'audit, propres au litige, dans l'ordre.
     *
     * @param  list<int>  $amounts
     */
    private function assertCredits(Booking $deal, UgcDispute $dispute, array $amounts): void
    {
        $this->assertSame(
            array_map(fn (int $amount): array => [$this->producerUser->id, $deal->id, 'credit', $amount, 'Remboursement suite à un litige UGC'], $amounts),
            WalletTransaction::query()->orderBy('id')->get()
                ->map(fn (WalletTransaction $credit): array => [$credit->user_id, $credit->booking_id, $credit->type, $credit->amount, $credit->description])->all(),
        );
        $this->assertSame(
            array_map(fn (int $amount): array => ['refund', $deal->id, $amount, $dispute->id], $amounts),
            FinancialEvent::query()->orderBy('id')->get()
                ->map(fn (FinancialEvent $event): array => [$event->type->value, $event->booking_id, $event->amount, $event->metadata['ugc_dispute_id']])->all(),
        );
    }

    private function resolvedMessage(int $userId): string
    {
        return str_replace(["\u{00A0}", "\u{202F}"], ' ', (string) Notification::query()
            ->where('user_id', $userId)->where('type', 'ugc_dispute_resolved')->sole()->data['message']);
    }
}
