<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\CandidatureStatus;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcRefundReason;
use App\Enums\UgcSuspensionReason;
use App\Enums\UgcTunnelStatus;
use App\Mail\UgcDisputeMail;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\UgcDispute;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\PlatformRevenueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Litiges d'une place de mission prestation (#340), décision de l'admin.
 *
 * Montants de la spec #330, par place d'une mission payante : 44 000 payés, 36 000 de séquestre, 8 000 pour
 * WeAct. Fausse confirmation gagnée par le Producteur : 44 000 rendus, WeAct 0. Prestation non assurée gagnée
 * par la Face : 36 000 rendus, WeAct garde 8 000. Mission prestation seule : 3 places, 3 000 de commission de
 * publication, qu'aucune décision ne rend : seul le contrôle horaire de #339 le fait, une fois.
 */
class AdminUgcPrestationPlaceDisputeTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    /** 48 h après le 5 janvier 2027, dernier jour de la période (heure du Bénin). */
    private const AFTER_PERIOD = '2027-01-07 23:00:00';

    /** Mots d'un produit ou d'un booking : jamais sur ces litiges. */
    private const FOREIGN_WORDS = '/produit|colis|unboxing|booking|réception/iu';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-28 10:00:00');
        Mail::fake();
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
        $this->producer->update(['agency_name' => 'Spa Lumière']);
    }

    // ---------------------------------------------------------------- Argent d'une place payante

    public function test_a_false_visit_won_by_the_producer_gives_back_everything_paid_for_the_place(): void
    {
        $place = $this->visited('paid_prestation');
        $this->assertSame(8000, $this->revenue());
        $dispute = $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation);
        $this->assertSame(44000, $this->option('favor_producer')['refund_amount']);

        $this->resolve($dispute, 44000)
            ->assertOk()
            ->assertJsonPath('data.amounts.paid', 44000)
            ->assertJsonPath('data.amounts.held', 0)
            ->assertJsonPath('data.amounts.held_note', "44\u{202F}000\u{00A0}F\u{00A0}CFA déjà rendus au Producteur le 28/12/2026");

        $this->assertDecided($dispute, refunded: 44000);
        $this->assertBalances(producer: 44000, face: 0);
        $this->assertSame([[44000, 'Remboursement suite à un litige UGC']], $this->credits());
        $this->assertSame([44000], $this->refundEvents($dispute));
        $this->assertSame(0, $this->revenue());
        $this->assertPlaceClosed($place);
        $this->assertSame(EscrowStatus::Refunded, $place->paymentEntry()->sole()->escrow_status);
        $this->assertProducerReads($place, ['refunded' => 44000, 'already_refunded' => 0, 'kept' => 0, 'paid' => 44000]);

        $told = $this->told($this->producerUser);
        $this->assertStringContainsString('Un administrateur vous a donné raison sur « Soin visage éclat 60 min ». La place est close. 44 000 F CFA ont été crédités sur votre portefeuille.', $told);
        $this->assertStringNotContainsString('WeAct garde', $told);
        $this->assertStringContainsString('Un administrateur a donné raison à Spa Lumière sur « Soin visage éclat 60 min ». La place est close. Vous n\'avez pas de vidéo à envoyer.', $this->told($this->faceUser));
        $this->assertStringNotContainsString('F CFA', $this->told($this->faceUser));

        $this->assertReplayMovesNothing($place, $dispute, 44000);
    }

    /** La Face suspendue avant : le séquestre est déjà rendu, la décision ne rend plus que la part de WeAct. */
    public function test_a_false_visit_won_after_a_suspension_gives_back_only_what_is_left(): void
    {
        $place = $this->visited('paid_prestation');
        $dispute = $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation);
        $this->travelTo('2026-12-29 09:20:01');
        $this->suspendFace($place);
        $this->assertBalances(producer: 36000, face: 0);

        $option = $this->readable($this->option('favor_producer'));
        $this->assertSame(8000, $option['refund_amount']);
        $this->assertSame(['wallet', '8 000 F CFA', 'de part de WeAct rendus à Spa Lumière, en plus des 36 000 F CFA déjà rendus'], $option['summary'][1]);
        $this->assertSame(['wallet', '8 000 F CFA', 'de part de WeAct sont crédités sur le portefeuille de Spa Lumière.'], $option['confirm']['consequences'][1]);
        $this->assertSame(['wallet', null, 'Les 36 000 F CFA ont déjà été rendus le 29 décembre 2026, à la suspension d\'Aïcha Dossou.'], $option['confirm']['consequences'][2]);

        $this->resolve($dispute, 8000)->assertOk();

        $this->assertDecided($dispute, refunded: 8000);
        $this->assertSame([36000, 8000], array_column($this->credits(), 0));
        $this->assertBalances(producer: 44000, face: 0);
        $this->assertSame([8000], $this->refundEvents($dispute));
        $this->assertSame(0, $this->revenue());
        $this->assertProducerReads($place, ['refunded' => 8000, 'already_refunded' => 36000, 'kept' => 0, 'paid' => 44000]);
        // Le Producteur n'apprend jamais la suspension.
        $this->assertStringNotContainsString('suspen', $this->told($this->producerUser));

        $this->assertReplayMovesNothing($place, $dispute, 8000);
    }

    /** Face suspendue, puis raison à la Face : le Producteur lit un délai dépassé, dans son message comme dans sa liste. */
    public function test_the_producer_never_learns_that_the_face_is_suspended(): void
    {
        $place = $this->visited('paid_prestation');
        $dispute = $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation);
        $this->travelTo('2026-12-29 09:20:01');
        $this->suspendFace($place);
        $this->resolve($dispute, 0, 'favor_face')->assertOk();

        $this->assertStringContainsString('Le passage reste confirmé. Le délai pour envoyer la vidéo est dépassé.', $this->told($this->producerUser));
        $this->assertStringNotContainsStringIgnoringCase('suspen', (string) Notification::query()->where('user_id', $this->producerUser->id)->get()->pluck('data')->toJson());
        $this->assertStringContainsString('Le deal reste suspendu.', $this->told($this->faceUser));
        $list = $this->producerList($place);
        $list->assertJsonPath('data.0.shipment.tunnel_status', 'overdue')->assertJsonPath('data.0.ugc_dispute.disputes.0.outcome', 'favor_face');
        $this->assertStringNotContainsStringIgnoringCase('suspen', (string) $list->getContent());
    }

    /** Candidatures ouvertes jusqu'au 29 décembre : la place close par litige est rouverte, puis ne l'est plus. */
    public function test_a_place_closed_by_a_dispute_says_whether_it_is_open_again(): void
    {
        $place = $this->visited('paid_prestation');
        $this->resolve($this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation), 44000)->assertOk();

        $closed = ['kind' => 'dispute', 'text' => 'Fermée après un litige le 28 décembre', 'reopening' => null];
        $this->producerList($place)
            ->assertJsonPath('data.0.place.closed', [...$closed, 'is_open' => true])
            ->assertJsonPath('data.0.ugc_dispute.disputes.0.place', ['reopened' => true, 'apply_until' => '2026-12-29']);

        $this->travelTo('2026-12-30 10:00:00');
        $this->producerList($place)->assertJsonPath('data.0.place.closed', [...$closed, 'is_open' => false]);
    }

    public function test_a_prestation_not_provided_won_by_the_face_gives_back_the_escrow_and_weact_keeps_its_share(): void
    {
        $place = $this->awaited('paid_prestation');
        $dispute = $this->makeDispute($place, UgcDisputeType::PrestationNotProvided);
        $this->assertSame(36000, $this->option('favor_face')['refund_amount']);

        $this->resolve($dispute, 36000, 'favor_face')->assertOk();

        $this->assertDecided($dispute, refunded: 36000, outcome: 'favor_face');
        $this->assertBalances(producer: 36000, face: 0);
        $this->assertSame([[36000, 'Remboursement suite à un litige UGC']], $this->credits());
        $this->assertSame([36000], $this->refundEvents($dispute));
        $this->assertSame(8000, $this->revenue());
        $this->assertPlaceClosed($place);
        $this->assertProducerReads($place, ['refunded' => 36000, 'already_refunded' => 0, 'kept' => 8000, 'paid' => 44000]);
        $this->assertDatabaseCount('ugc_suspensions', 0);
        $this->assertStringContainsString(
            'La place est close. 36 000 F CFA ont été crédités sur votre portefeuille. WeAct garde 8 000 F CFA sur les 44 000 F CFA payés.',
            $this->told($this->producerUser),
        );

        $this->assertReplayMovesNothing($place, $dispute, 36000, 'favor_face');
    }

    #[DataProvider('closingDecisions')]
    public function test_a_stale_amount_is_refused(UgcDisputeType $type, string $form, string $outcome, int $refund): void
    {
        $place = $type === UgcDisputeType::FalseVisitConfirmation ? $this->visited($form) : $this->awaited($form);
        $dispute = $this->makeDispute($place, $type);
        $before = $this->moneyAndStates($place);

        $this->resolve($dispute, $refund + 1, $outcome)->assertConflict();

        $this->assertSame($before, $this->moneyAndStates($place));
        $this->assertSame('open', $dispute->fresh()->status->value);
    }

    /** @return array<string, array{0: UgcDisputeType, 1: string, 2: string, 3: int}> */
    public static function closingDecisions(): array
    {
        return [
            'fausse confirmation, prestation seule' => [UgcDisputeType::FalseVisitConfirmation, 'prestation_only', 'favor_producer', 0],
            'fausse confirmation, payante' => [UgcDisputeType::FalseVisitConfirmation, 'paid_prestation', 'favor_producer', 44000],
            'non assurée, prestation seule' => [UgcDisputeType::PrestationNotProvided, 'prestation_only', 'favor_face', 0],
            'non assurée, payante' => [UgcDisputeType::PrestationNotProvided, 'paid_prestation', 'favor_face', 36000],
        ];
    }

    // ---------------------------------------------------------------- Commission d'une mission prestation seule

    /** Trois places, une fausse confirmation, deux absences : 3 000 rendus par le contrôle horaire, une seule fois. */
    public function test_the_publication_commission_comes_back_once_when_the_only_visit_was_false(): void
    {
        $place = $this->visited('prestation_only');
        $this->otherPlace($place->mission);
        $this->otherPlace($place->mission);
        $dispute = $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation);

        $this->resolve($dispute, 0)->assertOk();
        $this->assertDecided($dispute, refunded: 0);
        $this->assertSame([], $this->credits());
        $this->assertSame(3000, $this->revenue());
        $this->assertStringContainsString(
            'La place est close. La commission de publication vous sera rendue si aucune Face n\'est venue sur cette mission.',
            $this->told($this->producerUser),
        );
        $this->control();
        $this->assertSame([], $this->credits());

        $this->travelTo(self::AFTER_PERIOD);
        $this->closeAbsences();
        $this->control();
        $this->control();

        $this->assertSame([[3000, "Remboursement sur votre portefeuille WeAct\u{00A0}: aucune Face n'est venue"]], $this->credits());
        $this->assertBalances(producer: 3000, face: 0);
        $this->assertSame(0, $this->revenue());
        $this->assertSame([MissionStatus::Closed, UgcRefundReason::NoFaceCame], [$place->mission->fresh()->status, $place->mission->fresh()->commission_refund_reason]);
        $this->assertSame(1, Notification::query()->where('type', 'ugc_commission_refunded')->count());
    }

    public function test_another_real_visit_keeps_the_publication_commission(): void
    {
        $place = $this->visited('prestation_only');
        $this->otherPlace($place->mission, ['tunnel_status' => UgcTunnelStatus::Completed, 'recu_le' => '2026-12-25 09:00:00'], CandidatureStatus::Completed);
        $this->resolve($this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation), 0)->assertOk();

        $this->travelTo(self::AFTER_PERIOD);
        $this->closeAbsences();
        $this->control();

        $this->assertSame([], $this->credits());
        $this->assertSame(3000, $this->revenue());
    }

    /** Personne n'est venu, mais par la faute du Producteur : WeAct garde les 3 000. */
    public function test_a_prestation_not_provided_won_by_the_face_keeps_the_publication_commission(): void
    {
        $place = $this->awaited('prestation_only');
        $this->otherPlace($place->mission);
        $dispute = $this->makeDispute($place, UgcDisputeType::PrestationNotProvided);

        // Litige ouvert : le contrôle attend.
        $this->travelTo(self::AFTER_PERIOD);
        $this->closeAbsences();
        $this->control();
        $this->assertSame([], $this->credits());

        $this->resolve($dispute, 0, 'favor_face')->assertOk();
        $this->control();
        $this->finishMissions();
        $this->control();

        $this->assertSame([], $this->credits());
        $this->assertDatabaseCount('financial_events', 0);
        $this->assertSame(3000, $this->revenue());
        $this->assertSame(MissionStatus::Closed, $place->mission->fresh()->status);
        $this->assertStringContainsString(
            'La place est close. WeAct garde la commission de publication : la prestation n\'a pas été assurée.',
            $this->told($this->producerUser),
        );
    }

    // ---------------------------------------------------------------- Ce que lit l'admin (maquettes A3 et A4)

    public function test_the_admin_reads_a_false_visit_before_confirming(): void
    {
        $place = $this->visited('paid_prestation', ['tunnel_status' => UgcTunnelStatus::AvisPending]);
        $this->validatedVideo($place);
        $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation);

        $this->assertSame([
            'outcome' => 'favor_producer',
            'title' => 'Le Producteur a raison',
            'action_label' => 'Donner raison au Producteur',
            'closes_deal' => true,
            'refund_amount' => 44000,
            'blocked_reason' => null,
            'summary' => [
                ['closed', null, 'Place close par litige'],
                ['wallet', '44 000 F CFA', 'rendus à Spa Lumière'],
                ['place', null, 'Place rouverte jusqu\'au 29 décembre 2026'],
            ],
            'confirm' => [
                'title' => 'Donner raison à Spa Lumière ?',
                'consequences' => [
                    ['closed', null, 'La place est close. Aïcha Dossou ne compte pas comme une Face venue.'],
                    ['wallet', '44 000 F CFA', 'sont crédités sur le portefeuille de Spa Lumière : tout ce qu\'il a payé pour cette place, part de WeAct comprise.'],
                    ['place', null, 'La place est rouverte aux candidatures jusqu\'au 29 décembre 2026.'],
                    ['person', null, 'Aïcha Dossou n\'est pas suspendue.'],
                ],
                'submit_label' => 'Clore et rendre 44 000 F CFA',
                'warning' => [
                    'title' => 'Cette décision retire une vidéo',
                    'text' => 'La vidéo sur place d\'Aïcha Dossou, validée le 27 décembre, sera retirée à Spa Lumière. Il ne pourra plus la voir ni la télécharger. Vous la verrez toujours.',
                ],
            ],
        ], $this->readable($this->option('favor_producer')));
    }

    public function test_the_admin_reads_a_prestation_not_provided_before_confirming(): void
    {
        $place = $this->awaited('prestation_only');
        $this->otherPlace($place->mission);
        $this->otherPlace($place->mission);
        $this->makeDispute($place, UgcDisputeType::PrestationNotProvided);

        $option = $this->readable($this->option('favor_face'));

        $this->assertSame(0, $option['refund_amount']);
        $this->assertSame([
            ['closed', null, 'Place close par litige'],
            ['fee', null, 'WeAct garde 3 000 F CFA de commission de publication'],
            ['place', null, 'Place rouverte jusqu\'au 29 décembre 2026'],
        ], $option['summary']);
        $this->assertSame([
            ['closed', null, 'La place est close. Aïcha Dossou n\'est pas sanctionnée.'],
            ['fee', null, 'WeAct garde les 3 000 F CFA de commission de publication : la prestation n\'a pas été assurée par Spa Lumière.'],
            ['place', null, 'La place est rouverte aux candidatures jusqu\'au 29 décembre 2026.'],
            ['person', null, 'Les 2 autres places prises de la mission ne changent pas.'],
        ], $option['confirm']['consequences']);
        $this->assertSame('Clore la place', $option['confirm']['submit_label']);
    }

    public function test_the_admin_is_told_what_each_paid_or_free_formula_gives_back(): void
    {
        $this->makeDispute($this->awaited('paid_prestation'), UgcDisputeType::PrestationNotProvided);
        $this->assertSame([
            ['closed', null, 'La place est close. Aïcha Dossou n\'est pas sanctionnée.'],
            ['wallet', '36 000 F CFA', 'sont crédités sur le portefeuille de Spa Lumière.'],
            ['fee', null, 'WeAct garde 8 000 F CFA : 4 000 F CFA de frais et 4 000 F CFA de part de palier.'],
            ['place', null, 'La place est rouverte aux candidatures jusqu\'au 29 décembre 2026.'],
        ], $this->readable($this->option('favor_face'))['confirm']['consequences']);
        UgcDispute::query()->delete();

        $this->makeDispute($this->visited('prestation_only'), UgcDisputeType::FalseVisitConfirmation);
        $option = $this->readable($this->option('favor_producer'));
        $this->assertSame('Commission de publication rendue plus tard, si aucune Face n\'est venue', $option['summary'][1][2]);
        $this->assertSame(
            'Aucun argent n\'est rendu par cette décision. Les 3 000 F CFA de commission de publication seront rendus à Spa Lumière automatiquement, une fois toutes les places closes, si aucune Face n\'est venue.',
            $option['confirm']['consequences'][1][2],
        );
        $this->assertSame('Clore la place', $option['confirm']['submit_label']);
    }

    /** Une autre Face est déjà venue : la commission est gardée, l'écran et l'avis ne la promettent plus. */
    public function test_nobody_is_promised_a_commission_another_visit_already_earned(): void
    {
        $place = $this->visited('prestation_only');
        $this->otherPlace($place->mission, ['tunnel_status' => UgcTunnelStatus::Received, 'recu_le' => '2026-12-25 09:00:00']);
        $dispute = $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation);

        $option = $this->readable($this->option('favor_producer'));
        $this->assertSame(['fee', null, 'WeAct garde 3 000 F CFA de commission de publication'], $option['summary'][1]);
        $this->assertSame(
            'WeAct garde les 3 000 F CFA de commission de publication : un autre passage est déjà confirmé sur cette mission.',
            $option['confirm']['consequences'][1][2],
        );

        $this->resolve($dispute, 0)->assertOk();
        $this->assertStringContainsString('WeAct garde la commission de publication : un autre passage est déjà confirmé sur cette mission.', $this->told($this->producerUser));
    }

    /** Même chose quand une autre prestation n'a pas été assurée : la commission est gardée, pour cette raison-là. */
    public function test_nobody_is_promised_a_commission_kept_by_another_dispute(): void
    {
        $place = $this->visited('prestation_only');
        $other = $this->otherPlace($place->mission);
        $this->resolve($this->makeDispute($other, UgcDisputeType::PrestationNotProvided), 0, 'favor_face')->assertOk();
        $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation);

        $this->assertSame(
            'WeAct garde les 3 000 F CFA de commission de publication : une autre prestation de cette mission n\'a pas été assurée.',
            $this->readable($this->option('favor_producer'))['confirm']['consequences'][1][2],
        );
    }

    /** Le passage de l'autre Face est lui-même contesté : rien n'est encore acquis. */
    public function test_a_contested_visit_does_not_keep_the_commission_yet(): void
    {
        $place = $this->visited('prestation_only');
        $other = $this->otherPlace($place->mission, ['tunnel_status' => UgcTunnelStatus::Received, 'recu_le' => '2026-12-25 09:00:00']);
        $this->makeDispute($other, UgcDisputeType::FalseVisitConfirmation);
        $dispute = $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation);

        $this->resolve($dispute, 0)->assertOk();
        $this->assertStringContainsString('vous sera rendue si aucune Face n\'est venue', $this->told($this->producerUser));
    }

    /** Prestation non assurée, raison au Producteur : la suite ne promet pas non plus une commission gardée. */
    public function test_the_missed_visit_that_follows_does_not_promise_a_kept_commission(): void
    {
        $place = $this->awaited('prestation_only');
        $this->otherPlace($place->mission, ['tunnel_status' => UgcTunnelStatus::Received, 'recu_le' => '2026-12-25 09:00:00']);
        $this->makeDispute($place, UgcDisputeType::PrestationNotProvided);

        $this->assertSame(
            'Sans passage confirmé 48 h après la fin de la période, la place est close et Aïcha Dossou est suspendue 7 jours. WeAct garde la commission de publication : un autre passage est déjà confirmé sur cette mission.',
            $this->readable($this->option('favor_producer'))['confirm']['consequences'][3][2],
        );
    }

    /** Écran admin, notifications et e-mails, avec ou sans nom de prestation : que des mots d'une place prestation. */
    #[DataProvider('allDecisions')]
    public function test_no_product_or_booking_word_appears(UgcDisputeType $type, string $form, string $outcome, bool $afterPeriod): void
    {
        $place = $type === UgcDisputeType::FalseVisitConfirmation
            ? $this->visited($form, ['tunnel_status' => UgcTunnelStatus::UnboxingInReview])
            : $this->awaited($form);
        if ($type === UgcDisputeType::FalseVisitConfirmation) {
            $this->validatedVideo($place);
        }
        $dispute = $this->makeDispute($place, $type);
        $place->mission->update(['nom_produit' => '']);
        if ($afterPeriod) {
            $this->travelTo('2027-01-05 23:00:00');
        }

        $item = $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')->assertOk()->json('data.0');
        $this->resolve($dispute, collect($item['options'])->firstWhere('outcome', $outcome)['refund_amount'], $outcome)->assertOk();

        // Les valeurs lues à l'écran, pas les noms de champs de l'API.
        $read = [$item['type_label'], $item['reason_label'], $item['deal']['kind_label'], $item['deal']['formula_label'], $item['amounts'],
            $item['shipment']['step_label'], array_column($item['videos'], 'kind_label'), array_map(fn (array $option): array => [$option['summary'], $option['confirm']], $item['options'])];
        array_walk_recursive($read, fn (mixed $text) => $this->assertDoesNotMatchRegularExpression(self::FOREIGN_WORDS, (string) $text));

        $notices = Notification::query()->get();
        $this->assertGreaterThanOrEqual(2, $notices->count());
        foreach ($notices as $notice) {
            $this->assertDoesNotMatchRegularExpression(self::FOREIGN_WORDS, str_replace(self::NOTE, '', $notice->data['message']));
        }
        Mail::assertQueued(UgcDisputeMail::class, function (UgcDisputeMail $mail): bool {
            // La note est écrite par l'administrateur.
            $text = html_entity_decode(strip_tags((string) preg_replace('/<style.*?<\/style>/s', '', $mail->render())), ENT_QUOTES);
            $this->assertDoesNotMatchRegularExpression(self::FOREIGN_WORDS, str_replace(self::NOTE, '', $text));

            return true;
        });
    }

    /** @return array<string, array{0: UgcDisputeType, 1: string, 2: string, 3: bool}> */
    public static function allDecisions(): array
    {
        $cases = [];
        foreach (['prestation_only', 'paid_prestation'] as $form) {
            foreach ([UgcDisputeType::FalseVisitConfirmation, UgcDisputeType::PrestationNotProvided] as $type) {
                foreach (['favor_producer', 'favor_face'] as $outcome) {
                    $cases["{$type->value}, {$form}, {$outcome}"] = [$type, $form, $outcome, false];
                }
            }
            $cases["non assurée après la période, {$form}"] = [UgcDisputeType::PrestationNotProvided, $form, 'favor_producer', true];
        }

        return $cases;
    }

    // ---------------------------------------------------------------- Celui qui a signalé perd

    /** Comme en booking : le deal continue, les délais de la Face n'ont jamais été arrêtés. */
    #[DataProvider('prestationPlaceForms')]
    public function test_a_false_visit_won_by_the_face_changes_nothing(string $form): void
    {
        $place = $this->visited($form);
        $dispute = $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation);
        $before = $this->moneyAndStates($place);

        $this->resolve($dispute, 0, 'favor_face')->assertOk();

        $this->assertDecided($dispute, refunded: 0, outcome: 'favor_face');
        $this->assertSame($before, $this->moneyAndStates($place));
        $this->assertStringContainsString('Le passage reste confirmé et le deal continue. Vos délais restent les mêmes.', $this->told($this->faceUser));
        $this->assertStringContainsString('Le passage reste confirmé et le deal continue. Vous pouvez de nouveau valider la vidéo Avis.', $this->told($this->producerUser));
        $this->assertSame('2026-12-29T09:20:00+00:00', $this->facePage($place)['shipment']['unboxing_deadline_at']);
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_a_prestation_not_provided_won_by_the_producer_leaves_the_visit_possible(string $form): void
    {
        $place = $this->awaited($form);
        $dispute = $this->makeDispute($place, UgcDisputeType::PrestationNotProvided);
        $before = $this->moneyAndStates($place);
        $option = $this->readable($this->option('favor_producer'));
        $this->assertSame(['check', null, 'Le deal continue'], $option['summary'][0]);
        $this->assertSame(
            $form === 'paid_prestation'
                ? 'Sans passage confirmé 48 h après la fin de la période, la place est close, Aïcha Dossou est suspendue 7 jours et Spa Lumière est remboursé de tout ce qu\'il a payé pour cette place.'
                : 'Sans passage confirmé 48 h après la fin de la période, la place est close et Aïcha Dossou est suspendue 7 jours. La commission de publication n\'est rendue à Spa Lumière que si aucune Face n\'est venue.',
            $option['confirm']['consequences'][3][2],
        );

        $this->resolve($dispute, 0)->assertOk();

        $this->assertSame($before, $this->moneyAndStates($place));
        $this->assertStringContainsString('Le deal continue : confirmez votre passage au plus tard le 5 janvier 2027, dernier jour de la période de validité.', $this->told($this->faceUser));
        $this->assertStringContainsString('Le deal continue : Aïcha Dossou peut confirmer son passage jusqu\'au 5 janvier 2027.', $this->told($this->producerUser));
    }

    /** Le litige retient la règle d'absence ; tranché pour le Producteur après la période, elle s'applique aussitôt. */
    public function test_the_absence_rule_waits_for_the_decision_then_applies(): void
    {
        $place = $this->awaited('paid_prestation');
        $dispute = $this->makeDispute($place, UgcDisputeType::PrestationNotProvided);

        $this->travelTo(self::AFTER_PERIOD);
        $this->closeAbsences();
        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);
        $this->assertDatabaseCount('ugc_suspensions', 0);
        $this->assertSame(['closed', null, 'La place sera close automatiquement'], $this->readable($this->option('favor_producer'))['summary'][0]);

        $this->resolve($dispute, 0)->assertOk();
        $this->assertStringContainsString(
            'La période de validité est terminée sans passage confirmé : la place sera close et votre accès à l\'UGC suspendu 7 jours.',
            $this->told($this->faceUser),
        );
        $producer = $this->told($this->producerUser);
        $this->assertStringContainsString('la place sera close et vous serez remboursé de tout ce que vous avez payé pour elle.', $producer);
        $this->assertStringNotContainsString('suspen', $producer);
        $this->assertSame([], $this->credits());

        $this->closeAbsences();
        $this->closeAbsences();
        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertSame([44000], array_column($this->credits(), 0));
        $this->assertSame(0, $this->revenue());
        $this->assertSame(UgcSuspensionReason::VisitNotConfirmed, UgcSuspension::query()->sole()->reason);
    }

    // ---------------------------------------------------------------- Vidéo, puis fin de la mission

    public function test_the_validated_video_is_withdrawn_from_the_producer(): void
    {
        $place = $this->visited('paid_prestation', ['tunnel_status' => UgcTunnelStatus::AvisPending]);
        $this->validatedVideo($place);
        $dispute = $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation);

        $this->resolve($dispute, 44000)->assertOk()->assertJsonPath('data.videos.0.kind_label', 'Vidéo sur place');

        $this->assertSame('2026-12-28 10:00:00', $place->deliverables()->sole()->withdrawn_at?->toDateTimeString());
        $this->assertStringContainsString(
            'Le litige sur « Soin visage éclat 60 min » a clos le deal. La vidéo sur place d\'Aïcha Dossou vous est retirée : ne l\'utilisez plus',
            $this->told($this->producerUser, 'ugc_video_withdrawn'),
        );
        $this->assertStringContainsString('Votre vidéo sur place a été retirée à Spa Lumière', $this->told($this->faceUser, 'ugc_video_withdrawn'));
        $this->actingAs($this->producerUser)->getJson('/api/v1/producer/deliverables/library')->assertOk();
    }

    /** Toutes les places ont fini en litige : la mission est clôturée, jamais « terminée ». */
    public function test_a_mission_whose_places_all_ended_in_dispute_is_closed(): void
    {
        $mission = $this->makePrestationMission('paid_prestation', $this->producer);
        foreach (range(1, 3) as $ignored) {
            $place = $this->otherPlace($mission, ['tunnel_status' => UgcTunnelStatus::Received, 'recu_le' => '2026-12-26 09:20:00']);
            $this->resolve($this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation), 44000)->assertOk();
        }
        $this->assertBalances(producer: 132000, face: 0);
        $this->assertSame(0, $this->revenue());

        $this->travelTo('2027-01-02 10:00:00');
        $this->finishMissions();

        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
    }

    #[DataProvider('closingDecisions')]
    public function test_a_mission_closed_by_the_producer_stays_closed(UgcDisputeType $type, string $form, string $outcome, int $refund): void
    {
        $place = $type === UgcDisputeType::FalseVisitConfirmation ? $this->visited($form) : $this->awaited($form);
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/missions/{$place->mission->uuid}/close")->assertOk();
        $dispute = $this->makeDispute($place, $type);

        $this->assertContains(['place', null, 'Place non rouverte'], $this->readable($this->option($outcome))['summary']);
        $this->resolve($dispute, $refund, $outcome)->assertOk();

        $this->assertSame(MissionStatus::Closed, $place->mission->fresh()->status);
        $this->assertNull($dispute->fresh()->place_reopened_until);
        $this->assertStringNotContainsString('rouverte', $this->told($this->producerUser));
    }

    /**
     * Le contrôle de #339 ne lit pas une mission terminée : un litige ne peut donc pas y être tranché. Une place
     * en litige empêche de terminer la mission, à la main comme par la tâche ; et sur une mission terminée, chaque
     * place l'est aussi, donc plus rien ne s'y signale.
     */
    public function test_a_dispute_never_coexists_with_a_completed_mission(): void
    {
        $place = $this->visited('prestation_only');
        $done = $this->otherPlace($place->mission, ['tunnel_status' => UgcTunnelStatus::Completed, 'recu_le' => '2026-12-25 09:00:00'], CandidatureStatus::Completed);
        $dispute = $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation);

        $this->travelTo('2026-12-30 10:00:00');
        $this->finishMissions();
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/missions/{$place->mission->uuid}/complete")->assertStatus(422);
        $this->assertNotSame(MissionStatus::Completed, $place->mission->fresh()->status);

        $this->resolve($dispute, 0)->assertOk();
        $this->finishMissions();
        $this->assertSame(MissionStatus::Completed, $place->mission->fresh()->status);

        // Passage récent, dans les 72 h : seul l'état de la place refuse.
        $done->shipment()->update(['recu_le' => now()->subHour()]);
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$done->uuid}/disputes/false-visit", [
            'reason' => 'face_did_not_come', 'message' => 'Personne ne s\'est présenté.',
        ])->assertUnprocessable()->assertJsonPath('error.blocked_reason', 'deal_ended');
        $this->assertSame([], $this->credits());
        $this->assertSame(3000, $this->revenue());
    }

    /** La liste de l'admin ne coûte rien de plus par place prestation en litige. */
    public function test_the_admin_list_does_not_query_per_place(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $place = $this->visited('prestation_only');
        $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation);
        $count();
        $one = $count();

        foreach (range(1, 2) as $ignored) {
            $this->makeDispute($this->otherPlace($place->mission), UgcDisputeType::PrestationNotProvided);
        }

        $this->assertSame($one, $count());
    }

    // ================================================================
    // Aides
    // ================================================================

    /** @param  array<string, mixed>  $shipment */
    private function visited(string $form, array $shipment = []): Candidature
    {
        return $this->makeVisitedPrestationPlace($form, $this->producer, $this->face, $shipment);
    }

    private function awaited(string $form): Candidature
    {
        return $this->makePrestationPlace($form, $this->producer, $this->face);
    }

    /** @param  array<string, mixed>  $shipment */
    private function otherPlace(Mission $mission, array $shipment = [], CandidatureStatus $status = CandidatureStatus::Confirmed): Candidature
    {
        $face = Face::factory()->create();
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id, 'balance' => 0]);
        $place = $this->addPrestationPlace($mission, $face, $shipment);
        $place->update(['status' => $status]);

        return $place;
    }

    private function validatedVideo(Candidature $place): void
    {
        $place->deliverables()->create([
            'kind' => DeliverableKind::Unboxing,
            'validation_status' => DeliverableValidationStatus::Validated,
            'chrono_started_at' => '2026-12-26 09:20:00',
            'deadline_at' => '2026-12-29 09:20:00',
            'submitted_at' => '2026-12-27 08:00:00',
            'validated_at' => '2026-12-27 15:00:00',
            'video_path' => 'ugc/videos/sur-place.mp4',
            'duree_seconds' => 42,
        ]);
    }

    private function assertPlaceClosed(Candidature $place): void
    {
        $this->assertSame(
            [CandidatureStatus::Cancelled, UgcTunnelStatus::ClosedByDispute],
            [$place->fresh()->status, $place->shipment()->sole()->tunnel_status],
        );
    }

    /**
     * Le bilan de la carte du Producteur, lu par l'API.
     *
     * @param  array<string, int>  $amounts
     */
    private function assertProducerReads(Candidature $place, array $amounts): void
    {
        $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$place->mission->uuid}/candidatures")->assertOk()
            ->assertJsonPath('data.0.ugc_dispute.disputes.0.amounts', $amounts);
    }

    private function assertReplayMovesNothing(Candidature $place, UgcDispute $dispute, int $refund, string $outcome = 'favor_producer'): void
    {
        $before = $this->moneyAndStates($place);
        // Correction vers l'avant seulement : la même décision, ou l'autre, est refusée.
        $this->resolve($dispute, $refund, $outcome)->assertConflict();
        $this->resolve($dispute, 0, $outcome === 'favor_producer' ? 'favor_face' : 'favor_producer')->assertConflict();
        $this->control();
        $this->assertSame($before, $this->moneyAndStates($place));
        $this->assertSame(2, Notification::query()->where('type', 'ugc_dispute_resolved')->count());
    }

    /** @return array<string, mixed> */
    private function facePage(Candidature $place): array
    {
        return $this->actingAs($this->faceUser)->getJson("/api/v1/face/missions/{$place->mission->uuid}")->assertOk()->json('candidature');
    }

    /** @return list<array{0: int, 1: string}> */
    private function credits(): array
    {
        return WalletTransaction::query()->orderBy('id')->get()
            ->map(fn (WalletTransaction $credit): array => [(int) $credit->amount, $credit->description])->all();
    }

    /** @return list<int> Lignes d'audit écrites par ce litige. */
    private function refundEvents(UgcDispute $dispute): array
    {
        return FinancialEvent::query()->where('type', 'refund')->orderBy('id')->get()
            ->filter(fn (FinancialEvent $event): bool => ($event->metadata['ugc_dispute_id'] ?? null) === $dispute->id)
            ->map(fn (FinancialEvent $event): int => (int) $event->amount)->values()->all();
    }

    private function revenue(): int
    {
        return app(PlatformRevenueService::class)->fromMissions();
    }

    private function control(): void
    {
        $this->artisan('ugc:expire-unaccepted-deals')->assertSuccessful();
    }

    private function closeAbsences(): void
    {
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
    }

    private function finishMissions(): void
    {
        $this->artisan('missions:complete-finished-ugc')->assertSuccessful();
    }

    private function producerList(Candidature $place): TestResponse
    {
        return $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$place->mission->uuid}/candidatures")->assertOk();
    }

    private function told(User $user, string $type = 'ugc_dispute_resolved'): string
    {
        return str_replace(["\u{00A0}", "\u{202F}"], ' ', (string) Notification::query()
            ->where('user_id', $user->id)->where('type', $type)->sole()->data['message']);
    }
}
