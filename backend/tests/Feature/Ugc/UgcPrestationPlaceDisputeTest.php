<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\UgcDisputeReason;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcSuspensionReason;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\UgcDispute;
use App\Models\UgcSuspension;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Litiges d'une place de mission prestation (#340), mêmes règles qu'un booking prestation (#321) :
 * - fausse confirmation de passage, par le Producteur sous 72 h après le passage ;
 * - prestation non assurée, par la Face jusqu'à 48 h après la période, tant qu'elle n'est pas venue.
 *
 * Période du 24 décembre 2026 au 5 janvier 2027 au Bénin (UTC+1) : elle finit le 5 janvier à 23:00 UTC, le
 * signalement de la Face s'arrête le 7 janvier à 23:00 UTC. Passage le 26 décembre à 09:20 UTC.
 */
class UgcPrestationPlaceDisputeTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const FALSE_VISIT_MESSAGE = 'Aucun rendez-vous à son nom le 26 décembre.';

    private const NOT_PROVIDED_MESSAGE = 'J’ai proposé trois créneaux, sans réponse.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-27 10:00:00');
        $this->setUpDisputeParties();
        $this->producer->update(['agency_name' => 'Spa Lumière']);
    }

    // ---------------------------------------------------------------- Fausse confirmation (Producteur)

    #[DataProvider('prestationPlaceForms')]
    public function test_the_producer_reports_a_false_visit(string $form): void
    {
        $place = $this->visited($form);

        $this->falseVisit($place)
            ->assertCreated()
            ->assertJsonPath('message', 'Votre signalement est envoyé.')
            ->assertJsonPath('data.false_visit.blocked_reason', 'already_used')
            ->assertJsonPath('data.not_provided', null)
            ->assertJsonPath('data.disputes.0.type', 'false_visit_confirmation')
            ->assertJsonPath('data.disputes.0.reason', 'face_did_not_come')
            ->assertJsonPath('data.disputes.0.message', self::FALSE_VISIT_MESSAGE)
            ->assertJsonPath('data.disputes.0.status', 'open');

        $dispute = UgcDispute::query()->sole();
        $this->assertSame([UgcDisputeType::FalseVisitConfirmation, $this->producerUser->id], [$dispute->type, $dispute->opened_by_user_id]);
        // Comme en booking : la Face peut continuer à livrer, ses délais ne s'arrêtent pas.
        $this->assertNull($place->shipment()->sole()->deadlines_paused_at);

        $message = $this->message('ugc_dispute_opened', $this->faceUser);
        $this->assertStringContainsString(
            'Spa Lumière conteste votre passage pour « Soin visage éclat 60 min ». Un administrateur compare vos photos et va trancher. Vos délais continuent : envoyez votre vidéo à temps.',
            $message,
        );
        $this->assertStringNotContainsString(self::FALSE_VISIT_MESSAGE, $message);
    }

    public function test_the_false_visit_report_stops_72_hours_after_the_visit(): void
    {
        $place = $this->visited('paid_prestation');

        $this->travelTo('2026-12-29 09:20:00');
        $this->assertRight($place, 'false_visit', true, null, '2026-12-29T09:20:00+00:00');

        $this->travelTo('2026-12-29 09:20:01');
        $this->assertRight($place, 'false_visit', false, 'window_expired', '2026-12-29T09:20:00+00:00');
        $this->assertRefused($this->falseVisit($place), 'window_expired', 'Le délai de 72 h pour signaler une fausse confirmation de passage est passé.');

        $this->travelTo('2026-12-29 09:20:00');
        $this->falseVisit($place)->assertCreated();
    }

    public function test_a_visit_not_confirmed_yet_cannot_be_reported_false(): void
    {
        $this->assertRefused($this->falseVisit($this->awaited('paid_prestation')), 'not_visited_yet', 'La Face n\'a pas encore confirmé son passage.');
    }

    /**
     * Un signalement antérieur de la Face a tenu le deal 10 h après le passage : le délai du Producteur
     * finit 10 h plus tard. Par les routes, il se ferme avant le passage : le calcul reste celui du booking.
     */
    public function test_another_dispute_extends_the_72_hours_by_its_duration(): void
    {
        $place = $this->visited('paid_prestation');
        $this->makeDispute($place, UgcDisputeType::PrestationNotProvided, [
            'opened_at' => '2026-12-25 08:00:00',
            'status' => UgcDisputeStatus::Withdrawn,
            'withdrawn_at' => '2026-12-26 19:20:00',
        ]);

        $this->assertRight($place, 'false_visit', true, null, '2026-12-29T19:20:00+00:00');
    }

    // ---------------------------------------------------------------- Prestation non assurée (Face)

    #[DataProvider('prestationPlaceForms')]
    public function test_the_face_reports_a_prestation_not_provided(string $form): void
    {
        $place = $this->awaited($form);

        $this->notProvided($place)
            ->assertCreated()
            ->assertJsonPath('message', 'Votre signalement est envoyé.')
            ->assertJsonPath('data.not_provided.blocked_reason', 'already_used')
            ->assertJsonPath('data.false_visit', null)
            ->assertJsonPath('data.disputes.0.type', 'prestation_not_provided')
            ->assertJsonPath('data.disputes.0.reason', 'producer_unreachable')
            ->assertJsonPath('data.disputes.0.withdrawal_closes_booking', false);

        $message = $this->message('ugc_dispute_opened', $this->producerUser);
        $this->assertStringContainsString(
            'Aïcha Dossou signale une prestation non assurée pour « Soin visage éclat 60 min ». Un administrateur vérifie avec vous deux, puis tranche.',
            $message,
        );
        $this->assertStringNotContainsString(self::NOT_PROVIDED_MESSAGE, $message);
    }

    public function test_the_not_provided_report_stops_48_hours_after_the_period(): void
    {
        $place = $this->awaited('prestation_only');

        $this->travelTo('2027-01-07 23:00:00');
        $this->assertRight($place, 'not_provided', false, 'window_expired', '2027-01-07T23:00:00+00:00');
        $this->assertRefused(
            $this->notProvided($place),
            'window_expired',
            'Le délai pour signaler cette prestation est passé : il s\'arrêtait 48 h après la fin de la période de validité, terminée le 5 janvier 2027.',
        );

        $this->travelTo('2027-01-07 22:59:59');
        $this->assertRight($place, 'not_provided', true, null, '2027-01-07T23:00:00+00:00');
        $this->notProvided($place)->assertCreated();
    }

    public function test_a_face_who_came_cannot_report_a_prestation_not_provided(): void
    {
        $this->assertRefused(
            $this->notProvided($this->visited('paid_prestation')),
            'visit_confirmed',
            'Vous avez confirmé votre passage : la prestation ne peut plus être signalée comme non assurée.',
        );
    }

    /** Retenue mais pas encore confirmée : rien n'est convenu, il n'y a rien à signaler. */
    public function test_a_place_not_confirmed_or_closed_has_nothing_to_report(): void
    {
        $place = $this->awaited('prestation_only');

        foreach ([CandidatureStatus::Accepted, CandidatureStatus::Cancelled, CandidatureStatus::Completed] as $status) {
            $place->update(['status' => $status]);
            $this->assertRefused($this->notProvided($place), 'deal_ended', 'Ce deal est terminé : sa prestation ne peut plus être signalée.');
        }
        $this->assertDatabaseCount('ugc_disputes', 0);
    }

    // ---------------------------------------------------------------- Un seul à la fois, une seule fois

    public function test_a_report_is_sent_only_once_per_place(): void
    {
        $place = $this->visited('paid_prestation');
        $this->falseVisit($place)->assertCreated();
        $this->assertRefused($this->falseVisit($place), 'already_used', 'Vous avez déjà signalé ce passage. Un seul signalement est possible par deal.');

        $other = $this->addPrestationPlace($place->mission, Face::factory()->create(), ['tunnel_status' => UgcTunnelStatus::Received, 'recu_le' => '2026-12-26 09:20:00']);
        $this->falseVisit($other)->assertCreated();
        $this->assertSame(2, UgcDispute::query()->open()->count());
    }

    public function test_only_one_dispute_is_open_at_a_time_on_a_place(): void
    {
        $visited = $this->visited('paid_prestation');
        $this->makeDispute($visited, UgcDisputeType::PrestationNotProvided);

        $this->assertRefused(
            $this->falseVisit($visited),
            'ugc_dispute_already_open',
            'Un litige est déjà ouvert sur ce deal. Vous pourrez en ouvrir un autre une fois qu\'il sera tranché ou retiré.',
        );
    }

    /** Aucun motif « produit », dans les deux états de la place. */
    #[DataProvider('prestationPlaceForms')]
    public function test_product_disputes_are_refused_on_a_place(string $form): void
    {
        foreach ([$this->awaited($form), $this->visited($form)] as $place) {
            $responses = [
                $this->reportDamagedProduct($place),
                $this->reportNotReceived($place, 'Je n’ai rien reçu.'),
                $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/disputes", [
                    'reason' => 'photos_do_not_show_product',
                    'message' => 'Les photos ne montrent pas la cabine.',
                ]),
            ];
            foreach ($responses as $response) {
                $response->assertUnprocessable()->assertJsonPath('error.blocked_reason', 'no_product');
                $this->assertDoesNotMatchRegularExpression('/colis|unboxing|expédi|booking/iu', (string) $response->json('error.message'));
            }
        }
        $this->assertDatabaseCount('ugc_disputes', 0);
    }

    public function test_prestation_disputes_are_refused_on_a_product_place(): void
    {
        $place = $this->makeReceivedDeal('paid_mission');
        assert($place instanceof Candidature);

        $this->assertRefused($this->falseVisit($place), 'not_a_prestation', 'Ce deal porte sur un produit : il n\'y a pas de passage à signaler.');
        $this->assertRefused($this->notProvided($place), 'not_a_prestation', 'Ce deal porte sur un produit : il n\'y a pas de prestation à signaler.');
    }

    // ---------------------------------------------------------------- Droits et champs

    public function test_only_the_two_parties_of_the_place_report(): void
    {
        $visited = $this->visited('paid_prestation');
        $awaited = $this->addPrestationPlace($visited->mission, Face::factory()->create());
        $strangerFace = User::factory()->create(['userable_type' => Face::class, 'userable_id' => $awaited->face_id]);
        $strangerProducer = User::factory()->create(['userable_type' => Producer::class, 'userable_id' => Producer::factory()->create()->id]);

        $this->falseVisit($visited, as: $strangerProducer)->assertForbidden();
        $this->falseVisit($visited, as: $this->faceUser)->assertForbidden();
        $this->notProvided($awaited, as: $this->faceUser)->assertForbidden();
        $this->notProvided($awaited, as: $this->producerUser)->assertForbidden();
        $this->assertDatabaseCount('ugc_disputes', 0);

        $this->notProvided($awaited, as: $strangerFace)->assertCreated();
    }

    public function test_a_reason_and_a_message_are_required(): void
    {
        $this->falseVisit($this->visited('paid_prestation'), reason: 'damaged_product', message: null)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason', 'message']);
        $this->notProvided($this->awaited('paid_prestation'), reason: 'face_did_not_come', message: null)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason', 'message']);
    }

    // ---------------------------------------------------------------- Retrait

    public function test_the_producer_withdraws_and_the_visit_stays_confirmed(): void
    {
        $place = $this->visited('paid_prestation');
        $dispute = $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation);

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw")
            ->assertOk()
            ->assertJsonPath('message', 'Votre signalement est retiré.')
            ->assertJsonPath('data.disputes.0.status', 'withdrawn')
            ->assertJsonPath('data.false_visit.blocked_reason', 'already_used');

        $this->assertStringContainsString(
            'Spa Lumière a retiré son signalement sur « Soin visage éclat 60 min ». Le litige est fermé et votre passage reste confirmé. Vos délais restent les mêmes.',
            $this->message('ugc_dispute_withdrawn', $this->faceUser),
        );
    }

    public function test_the_face_withdraws_during_the_period_and_the_deal_continues(): void
    {
        $dispute = $this->makeDispute($this->awaited('paid_prestation'), UgcDisputeType::PrestationNotProvided);

        $this->actingAs($this->faceUser)->postJson("/api/v1/face/disputes/{$dispute->uuid}/withdraw")
            ->assertOk()
            ->assertJsonPath('data.disputes.0.status', 'withdrawn');

        $this->assertStringContainsString('Le litige est fermé et le deal continue.', $this->message('ugc_dispute_withdrawn', $this->producerUser));
    }

    /** Période finie : l'écran annonce que retirer laisse la place se clore, et le Producteur lit ce qu'il récupère. */
    #[DataProvider('withdrawnAfterPeriod')]
    public function test_a_withdrawal_after_the_period_lets_the_place_close(string $form, string $told): void
    {
        $place = $this->awaited($form);
        $dispute = $this->makeDispute($place, UgcDisputeType::PrestationNotProvided);
        $this->travelTo('2027-01-05 23:00:00');

        $this->facePage($place)->assertJsonPath('candidature.ugc_dispute.disputes.0.withdrawal_closes_booking', true);
        $this->actingAs($this->faceUser)->getJson('/api/v1/face/candidatures')->assertOk()
            ->assertJsonPath('data.0.ugc_dispute.disputes.0.withdrawal_closes_booking', true);
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/disputes/{$dispute->uuid}/withdraw")->assertOk();

        $message = $this->message('ugc_dispute_withdrawn', $this->producerUser);
        $this->assertStringContainsString($told, $message);
        $this->assertStringNotContainsString('suspen', $message);
        $this->assertStringNotContainsString('booking', $message);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function withdrawnAfterPeriod(): array
    {
        $start = 'Le litige est fermé. La période de validité est terminée sans passage confirmé : la place sera close';

        return [
            'prestation seule' => ['prestation_only', "{$start}."],
            'prestation payante' => ['paid_prestation', "{$start} et vous serez remboursé de tout ce que vous avez payé pour elle."],
        ];
    }

    // ---------------------------------------------------------------- Ce que lisent les écrans

    /** Suspendue par un autre deal, la Face lit son état sur cette place ; le Producteur n'en sait rien. */
    public function test_the_suspended_face_reads_it_on_her_place_and_the_producer_does_not(): void
    {
        $place = $this->visited('prestation_only');
        $this->facePage($place)->assertJsonPath('candidature.ugc_dispute.is_suspended', false);
        UgcSuspension::query()->create([
            'face_id' => $this->face->id,
            'shipment_id' => $place->shipment()->sole()->id,
            'reason' => UgcSuspensionReason::VisitNotConfirmed,
            'suspended_at' => now(),
        ]);

        $this->facePage($place)->assertJsonPath('candidature.ugc_dispute.is_suspended', true);
        $this->producerPlaces($place)->assertJsonMissingPath('data.0.ugc_dispute.is_suspended');
    }

    /** Une liste ne coûte pas une requête de plus par place en litige. */
    public function test_the_lists_do_not_query_per_place(): void
    {
        $place = $this->visited('prestation_only');
        $this->makeDispute($place, UgcDisputeType::FalseVisitConfirmation);
        $count = function () use ($place): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->producerPlaces($place);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $count();
        $one = $count();

        foreach (range(1, 2) as $ignored) {
            $this->makeDispute($this->addPrestationPlace($place->mission, Face::factory()->create(), [
                'tunnel_status' => UgcTunnelStatus::Received, 'recu_le' => '2026-12-26 09:20:00',
            ]), UgcDisputeType::FalseVisitConfirmation);
        }

        $this->assertSame($one, $count());
    }

    /** Le bloc arrive avec la réponse du passage : la page n'a pas à se recharger. */
    public function test_the_visit_response_carries_the_dispute_rights(): void
    {
        Storage::fake('local');
        $place = $this->awaited('prestation_only');

        $this->actingAs($this->faceUser)->post("/api/v1/face/shipments/{$place->shipment()->sole()->uuid}/confirm-visit", [
            'visit_photos' => [UploadedFile::fake()->image('cabine.jpg', 800, 600)],
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('ugc_dispute.not_provided.blocked_reason', 'visit_confirmed')
            ->assertJsonPath('ugc_dispute.damage.blocked_reason', 'no_product');
    }

    // ================================================================
    // Aides
    // ================================================================

    private function visited(string $form): Candidature
    {
        return $this->makeVisitedPrestationPlace($form, $this->producer, $this->face);
    }

    private function awaited(string $form): Candidature
    {
        return $this->makePrestationPlace($form, $this->producer, $this->face);
    }

    private function falseVisit(Candidature $place, string $reason = 'face_did_not_come', ?string $message = self::FALSE_VISIT_MESSAGE, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->producerUser)->postJson(
            "/api/v1/producer/candidatures/{$place->uuid}/disputes/false-visit",
            ['reason' => $reason, 'message' => $message],
        );
    }

    private function notProvided(Candidature $place, string $reason = UgcDisputeReason::ProducerUnreachable->value, ?string $message = self::NOT_PROVIDED_MESSAGE, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->faceUser)->postJson(
            "/api/v1/face/candidatures/{$place->uuid}/disputes/not-provided",
            ['reason' => $reason, 'message' => $message],
        );
    }

    private function assertRefused(TestResponse $response, string $reason, string $message): void
    {
        $response->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.blocked_reason', $reason);
        $this->assertSame($message, $this->plain((string) $response->json('error.message')));
    }

    /** Le droit tel que le lisent la page et la liste de son auteur. */
    private function assertRight(Candidature $place, string $right, bool $allowed, ?string $blockedReason, string $deadlineAt): void
    {
        $expected = ['allowed' => $allowed, 'deadline_at' => $deadlineAt, 'blocked_reason' => $blockedReason];
        if ($right === 'false_visit') {
            $this->producerPlaces($place)->assertJsonPath('data.0.ugc_dispute.false_visit', $expected);

            return;
        }
        $this->facePage($place)->assertJsonPath('candidature.ugc_dispute.not_provided', $expected);
        $this->actingAs($this->faceUser)->getJson('/api/v1/face/candidatures')->assertOk()
            ->assertJsonPath('data.0.ugc_dispute.not_provided', $expected);
    }

    private function facePage(Candidature $place): TestResponse
    {
        return $this->actingAs($this->faceUser)->getJson("/api/v1/face/missions/{$place->mission->uuid}")->assertOk();
    }

    private function producerPlaces(Candidature $place): TestResponse
    {
        return $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$place->mission->uuid}/candidatures")->assertOk();
    }

    private function message(string $type, User $user): string
    {
        return $this->plain((string) Notification::query()->where('user_id', $user->id)->where('type', $type)->sole()->data['message']);
    }

    private function plain(string $text): string
    {
        return str_replace(["\u{00A0}", "\u{202F}"], ' ', $text);
    }
}
