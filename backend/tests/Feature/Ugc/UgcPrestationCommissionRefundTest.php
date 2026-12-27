<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\AdminRole;
use App\Enums\CandidatureStatus;
use App\Enums\DisputeResolutionOutcome;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcRefundReason;
use App\Enums\UgcTunnelStatus;
use App\Enums\WalletCreditMotif;
use App\Mail\WalletCreditedMail;
use App\Models\Admin;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\MissionPaymentCandidature;
use App\Models\Notification;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\FedapayService;
use App\Services\PlatformRevenueService;
use App\Services\Ugc\UgcRefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Commission de publication d'une mission prestation seule (#339) : WeAct la garde dès qu'une Face est
 * venue ; si aucune n'est venue, elle est rendue une seule fois, quand toutes les places sont réglées.
 *
 * Exemple de la spec #330 : valeur 60 000, 3 places, commission de 3 000. Date limite le 29 décembre 2026,
 * période du 24 décembre au 5 janvier, absence le 7 janvier 2027 à 23:00 UTC.
 */
class UgcPrestationCommissionRefundTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    /** Lendemain de la date limite. */
    private const AFTER_DEADLINE = '2026-12-30 08:00:00';

    /** Date limite au 29 décembre inclus, plus 72 h : jusqu'au 2 janvier à minuit au Bénin. */
    private const LAST_SECOND_TO_ANSWER = '2027-01-01 22:59:59';

    private const ANSWER_TIME_OVER = '2027-01-01 23:00:00';

    /** Période finie depuis 48 h : les absences sont closes. */
    private const AFTER_PERIOD = '2027-01-07 23:00:00';

    private const TITLE = 'Appel UGC : soin visage éclat';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 10:00:00');
        Storage::fake('local');
        Storage::fake('public');
        Mail::fake();
        $this->setUpDisputeParties();
    }

    // ---------------------------------------------------------------- Aucune Face n'est venue

    public function test_three_absent_faces_give_the_commission_back_once(): void
    {
        $mission = $this->missionWithPlaces(3);
        $this->assertSame(3000, $this->revenue());

        $this->travelTo(self::AFTER_PERIOD);
        $this->closeAbsences();
        $this->control();

        $this->assertGivenBack($mission, UgcRefundReason::NoFaceCame);
        $this->control();
        $this->assertGivenBack($mission, UgcRefundReason::NoFaceCame);
    }

    /** À domicile, aucune Face ne devait venir : les textes parlent du passage. */
    public function test_at_home_the_commission_comes_back_without_saying_that_no_face_came(): void
    {
        $mission = $this->missionWithPlaces(1);
        $mission->update(['prestation_location' => 'at_face_home', 'prestation_address' => null]);

        $this->travelTo(self::AFTER_PERIOD);
        $this->closeAbsences();
        $this->control();

        $label = "Remboursement sur votre portefeuille WeAct\u{00A0}: aucun passage n'a été confirmé";
        $text = "Aucun passage n'a été confirmé pour « ".self::TITLE.' ».';
        $this->assertSame([$label], WalletTransaction::query()->pluck('description')->all());
        $this->assertStringStartsWith($text, Notification::query()->where('type', 'ugc_commission_refunded')->sole()->data['message']);
        Mail::assertQueued(WalletCreditedMail::class, fn (WalletCreditedMail $mail): bool => $mail->motif->label() === $label
            && str_starts_with((string) $mail->outcomeNote, $text));
    }

    /** Personne n'a jamais postulé : rendue le lendemain de la date limite, avec l'événement financier. */
    public function test_a_mission_without_any_candidature_gives_the_commission_back_the_day_after_the_deadline(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);

        $this->travelTo('2026-12-29 22:59:59');
        $this->control();
        $this->assertKept($mission);
        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);

        $this->travelTo(self::AFTER_DEADLINE);
        $this->control();
        $this->assertGivenBack($mission, UgcRefundReason::MissionDeadlineExpired);
    }

    /**
     * Une candidature attend : le Producteur a 72 h après la date limite pour y répondre. La mission reste
     * ouverte et la commission reste chez WeAct jusque-là, puis elle est rendue une seule fois.
     */
    #[DataProvider('unansweredMissions')]
    public function test_a_candidature_the_producer_can_still_accept_holds_the_commission(bool $onePlaceLost, UgcRefundReason $reason): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        $pending = $this->addCandidature($mission, CandidatureStatus::Pending);
        if ($onePlaceLost) {
            $this->addPlace($mission)->update(['status' => CandidatureStatus::Cancelled]);
        }

        foreach ([self::AFTER_DEADLINE, self::LAST_SECOND_TO_ANSWER] as $instant) {
            $this->travelTo($instant);
            $this->finishMissions();
            $this->control();
            $this->assertKept($mission);
            $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
            $this->assertFalse(app(UgcRefundService::class)->closeMissionPastDeadlineWithoutEngagement($mission), 'Relu sous verrou.');
            $this->assertKept($mission);
        }

        $this->travelTo(self::ANSWER_TIME_OVER);
        $this->control();
        $this->assertGivenBack($mission, $reason);
        $this->control();
        $this->assertGivenBack($mission, $reason);
        $this->assertSame(CandidatureStatus::Pending, $pending->fresh()->status);
    }

    /** @return array<string, array{0: bool, 1: UgcRefundReason}> */
    public static function unansweredMissions(): array
    {
        return [
            'aucune place retenue' => [false, UgcRefundReason::MissionDeadlineExpired],
            'une Face avait confirmé, puis est partie' => [true, UgcRefundReason::NoFaceCame],
        ];
    }

    /** Dans ces 72 h, le Producteur retient la Face : la place vit, la commission attend son passage. */
    public function test_a_face_accepted_after_the_deadline_keeps_the_mission_alive(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        $pending = $this->addCandidature($mission, CandidatureStatus::Pending);
        $this->travelTo(self::AFTER_DEADLINE);
        $this->control();

        $pending->update(['status' => CandidatureStatus::Accepted, 'accepted_at' => now()]);
        $this->travelTo(self::ANSWER_TIME_OVER);
        $this->control();

        $this->assertKept($mission);
        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
    }

    /** Clôturée par le Producteur : il ne peut plus répondre, rien à attendre. */
    public function test_a_candidature_of_a_closed_mission_holds_nothing(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        $this->addCandidature($mission, CandidatureStatus::Pending);
        $mission->update(['status' => MissionStatus::Closed]);

        $this->travelTo(self::AFTER_DEADLINE);
        $this->control();

        $this->assertGivenBack($mission, UgcRefundReason::MissionDeadlineExpired);
    }

    /** Une renoncée par la Face, une libérée par le Producteur, une libérée après confirmation aussi. */
    public function test_renounced_and_released_places_give_the_commission_back_the_day_after_the_deadline(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        $renounced = $this->addPlace($mission);
        $released = [$this->addPlace($mission), $this->addPlace($mission)];

        $this->actingAs($renounced->face->user)->postJson("/api/v1/face/candidatures/{$renounced->uuid}/renounce")->assertOk();
        foreach ($released as $place) {
            $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/release")->assertOk();
        }
        $this->control();
        $this->assertKept($mission);

        $this->travelTo(self::AFTER_DEADLINE);
        $this->control();
        $this->assertGivenBack($mission, UgcRefundReason::NoFaceCame);
    }

    // ---------------------------------------------------------------- Une place vivante bloque

    /** @return array<string, array{0: \Closure(self, Mission): mixed}> */
    public static function livingPlaces(): array
    {
        return [
            'retenue, sans réponse' => [fn (self $t, Mission $m) => $t->addCandidature($m, CandidatureStatus::Accepted, ['accepted_at' => now()])],
            'confirmée, en attente de passage' => [fn (self $t, Mission $m) => $t->addPlace($m)],
            'litige ouvert' => [fn (self $t, Mission $m) => $t->makeDispute($t->addPlace($m), UgcDisputeType::PrestationNotProvided)],
        ];
    }

    /** La date limite tombe avant la fin de la période : la commission attend les Faces qui doivent encore venir. */
    #[DataProvider('livingPlaces')]
    public function test_a_living_place_holds_the_commission_after_the_deadline(\Closure $arrange): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        $this->addPlace($mission)->update(['status' => CandidatureStatus::Cancelled]);
        $arrange($this, $mission);

        $this->travelTo(self::AFTER_DEADLINE);
        $this->finishMissions();
        $this->control();

        $this->assertKept($mission);
        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
        $this->assertFalse(app(UgcRefundService::class)->closeMissionPastDeadlineWithoutEngagement($mission), 'Relu sous verrou.');
        $this->assertKept($mission);
    }

    /** Un litige ouvert tient sa place au-delà de l'absence ; la commission ne part qu'une fois la place close. */
    public function test_an_open_dispute_holds_the_commission_until_its_place_is_closed(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        $this->addPlace($mission);
        $dispute = $this->makeDispute($this->addPlace($mission), UgcDisputeType::PrestationNotProvided);

        $this->travelTo(self::AFTER_PERIOD);
        $this->closeAbsences();
        $this->control();
        $this->assertKept($mission);

        $dispute->update(['status' => UgcDisputeStatus::Withdrawn, 'withdrawn_at' => now()]);
        $this->closeAbsences();
        $this->control();
        $this->assertGivenBack($mission, UgcRefundReason::NoFaceCame);
    }

    // ---------------------------------------------------------------- Une Face est venue

    /** @return array<string, array{0: CandidatureStatus, 1: UgcTunnelStatus}> */
    public static function visits(): array
    {
        return [
            'venue, vidéos en cours' => [CandidatureStatus::InProgress, UgcTunnelStatus::Received],
            'venue, puis place libérée après une suspension' => [CandidatureStatus::Cancelled, UgcTunnelStatus::Suspended],
            'venue, tout est livré' => [CandidatureStatus::Completed, UgcTunnelStatus::Completed],
        ];
    }

    #[DataProvider('visits')]
    public function test_one_visit_out_of_three_keeps_the_commission(CandidatureStatus $status, UgcTunnelStatus $tunnel): void
    {
        $mission = $this->missionWithPlaces(2);
        $this->addPlace($mission, ['tunnel_status' => $tunnel, 'recu_le' => '2026-12-26 09:20:00'])->update(['status' => $status]);

        $this->travelTo(self::AFTER_PERIOD);
        $this->closeAbsences();
        $this->control();
        $this->assertSame(2, $mission->candidatures()->where('status', CandidatureStatus::Cancelled)
            ->whereHas('shipment', fn ($q) => $q->where('tunnel_status', UgcTunnelStatus::AwaitingVisit))->count());
        $this->assertKept($mission);

        $this->finishMissions();
        $this->control();
        $this->assertKept($mission);
        if ($status === CandidatureStatus::Completed) {
            $this->assertSame(MissionStatus::Completed, $mission->fresh()->status);
        }
    }

    // ---------------------------------------------------------------- Litiges (contrat avec #340)

    /**
     * @return array<string, array{0: UgcDisputeType, 1: DisputeResolutionOutcome, 2: bool}>
     */
    public static function decisions(): array
    {
        return [
            'fausse confirmation, raison au Producteur : pas venue' => [UgcDisputeType::FalseVisitConfirmation, DisputeResolutionOutcome::FavorProducer, false],
            'fausse confirmation, raison à la Face : venue' => [UgcDisputeType::FalseVisitConfirmation, DisputeResolutionOutcome::FavorFace, true],
            'prestation non assurée, raison à la Face : WeAct garde' => [UgcDisputeType::PrestationNotProvided, DisputeResolutionOutcome::FavorFace, true],
            'prestation non assurée, raison au Producteur : pas venue' => [UgcDisputeType::PrestationNotProvided, DisputeResolutionOutcome::FavorProducer, false],
        ];
    }

    /** Place close par la décision, seule place de la mission. */
    #[DataProvider('decisions')]
    public function test_a_decided_dispute_says_whether_the_commission_is_kept(UgcDisputeType $type, DisputeResolutionOutcome $outcome, bool $kept): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        $place = $this->addPlace($mission, $type === UgcDisputeType::FalseVisitConfirmation ? ['recu_le' => '2026-12-26 09:20:00'] : []);
        $place->shipment()->update(['tunnel_status' => UgcTunnelStatus::ClosedByDispute]);
        $place->update(['status' => CandidatureStatus::Cancelled]);
        $this->makeDispute($place, $type, ['status' => UgcDisputeStatus::Resolved, 'outcome' => $outcome, 'resolved_at' => now()]);

        $this->travelTo(self::AFTER_DEADLINE);
        $this->finishMissions();
        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
        $this->control();

        $kept ? $this->assertKept($mission) : $this->assertGivenBack($mission, UgcRefundReason::NoFaceCame);
    }

    // ---------------------------------------------------------------- Mission déjà clôturée

    /** @return array<string, array{0: bool}> */
    public static function closers(): array
    {
        return ['par la fin des missions UGC' => [false], 'par le Producteur' => [true]];
    }

    /** Le message P4 ne dépend pas de qui a clôturé la mission. */
    #[DataProvider('closers')]
    public function test_a_mission_already_closed_still_gives_the_commission_back(bool $byProducer): void
    {
        $mission = $this->missionWithPlaces(3);
        if ($byProducer) {
            $this->actingAs($this->producerUser)->postJson("/api/v1/producer/missions/{$mission->uuid}/close")->assertOk();
            $this->travelTo(self::AFTER_DEADLINE);
            $this->control();
            $this->assertKept($mission);
        }

        $this->travelTo(self::AFTER_PERIOD);
        $this->closeAbsences();
        $this->finishMissions();
        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
        $this->assertSame($byProducer, $mission->fresh()->closed_by_producer_at !== null);

        $this->control();
        $this->finishMissions();
        $this->assertGivenBack($mission, UgcRefundReason::NoFaceCame);
    }

    /** Plus de recrutement : ni réouverture, ni Face retenue, ni places ajoutées. */
    public function test_a_mission_whose_commission_is_given_back_no_longer_recruits(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        $pending = $this->addCandidature($mission, CandidatureStatus::Pending);
        $this->travelTo(self::ANSWER_TIME_OVER);
        $this->control();
        $this->assertGivenBack($mission, UgcRefundReason::MissionDeadlineExpired);

        $this->actingAs($this->producerUser);
        $this->postJson("/api/v1/producer/missions/{$mission->uuid}/reopen")->assertUnprocessable();
        $this->postJson("/api/v1/producer/candidatures/{$pending->uuid}/accept")->assertUnprocessable();
        $this->postJson("/api/v1/producer/missions/{$mission->uuid}/add-places", ['places' => 1])->assertUnprocessable();
        $this->getJson("/api/v1/producer/missions/{$mission->uuid}")->assertOk()
            ->assertJsonPath('data.can_reopen', false)
            ->assertJsonPath('data.can_add_places', false)
            ->assertJsonPath('data.commission_refund', 'done');
        $this->assertSame(CandidatureStatus::Pending, $pending->fresh()->status);
        $this->assertSame(3, $mission->fresh()->nombre_faces_voulu);
    }

    // ---------------------------------------------------------------- Une seule fois

    /** Producteur au compte supprimé : noté à rembourser à la main, jamais crédité, plus un revenu. */
    public function test_a_deleted_producer_is_never_credited(): void
    {
        $mission = $this->missionWithPlaces(1);
        $mission->update(['fedapay_transaction_id' => 910]);
        $mission->candidatures()->update(['status' => CandidatureStatus::Cancelled]);
        $this->producerUser->update(['email' => User::anonymizedEmailFor($this->producerUser->id)]);

        $this->travelTo(self::AFTER_DEADLINE);
        $this->control();
        $this->control();

        $fresh = $mission->fresh();
        $this->assertSame(MissionStatus::Closed, $fresh->status);
        $this->assertNotNull($fresh->commission_refund_requested_at);
        $this->assertNull($fresh->commission_refunded_at);
        $this->assertSame(UgcRefundReason::NoFaceCame, $fresh->commission_refund_reason);
        $due = FinancialEvent::query()->sole();
        $this->assertSame(['manual_refund_due', 3000, '910'], [$due->status, (int) $due->amount, $due->fedapay_ref]);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, $this->revenue());
        $this->assertSame(0, Notification::query()->where('type', 'ugc_commission_refunded')->count());
        Mail::assertNotQueued(WalletCreditedMail::class);
    }

    public function test_a_refund_already_requested_is_left_alone(): void
    {
        $mission = $this->missionWithPlaces(1);
        $mission->candidatures()->update(['status' => CandidatureStatus::Cancelled]);
        $mission->update(['commission_refund_requested_at' => now(), 'commission_refund_reason' => UgcRefundReason::NoFaceCame]);

        $this->travelTo(self::AFTER_DEADLINE);
        $this->control();
        $this->assertFalse(app(UgcRefundService::class)->closeMissionPastDeadlineWithoutEngagement($mission));

        $this->assertNull($mission->fresh()->commission_refunded_at);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(0, FinancialEvent::query()->count());
    }

    /** Vue de l'admin : 3 000 comptés, puis plus rien, jamais -3 000. */
    public function test_the_admin_revenue_counts_the_refund_once(): void
    {
        $mission = $this->missionWithPlaces(3);
        $this->mock(FedapayService::class, fn (MockInterface $mock) => $mock->shouldReceive('getBalanceSummary')->andReturn([]));
        $admin = Admin::factory()->create(['role' => AdminRole::SuperAdmin]);
        $total = fn (): int => (int) $this->actingAs($admin)->getJson('/api/v1/admin/finance/overview')->assertOk()->json('data.platform.amount');
        $this->assertSame(3000, $total());

        $this->travelTo(self::AFTER_PERIOD);
        $this->closeAbsences();
        $this->control();

        $this->assertGivenBack($mission, UgcRefundReason::NoFaceCame);
        $this->assertSame(0, $total());
    }

    // ---------------------------------------------------------------- Mission payante (D11)

    /**
     * Mission payante : une place renoncée la veille de la date limite, une candidature en attente. Le
     * Producteur garde ses 72 h, jusqu'au 1er janvier 2027 à 23:00 UTC.
     */
    public function test_a_paid_mission_stays_open_while_the_producer_can_still_answer(): void
    {
        $mission = $this->paidMissionWithoutVisit();
        $this->addCandidature($mission, CandidatureStatus::Pending);

        foreach ([self::AFTER_DEADLINE, '2027-01-01 22:59:59'] as $moment) {
            $this->travelTo($moment);
            $this->artisan('missions:expire-unanswered-candidatures')->assertSuccessful();
            $this->finishMissions();
            $this->control();
            $this->assertSame(MissionStatus::Published, $mission->fresh()->status, $moment);
        }

        $this->travelTo('2027-01-01 23:00:00');
        $this->finishMissions();
        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertNull($mission->fresh()->commission_refund_requested_at);
    }

    /** Même délai quand une autre place a fini en litige : toute mission prestation payante garde les 72 h. */
    public function test_a_disputed_place_does_not_shorten_the_time_to_answer(): void
    {
        $mission = $this->paidMissionWithoutVisit();
        $mission->candidatures()->sole()->shipment()->update(['tunnel_status' => UgcTunnelStatus::ClosedByDispute]);
        $this->addCandidature($mission, CandidatureStatus::Pending);

        $this->travelTo('2027-01-01 22:59:59');
        $this->finishMissions();
        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);

        $this->travelTo('2027-01-01 23:00:00');
        $this->finishMissions();
        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
    }

    /** Un paiement ouvert puis abandonné laisse sa candidature en attente pour toujours : la mission se clôt quand même. */
    public function test_an_abandoned_payment_does_not_keep_a_paid_mission_open(): void
    {
        $mission = $this->paidMissionWithoutVisit();
        $stuck = $this->addCandidature($mission, CandidatureStatus::Pending);
        MissionPaymentCandidature::create([
            'mission_payment_id' => null,
            'candidature_id' => $stuck->id,
            'face_id' => $stuck->face_id,
            'montant_face_recoit' => 36000,
            'escrow_status' => EscrowStatus::Pending,
            'fedapay_transaction_id' => '7701',
        ]);

        $this->travelTo('2027-01-01 23:00:00');
        $this->finishMissions();

        $this->assertSame(CandidatureStatus::Pending, $stuck->fresh()->status);
        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
    }

    public function test_a_paid_mission_without_any_candidature_to_answer_closes_the_day_after_the_deadline(): void
    {
        $mission = $this->paidMissionWithoutVisit();

        $this->travelTo(self::AFTER_DEADLINE);
        $this->finishMissions();

        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
    }

    /** @return array<string, array{0: \Closure(self, Mission): mixed, 1: string}> Ce qui existe sur la mission, et quand elle se ferme. */
    public static function paidMissionsNobodyConfirmed(): array
    {
        return [
            'aucune candidature' => [fn () => null, self::AFTER_DEADLINE],
            'candidature refusée' => [fn (self $t, Mission $m) => $t->addCandidature($m, CandidatureStatus::Rejected), self::AFTER_DEADLINE],
            'place payée, jamais confirmée' => [fn (self $t, Mission $m) => $t->addCandidature($m, CandidatureStatus::Cancelled, ['accepted_at' => now()]), self::AFTER_DEADLINE],
            'candidature sans réponse' => [fn (self $t, Mission $m) => $t->addCandidature($m, CandidatureStatus::Pending), self::ANSWER_TIME_OVER],
        ];
    }

    /** Payante, aucune place jamais confirmée : elle ne reste pas publiée pour toujours. Aucun argent ne bouge. */
    #[DataProvider('paidMissionsNobodyConfirmed')]
    public function test_a_paid_mission_nobody_confirmed_is_closed(\Closure $arrange, string $closesAt): void
    {
        $mission = $this->makePrestationMission('paid_prestation', $this->producer);
        $arrange($this, $mission);

        $this->travelTo($closesAt === self::AFTER_DEADLINE ? '2026-12-29 22:59:59' : self::LAST_SECOND_TO_ANSWER);
        $this->finishMissions();
        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);

        $this->travelTo($closesAt);
        $this->finishMissions();
        $this->finishMissions();

        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
        $this->assertNull($mission->fresh()->closed_by_producer_at);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(0, FinancialEvent::query()->count());
    }

    /** Une place payée que la Face peut encore confirmer garde la mission ouverte. */
    public function test_a_paid_mission_stays_open_while_a_face_can_still_confirm(): void
    {
        $mission = $this->makePrestationMission('paid_prestation', $this->producer);
        $this->addCandidature($mission, CandidatureStatus::Accepted, ['accepted_at' => now()]);

        $this->travelTo(self::ANSWER_TIME_OVER);
        $this->finishMissions();

        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
    }

    /** Mission produit payante : même situation, comportement d'avant. */
    public function test_a_paid_product_mission_nobody_confirmed_is_left_as_before(): void
    {
        $mission = $this->makePrestationMission('paid_prestation', $this->producer);
        $mission->forceFill(['ugc_nature' => 'product'])->save();

        $this->travelTo(self::ANSWER_TIME_OVER);
        $this->finishMissions();

        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
    }

    // ---------------------------------------------------------------- Ce que la fenêtre « Clôturer » annonce

    /** @return array<string, array{0: \Closure(self, Mission): mixed, 1: bool, 2: bool}> */
    public static function closingTexts(): array
    {
        return [
            'aucune Face' => [fn () => null, false, false],
            'confirmée, pas encore venue' => [fn (self $t, Mission $m) => $t->addPlace($m), true, false],
            'renoncée' => [fn (self $t, Mission $m) => $t->addPlace($m)->update(['status' => CandidatureStatus::Cancelled]), true, false],
            'venue' => [fn (self $t, Mission $m) => $t->addPlace($m, ['tunnel_status' => UgcTunnelStatus::Received, 'recu_le' => '2026-12-24 09:20:00']), true, true],
        ];
    }

    #[DataProvider('closingTexts')]
    public function test_the_closing_dialog_reads_whether_the_commission_is_kept(\Closure $arrange, bool $confirmed, bool $kept): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        $arrange($this, $mission);
        $expected = ['amount' => 3000, 'deadline' => '2026-12-29', 'face_confirmed' => $confirmed, 'prestation_commission_kept' => $kept];

        $this->actingAs($this->producerUser)->getJson('/api/v1/producer/missions')->assertJsonPath('data.0.publication_commission', $expected);
        $this->getJson("/api/v1/producer/missions/{$mission->uuid}")->assertJsonPath('data.publication_commission', $expected);
    }

    // ---------------------------------------------------------------- Outils

    private function missionWithPlaces(int $places): Mission
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer);
        for ($i = 0; $i < $places; $i++) {
            $this->addPlace($mission);
        }

        return $mission;
    }

    /** @param  array<string, mixed>  $shipment */
    private function addPlace(Mission $mission, array $shipment = []): Candidature
    {
        $face = Face::factory()->create();
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id, 'balance' => 0]);

        return $this->addPrestationPlace($mission, $face, $shipment);
    }

    /** @param  array<string, mixed>  $attributes */
    private function addCandidature(Mission $mission, CandidatureStatus $status, array $attributes = []): Candidature
    {
        $face = Face::factory()->create();
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id, 'balance' => 0]);

        return Candidature::create(['face_id' => $face->id, 'mission_id' => $mission->id, 'status' => $status, ...$attributes])->refresh();
    }

    /** Mission payante dont la seule place, confirmée, a été renoncée : son argent est déjà rendu. */
    private function paidMissionWithoutVisit(): Mission
    {
        $mission = $this->makePrestationMission('paid_prestation', $this->producer);
        $place = $this->addPlace($mission);
        $place->update(['status' => CandidatureStatus::Cancelled]);
        $place->paymentEntry()->update(['escrow_status' => EscrowStatus::Refunded, 'refunded_total' => 44000]);

        return $mission;
    }

    private function closeAbsences(): void
    {
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
    }

    private function finishMissions(): void
    {
        $this->artisan('missions:complete-finished-ugc')->assertSuccessful();
    }

    private function control(): void
    {
        $this->artisan('ugc:expire-unaccepted-deals')->assertSuccessful();
    }

    private function revenue(): int
    {
        return app(PlatformRevenueService::class)->fromMissions();
    }

    /** 3 000 F rendus, une seule fois : portefeuille, journal, revenus, notification et e-mail. */
    private function assertGivenBack(Mission $mission, UgcRefundReason $reason): void
    {
        $noFaceCame = $reason === UgcRefundReason::NoFaceCame;
        $fresh = $mission->fresh();
        $this->assertSame(MissionStatus::Closed, $fresh->status);
        $this->assertNotNull($fresh->commission_refunded_at);
        $this->assertSame($reason, $fresh->commission_refund_reason);

        $credit = WalletTransaction::query()->sole();
        $this->assertSame(
            [$this->producerUser->id, 3000, $noFaceCame
                ? "Remboursement sur votre portefeuille WeAct\u{00A0}: aucune Face n'est venue"
                : 'Remboursement de la commission — deal UGC non abouti'],
            [$credit->user_id, (int) $credit->amount, $credit->description],
        );
        $this->assertSame(3000, (int) $this->producerUser->fresh()->balance);

        $event = FinancialEvent::query()->sole();
        $this->assertSame(
            ['refund', 3000, 'refunded', null, null, $mission->id],
            [$event->type->value, (int) $event->amount, $event->status, $event->booking_id, $event->fedapay_ref, $event->metadata['mission_id']],
        );
        $this->assertSame(0, $this->revenue());

        $notice = Notification::query()->where('type', 'ugc_commission_refunded')->sole();
        $this->assertSame($this->producerUser->id, $notice->user_id);
        $this->assertSame('/producer/wallet', $notice->data['url']);
        $this->assertSame(
            $noFaceCame
                ? "Aucune Face n'est venue pour « ".self::TITLE." ». Les 3\u{202F}000\u{00A0}F\u{00A0}CFA de commission sont crédités sur votre portefeuille WeAct. La mission est clôturée."
                : "Votre commission UGC de 3\u{202F}000\u{00A0}F\u{00A0}CFA a été créditée sur votre portefeuille WeAct.",
            $notice->data['message'],
        );
        Mail::assertQueued(WalletCreditedMail::class, 1);
        Mail::assertQueued(WalletCreditedMail::class, fn (WalletCreditedMail $mail): bool => $mail->hasTo($this->producerUser->email)
            && $mail->amount === 3000
            && $mail->newBalance === 3000
            && $mail->motif === ($noFaceCame ? WalletCreditMotif::UgcNoFaceCame : WalletCreditMotif::UgcCommissionRefund)
            && $mail->outcomeNote === ($noFaceCame ? "Aucune Face n'est venue pour « ".self::TITLE.' ». La mission est clôturée.' : null));
    }

    private function assertKept(Mission $mission): void
    {
        $fresh = $mission->fresh();
        $this->assertNull($fresh->commission_refund_requested_at);
        $this->assertNull($fresh->commission_refunded_at);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(0, FinancialEvent::query()->count());
        $this->assertSame(0, Notification::query()->where('type', 'ugc_commission_refunded')->count());
        $this->assertSame(3000, $this->revenue());
    }
}
