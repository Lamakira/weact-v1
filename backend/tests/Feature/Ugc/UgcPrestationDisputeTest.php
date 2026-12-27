<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Deliverable;
use App\Models\Face;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\UgcDispute;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Litiges d'un booking prestation (#321) :
 * - fausse confirmation de passage, ouverte par le Producteur sous 72 h après la confirmation ;
 * - prestation non assurée, ouverte par la Face jusqu'à la fin de la période de validité, tant
 *   qu'elle n'a pas confirmé son passage.
 *
 * Période de validité du 24 décembre 2026 au 5 janvier 2027, heure du Bénin (UTC+1) : elle se
 * ferme le 5 janvier 2027 à 23:00:00 UTC. Passage confirmé par défaut le 26 décembre 2026 à 09:20 UTC.
 */
class UgcPrestationDisputeTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const FALSE_VISIT_MESSAGE = 'Aucun rendez-vous à son nom le 26 décembre, et la cabine des photos n’est pas la nôtre.';

    private const NOT_PROVIDED_MESSAGE = 'J’ai proposé trois créneaux depuis le 24 décembre, sans réponse.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-27 10:00:00');
        $this->setUpDisputeParties();
        $this->producer->update(['agency_name' => 'Spa Lumière']);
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

    // ================================================================
    // Fausse confirmation de passage (Producteur)
    // ================================================================

    #[DataProvider('prestationForms')]
    public function test_the_producer_reports_a_false_visit_confirmation(string $form): void
    {
        $deal = $this->makeVisitedPrestation($form);

        $this->falseVisit($deal)
            ->assertCreated()
            ->assertJsonPath('message', 'Votre signalement est envoyé.')
            ->assertJsonPath('data.false_visit.allowed', false)
            ->assertJsonPath('data.false_visit.blocked_reason', 'already_used')
            ->assertJsonPath('data.disputes.0.type', 'false_visit_confirmation')
            ->assertJsonPath('data.disputes.0.type_label', 'Fausse confirmation de passage')
            ->assertJsonPath('data.disputes.0.opened_by', 'producer')
            ->assertJsonPath('data.disputes.0.reason', 'face_did_not_come')
            ->assertJsonPath('data.disputes.0.reason_label', 'La Face n’est pas venue')
            ->assertJsonPath('data.disputes.0.message', self::FALSE_VISIT_MESSAGE)
            ->assertJsonPath('data.disputes.0.status', 'open');

        $dispute = UgcDispute::query()->sole();
        $this->assertSame(UgcDisputeType::FalseVisitConfirmation, $dispute->type);
        $this->assertSame($this->producerUser->id, $dispute->opened_by_user_id);
        // Aucun délai arrêté : seul le produit abîmé le fait.
        $this->assertNull($deal->shipment()->first()->deadlines_paused_at);
        $this->assertSame(UgcTunnelStatus::Received, $deal->shipment()->first()->tunnel_status);
    }

    public function test_the_false_visit_report_is_possible_until_72_hours_after_the_visit(): void
    {
        $deal = $this->makeVisitedPrestation('paid_prestation');
        $this->travelTo('2026-12-29 09:20:00');

        $this->assertFalseVisitRight($deal, allowed: true, blockedReason: null, deadlineAt: '2026-12-29T09:20:00+00:00');
        $this->falseVisit($deal)->assertCreated();
    }

    public function test_after_72_hours_the_false_visit_refusal_says_the_delay_is_over(): void
    {
        $deal = $this->makeVisitedPrestation('paid_prestation');
        $this->travelTo('2026-12-29 09:20:01');

        $this->assertRefused(
            $this->falseVisit($deal),
            'window_expired',
            'Le délai de 72 h pour signaler une fausse confirmation de passage est passé.',
        );
        $this->assertFalseVisitRight($deal, allowed: false, blockedReason: 'window_expired', deadlineAt: '2026-12-29T09:20:00+00:00');
    }

    public function test_a_visit_not_confirmed_yet_cannot_be_reported_false(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');

        $this->assertRefused(
            $this->falseVisit($deal),
            'not_visited_yet',
            'La Face n\'a pas encore confirmé son passage.',
        );
        $this->assertFalseVisitRight($deal, allowed: false, blockedReason: 'not_visited_yet', deadlineAt: null);
    }

    public function test_a_product_cannot_be_reported_as_a_false_visit(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');

        $this->assertRefused(
            $this->falseVisit($deal),
            'not_a_prestation',
            'Ce deal porte sur un produit : il n\'y a pas de passage à signaler.',
        );
        $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonPath('data.ugc_dispute.false_visit', null)
            ->assertJsonPath('data.ugc_dispute.contest.allowed', true);
    }

    public function test_a_second_false_visit_report_is_refused(): void
    {
        $deal = $this->makeVisitedPrestation('prestation_only');
        $this->makeDispute($deal, UgcDisputeType::FalseVisitConfirmation, ['status' => UgcDisputeStatus::Withdrawn, 'withdrawn_at' => now()]);

        $this->assertRefused(
            $this->falseVisit($deal),
            'already_used',
            'Vous avez déjà signalé ce passage. Un seul signalement est possible par deal.',
        );
    }

    public function test_an_open_dispute_blocks_the_false_visit_report(): void
    {
        $deal = $this->makeVisitedPrestation('paid_prestation');
        $this->makeDispute($deal, UgcDisputeType::PrestationNotProvided);

        $this->assertRefused(
            $this->falseVisit($deal),
            'ugc_dispute_already_open',
            'Un litige est déjà ouvert sur ce deal. Vous pourrez en ouvrir un autre une fois qu\'il sera tranché ou retiré.',
        );
    }

    /** Ouvert après l'échéance (29 décembre à 09:20 UTC), l'autre litige ne la prolonge pas. */
    public function test_an_expired_window_is_not_blamed_on_an_open_dispute(): void
    {
        $deal = $this->makeVisitedPrestation('paid_prestation');
        $this->makeDispute($deal, UgcDisputeType::PrestationNotProvided, ['opened_at' => '2026-12-29 10:00:00']);
        $this->travelTo('2026-12-30 10:00:00');

        $this->assertRefused($this->falseVisit($deal), 'window_expired');
    }

    public function test_an_ended_deal_cannot_be_reported(): void
    {
        $deal = $this->makeVisitedPrestation('paid_prestation');
        $deal->update(['status' => BookingStatus::Completed]);

        $this->assertRefused(
            $this->falseVisit($deal),
            'deal_ended',
            'Ce deal est terminé : son passage ne peut plus être signalé.',
        );
    }

    public function test_only_the_producer_of_the_deal_reports_a_false_visit(): void
    {
        $deal = $this->makeVisitedPrestation('paid_prestation');
        $otherProducer = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => Producer::factory()->create()->id,
        ]);

        $this->falseVisit($deal, as: $otherProducer)->assertForbidden();
        $this->falseVisit($deal, as: $this->faceUser)->assertForbidden();
        $this->assertDatabaseCount('ugc_disputes', 0);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidFalseVisitReasons(): array
    {
        return [
            'absent' => [null],
            'motif d\'une réception contestée' => ['photos_do_not_show_product'],
            'motif de la Face' => ['producer_unreachable'],
            'inconnu' => ['broken'],
        ];
    }

    #[DataProvider('invalidFalseVisitReasons')]
    public function test_the_false_visit_reason_must_be_one_of_its_three_reasons(mixed $reason): void
    {
        $this->falseVisit($this->makeVisitedPrestation('paid_prestation'), reason: $reason)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason' => 'Choisissez un motif dans la liste.']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function falseVisitReasons(): array
    {
        return [
            'pas venue' => ['face_did_not_come', 'La Face n’est pas venue'],
            'photos d\'ailleurs' => ['photos_not_from_us', 'Ces photos ne viennent pas de chez nous'],
            'autre' => ['other', 'Autre'],
        ];
    }

    #[DataProvider('falseVisitReasons')]
    public function test_each_false_visit_reason_is_accepted(string $reason, string $label): void
    {
        $this->falseVisit($this->makeVisitedPrestation('paid_prestation'), reason: $reason)
            ->assertCreated()
            ->assertJsonPath('data.disputes.0.reason_label', $label);
    }

    /** À domicile, la Face ne va pas chez le Producteur : le motif dit ce qui s'est passé. */
    #[DataProvider('atHomeReasons')]
    public function test_at_home_the_reasons_do_not_say_who_had_to_come(string $kind, string $reason, string $label): void
    {
        $deal = $kind === 'false_visit' ? $this->makeVisitedPrestation('paid_prestation') : $this->makePrestationDeal('paid_prestation');
        $deal->update(['prestation_location' => 'at_face_home', 'prestation_address' => null]);

        $response = $kind === 'false_visit' ? $this->falseVisit($deal, reason: $reason) : $this->notProvided($deal, reason: $reason);

        $response->assertCreated()->assertJsonPath('data.disputes.0.reason_label', $label);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function atHomeReasons(): array
    {
        return [
            'passage qui n\'a pas eu lieu' => ['false_visit', 'face_did_not_come', 'Le passage n’a pas eu lieu'],
            'photos d\'ailleurs' => ['false_visit', 'photos_not_from_us', 'Ces photos ne viennent pas de notre prestation'],
            'Producteur absent' => ['not_provided', 'producer_could_not_receive', 'Le Producteur n’est pas venu'],
            'Producteur injoignable' => ['not_provided', 'producer_unreachable', 'Le Producteur ne répond plus pour fixer un créneau'],
        ];
    }

    public function test_the_false_visit_message_is_required(): void
    {
        $this->falseVisit($this->makeVisitedPrestation('paid_prestation'), message: '  ')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['message' => 'Écrivez un message pour l\'administrateur.']);
    }

    public function test_the_face_reads_the_false_visit_reason_but_not_the_message(): void
    {
        $deal = $this->makeVisitedPrestation('paid_prestation');
        $this->falseVisit($deal)->assertCreated();

        $response = $this->actingAs($this->faceUser)->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonPath('data.ugc_dispute.false_visit', null)
            ->assertJsonPath('data.ugc_dispute.disputes.0.type', 'false_visit_confirmation')
            ->assertJsonPath('data.ugc_dispute.disputes.0.reason_label', 'La Face n’est pas venue')
            ->assertJsonMissingPath('data.ugc_dispute.disputes.0.message');
        $this->assertStringNotContainsString('cabine des photos', (string) $response->getContent());

        $notice = Notification::query()->where('user_id', $this->faceUser->id)->where('type', 'ugc_dispute_opened')->sole();
        $text = str_replace("\u{00A0}", ' ', json_encode($notice->data, JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertStringContainsString('Spa Lumière conteste votre passage pour « Soin visage éclat 60 min ».', $text);
        $this->assertStringContainsString('La Face n’est pas venue', $text);
        $this->assertStringNotContainsString('cabine des photos', $text);
    }

    public function test_the_producer_withdraws_the_false_visit_report(): void
    {
        $deal = $this->makeVisitedPrestation('paid_prestation');
        $this->falseVisit($deal)->assertCreated();
        $dispute = UgcDispute::query()->sole();

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw")
            ->assertOk()
            ->assertJsonPath('message', 'Votre signalement est retiré.')
            ->assertJsonPath('data.disputes.0.status', 'withdrawn');

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw")
            ->assertConflict()
            ->assertJsonPath('error.message', 'Vous avez déjà retiré ce signalement.');

        $notice = Notification::query()->where('user_id', $this->faceUser->id)->where('type', 'ugc_dispute_withdrawn')->sole();
        $this->assertStringContainsString(
            'Spa Lumière a retiré son signalement sur « Soin visage éclat 60 min ». Le litige est fermé et votre passage reste confirmé.',
            str_replace("\u{00A0}", ' ', (string) $notice->data['message']),
        );
    }

    /**
     * Valider l'avis verse le séquestre et termine le deal : le Producteur ne le peut pas pendant
     * son signalement, sinon l'admin ne pourrait plus lui rendre cet argent.
     */
    public function test_the_avis_cannot_be_validated_while_the_false_visit_is_reported(): void
    {
        $deal = $this->makeVisitedPrestation('paid_prestation', ['tunnel_status' => UgcTunnelStatus::AvisInReview]);
        $this->makeVideo($deal, DeliverableKind::Unboxing, DeliverableValidationStatus::Validated);
        $avis = $this->makeVideo($deal, DeliverableKind::Avis);
        $this->makeDispute($deal, UgcDisputeType::FalseVisitConfirmation);

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/deliverables/{$avis->uuid}/validate")
            ->assertUnprocessable()
            ->assertJsonPath('error.blocked_reason', 'false_visit_confirmation')
            ->assertJsonPath(
                'error.message',
                "Validation en attente du litige. Valider cette vidéo verserait 36\u{202F}000\u{00A0}F\u{00A0}CFA à Aïcha. Attendez la décision de l'administrateur, ou retirez votre signalement.",
            );

        $this->assertSame(DeliverableValidationStatus::InReview, $avis->fresh()->validation_status);
        $this->assertSame('locked', $deal->escrowTransaction()->first()->status);
        $this->assertSame(0, (int) $this->faceUser->fresh()->balance);
    }

    // ================================================================
    // Prestation non assurée (Face)
    // ================================================================

    #[DataProvider('prestationForms')]
    public function test_the_face_reports_a_prestation_not_provided(string $form): void
    {
        $deal = $this->makePrestationDeal($form);

        $this->notProvided($deal)
            ->assertCreated()
            ->assertJsonPath('message', 'Votre signalement est envoyé.')
            ->assertJsonPath('data.not_provided.allowed', false)
            ->assertJsonPath('data.not_provided.blocked_reason', 'already_used')
            ->assertJsonPath('data.disputes.0.type', 'prestation_not_provided')
            ->assertJsonPath('data.disputes.0.type_label', 'Prestation non assurée')
            ->assertJsonPath('data.disputes.0.opened_by', 'face')
            ->assertJsonPath('data.disputes.0.reason', 'producer_unreachable')
            ->assertJsonPath('data.disputes.0.reason_label', 'Le Producteur ne répond plus pour fixer un créneau')
            ->assertJsonPath('data.disputes.0.message', self::NOT_PROVIDED_MESSAGE)
            ->assertJsonPath('data.disputes.0.status', 'open');

        $dispute = UgcDispute::query()->sole();
        $this->assertSame(UgcDisputeType::PrestationNotProvided, $dispute->type);
        $this->assertSame($this->faceUser->id, $dispute->opened_by_user_id);
        $shipment = $deal->shipment()->first();
        $this->assertSame(UgcTunnelStatus::AwaitingVisit, $shipment->tunnel_status);
        $this->assertNull($shipment->recu_le);
        $this->assertNull($shipment->deadlines_paused_at);
    }

    public function test_the_face_can_report_before_the_period_starts(): void
    {
        $this->travelTo('2026-12-22 10:00:00');
        $deal = $this->makePrestationDeal('prestation_only');

        $this->notProvided($deal)->assertCreated();
    }

    /** 48 h après la période, finie le 5 janvier à minuit au Bénin : le 7 janvier, 23:59:59 au Bénin = 22:59:59 UTC. */
    public function test_the_face_can_report_until_48_hours_after_the_period(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $this->travelTo('2027-01-07 22:59:59');

        $this->assertNotProvidedRight($deal, allowed: true, blockedReason: null);
        $this->notProvided($deal)->assertCreated();
    }

    /** Le 8 janvier à 00:00 au Bénin = 7 janvier à 23:00 UTC : l'instant de la clôture automatique. */
    public function test_48_hours_after_the_period_the_refusal_says_until_when_it_was_possible(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $this->travelTo('2027-01-07 23:00:00');

        $this->assertRefused(
            $this->notProvided($deal),
            'window_expired',
            'Le délai pour signaler cette prestation est passé : il s\'arrêtait 48 h après la fin de la période de validité, terminée le 5 janvier 2027.',
        );
        $this->assertNotProvidedRight($deal, allowed: false, blockedReason: 'window_expired');
    }

    public function test_once_the_visit_is_confirmed_the_refusal_says_so(): void
    {
        $deal = $this->makeVisitedPrestation('paid_prestation');

        $this->assertRefused(
            $this->notProvided($deal),
            'visit_confirmed',
            'Vous avez confirmé votre passage : la prestation ne peut plus être signalée comme non assurée.',
        );
        $this->assertNotProvidedRight($deal, allowed: false, blockedReason: 'visit_confirmed');
    }

    public function test_the_visit_cannot_be_confirmed_while_the_prestation_is_reported_not_provided(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $this->notProvided($deal)->assertCreated();

        $response = $this->actingAs($this->faceUser)->post(
            "/api/v1/face/shipments/{$deal->shipment()->firstOrFail()->uuid}/confirm-visit",
            ['visit_photos' => [UploadedFile::fake()->image('cabine.jpg', 800, 600)], 'value_answer' => 'yes'],
            ['Accept' => 'application/json'],
        );

        $this->assertRefused($response, 'ugc_dispute_already_open');
        $this->assertNull($deal->shipment()->firstOrFail()->recu_le);
    }

    /** Pas de produit : ni contestation de réception, ni produit non reçu, ni produit abîmé. */
    public function test_the_product_disputes_are_refused_on_a_visited_prestation(): void
    {
        $deal = $this->makeVisitedPrestation('paid_prestation');

        $this->actingAs($this->faceUser)->getJson("/api/v1/bookings/{$deal->uuid}")->assertOk()
            ->assertJsonPath('data.ugc_dispute.damage.allowed', false)
            ->assertJsonPath('data.ugc_dispute.damage.blocked_reason', 'no_product')
            ->assertJsonPath('data.ugc_dispute.report.allowed', false);
        $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$deal->uuid}")->assertOk()
            ->assertJsonPath('data.ugc_dispute.contest.allowed', false)
            ->assertJsonPath('data.ugc_dispute.contest.blocked_reason', 'no_product');

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/bookings/{$deal->uuid}/disputes", [
            'reason' => 'different_product', 'message' => 'Rien.',
        ])->assertUnprocessable();
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/bookings/{$deal->uuid}/disputes", [
            'message' => 'Rien reçu.',
        ])->assertUnprocessable();
        $this->assertSame(0, UgcDispute::query()->count());
    }

    public function test_a_product_cannot_be_reported_as_a_prestation_not_provided(): void
    {
        $deal = $this->makeShippedDeal('paid_booking');

        $this->assertRefused(
            $this->notProvided($deal),
            'not_a_prestation',
            'Ce deal porte sur un produit : il n\'y a pas de prestation à signaler.',
        );
        $this->actingAs($this->faceUser)->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonPath('data.ugc_dispute.not_provided', null);
    }

    public function test_a_second_not_provided_report_is_refused(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $this->makeDispute($deal, UgcDisputeType::PrestationNotProvided, ['status' => UgcDisputeStatus::Withdrawn, 'withdrawn_at' => now()]);

        $this->assertRefused(
            $this->notProvided($deal),
            'already_used',
            'Vous avez déjà signalé cette prestation. Un seul signalement est possible par deal.',
        );
    }

    public function test_an_open_dispute_blocks_the_not_provided_report(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $this->makeDispute($deal, UgcDisputeType::FalseVisitConfirmation);

        $this->assertRefused($this->notProvided($deal), 'ugc_dispute_already_open', 'Un litige est déjà ouvert sur ce deal. Vous pourrez en ouvrir un autre une fois qu\'il sera tranché ou retiré.');
    }

    public function test_an_ended_deal_cannot_be_reported_not_provided(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $deal->update(['status' => BookingStatus::CancelledByFace]);

        $this->assertRefused(
            $this->notProvided($deal),
            'deal_ended',
            'Ce deal est terminé : sa prestation ne peut plus être signalée.',
        );
    }

    public function test_only_the_face_of_the_deal_reports_a_prestation_not_provided(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $otherFace = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => Face::factory()->create()->id,
        ]);

        $this->notProvided($deal, as: $otherFace)->assertForbidden();
        $this->notProvided($deal, as: $this->producerUser)->assertForbidden();
        $this->assertDatabaseCount('ugc_disputes', 0);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function notProvidedReasons(): array
    {
        return [
            'pas pu recevoir' => ['producer_could_not_receive', 'Le Producteur n’a pas pu me recevoir'],
            'ne répond plus' => ['producer_unreachable', 'Le Producteur ne répond plus pour fixer un créneau'],
            'fermé' => ['place_closed', 'L’établissement était fermé'],
            'autre' => ['other', 'Autre'],
        ];
    }

    #[DataProvider('notProvidedReasons')]
    public function test_each_not_provided_reason_is_accepted(string $reason, string $label): void
    {
        $this->notProvided($this->makePrestationDeal('paid_prestation'), reason: $reason)
            ->assertCreated()
            ->assertJsonPath('data.disputes.0.reason_label', $label);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidNotProvidedReasons(): array
    {
        return [
            'absent' => [null],
            'motif du Producteur' => ['face_did_not_come'],
            'motif d\'un produit abîmé' => ['damaged_product'],
        ];
    }

    #[DataProvider('invalidNotProvidedReasons')]
    public function test_the_not_provided_reason_must_be_one_of_its_four_reasons(mixed $reason): void
    {
        $this->notProvided($this->makePrestationDeal('paid_prestation'), reason: $reason)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason' => 'Choisissez un motif dans la liste.']);
    }

    public function test_the_not_provided_message_is_required(): void
    {
        $this->notProvided($this->makePrestationDeal('paid_prestation'), message: '')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['message' => 'Écrivez un message pour l\'administrateur.']);
    }

    public function test_the_producer_reads_the_not_provided_reason_but_not_the_message(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $this->notProvided($deal)->assertCreated();

        $response = $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonPath('data.ugc_dispute.not_provided', null)
            ->assertJsonPath('data.ugc_dispute.false_visit.blocked_reason', 'not_visited_yet')
            ->assertJsonPath('data.ugc_dispute.disputes.0.reason_label', 'Le Producteur ne répond plus pour fixer un créneau')
            ->assertJsonMissingPath('data.ugc_dispute.disputes.0.message');
        $this->assertStringNotContainsString('trois créneaux', (string) $response->getContent());

        $notice = Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'ugc_dispute_opened')->sole();
        $text = str_replace("\u{00A0}", ' ', json_encode($notice->data, JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertStringContainsString('Aïcha Dossou signale une prestation non assurée pour « Soin visage éclat 60 min ».', $text);
        $this->assertStringContainsString('Le Producteur ne répond plus pour fixer un créneau', $text);
        $this->assertStringNotContainsString('trois créneaux', $text);
    }

    public function test_the_face_withdraws_her_not_provided_report(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $this->notProvided($deal)->assertCreated();
        $dispute = UgcDispute::query()->sole();

        $this->actingAs($this->faceUser)->postJson("/api/v1/face/disputes/{$dispute->uuid}/withdraw")
            ->assertOk()
            ->assertJsonPath('message', 'Votre signalement est retiré.')
            ->assertJsonPath('data.disputes.0.status', 'withdrawn');

        $notice = Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'ugc_dispute_withdrawn')->sole();
        $this->assertStringContainsString(
            'Aïcha Dossou a retiré son signalement sur « Soin visage éclat 60 min ». Le litige est fermé et le deal continue.',
            str_replace("\u{00A0}", ' ', (string) $notice->data['message']),
        );
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw")->assertForbidden();
    }

    // ================================================================
    // Aides
    // ================================================================

    private function falseVisit(
        Booking $deal,
        mixed $reason = 'face_did_not_come',
        mixed $message = self::FALSE_VISIT_MESSAGE,
        ?User $as = null,
    ): TestResponse {
        return $this->actingAs($as ?? $this->producerUser)->postJson(
            "/api/v1/producer/bookings/{$deal->uuid}/disputes/false-visit",
            array_filter(['reason' => $reason, 'message' => $message], fn (mixed $value): bool => $value !== null),
        );
    }

    private function notProvided(
        Booking $deal,
        mixed $reason = 'producer_unreachable',
        mixed $message = self::NOT_PROVIDED_MESSAGE,
        ?User $as = null,
    ): TestResponse {
        return $this->actingAs($as ?? $this->faceUser)->postJson(
            "/api/v1/face/bookings/{$deal->uuid}/disputes/not-provided",
            array_filter(['reason' => $reason, 'message' => $message], fn (mixed $value): bool => $value !== null),
        );
    }

    private function assertRefused(TestResponse $response, string $reason, ?string $message = null): void
    {
        $response->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.blocked_reason', $reason);

        if ($message !== null) {
            $this->assertSame($message, str_replace("\u{00A0}", ' ', $response->json('error.message')));
        }
    }

    private function assertFalseVisitRight(Booking $deal, bool $allowed, ?string $blockedReason, ?string $deadlineAt): void
    {
        foreach (["/api/v1/bookings/{$deal->uuid}" => 'data', '/api/v1/bookings' => 'data.0'] as $url => $path) {
            $this->actingAs($this->producerUser)->getJson($url)->assertOk()->assertJsonPath("{$path}.ugc_dispute.false_visit", [
                'allowed' => $allowed,
                'deadline_at' => $deadlineAt,
                'blocked_reason' => $blockedReason,
            ]);
        }
    }

    /** Fin de la période : le 5 janvier 2027 à 23:59:59 au Bénin. */
    private function assertNotProvidedRight(Booking $deal, bool $allowed, ?string $blockedReason): void
    {
        foreach (["/api/v1/bookings/{$deal->uuid}" => 'data', '/api/v1/bookings' => 'data.0'] as $url => $path) {
            $this->actingAs($this->faceUser)->getJson($url)->assertOk()->assertJsonPath("{$path}.ugc_dispute.not_provided", [
                'allowed' => $allowed,
                'deadline_at' => '2027-01-07T23:00:00+00:00',
                'blocked_reason' => $blockedReason,
            ]);
        }
    }

    private function makeVideo(
        Booking $deal,
        DeliverableKind $kind,
        DeliverableValidationStatus $status = DeliverableValidationStatus::InReview,
    ): Deliverable {
        return $deal->deliverables()->create([
            'kind' => $kind,
            'validation_status' => $status,
            'chrono_started_at' => now()->subHours(20),
            'deadline_at' => now()->addDays(6),
            'submitted_at' => now()->subHours(6),
            'validated_at' => $status === DeliverableValidationStatus::Validated ? now()->subHours(5) : null,
            'video_path' => "ugc/deliverables/{$kind->value}/{$deal->uuid}.mp4",
            'duree_seconds' => 42,
        ]);
    }
}
