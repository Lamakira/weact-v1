<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Mail\UgcPlaceRenouncedMail;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\FinancialEvent;
use App\Models\Notification;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Account\AccountErasure;
use App\Services\PlatformRevenueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * La Face renonce à sa place dans une mission prestation (#337, spec #330).
 *
 * Période du 24 décembre 2026 au 5 janvier 2027 : le dernier jour pour renoncer est le 29 décembre, qui finit
 * au Bénin le 2026-12-29 23:00:00 UTC. Montants de la spec : payé 44 000, séquestre 36 000, WeAct 8 000.
 */
class UgcPrestationRenounceTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-29 22:59:59'); // dernière seconde du dernier jour
        Mail::fake();
        $this->setUpDisputeParties();
    }

    private function place(string $form = 'paid_prestation', array $mission = []): Candidature
    {
        return $this->makePrestationPlace($form, $this->producer, $this->face, mission: $mission);
    }

    private function renounce(Candidature $place, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->faceUser)->postJson("/api/v1/face/candidatures/{$place->uuid}/renounce");
    }

    private function revenue(): int
    {
        return app(PlatformRevenueService::class)->fromMissions();
    }

    /** @return array<string, mixed> Tout ce qu'un refus ou un deuxième appel doit laisser intact. */
    private function state(Candidature $place): array
    {
        $fresh = $place->fresh(['paymentEntry', 'shipment', 'mission']);

        return [
            'place' => $fresh->status,
            'suivi' => $fresh->shipment?->tunnel_status,
            'séquestre' => [$fresh->paymentEntry?->escrow_status, $fresh->paymentEntry?->refunded_total],
            'mission' => $fresh->mission->status,
            'solde' => (int) $this->producerUser->fresh()->balance,
            'crédits' => WalletTransaction::query()->count(),
            'événements' => FinancialEvent::query()->count(),
            'messages' => Notification::query()->count(),
            'suspensions' => UgcSuspension::query()->count(),
            'revenu' => $this->revenue(),
        ];
    }

    // ---------------------------------------------------------------- Argent

    public function test_renouncing_in_time_gives_back_everything_the_producer_paid(): void
    {
        $place = $this->place();
        $this->assertSame(8000, $this->revenue());

        $this->renounce($place)->assertOk();

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $credit = WalletTransaction::query()->sole();
        $this->assertSame(
            [$this->producerUser->id, 44000, "Remboursement sur votre portefeuille WeAct\u{00A0}: la Face a renoncé à sa place"],
            [$credit->user_id, (int) $credit->amount, $credit->description],
        );
        $this->assertSame(44000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, (int) $this->faceUser->fresh()->balance);
        $entry = $place->paymentEntry()->sole();
        $this->assertSame([EscrowStatus::Refunded, 44000], [$entry->escrow_status, $entry->refunded_total]);
        $event = FinancialEvent::query()->sole();
        $this->assertSame(
            ['refund', 44000, "mission_attendance_refund:{$entry->id}"],
            [$event->getRawOriginal('type'), (int) $event->amount, $event->idempotency_key],
        );
        $this->assertSame(0, $this->revenue());
        $this->assertSame(0, UgcSuspension::query()->count());
    }

    /** Le remboursement échoue : un refus lisible, une alerte, et la place reste à la Face et au Producteur. */
    public function test_a_renouncement_that_cannot_give_the_money_back_changes_nothing(): void
    {
        $place = $this->place();
        $this->producerUser->update(['userable_id' => 0]);
        Log::spy();
        $before = $this->state($place);

        $this->renounce($place)->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.message', "Cette place n'a pas pu être fermée\u{00A0}: le remboursement n'a pas abouti. Rien n'a changé. Notre équipe est prévenue, réessayez plus tard.");

        $this->assertSame($before, $this->state($place));
        Log::shouldHaveReceived('critical')->once();

        $this->producerUser->update(['userable_id' => $this->producer->id]);
        $this->renounce($place)->assertOk();
        $this->assertSame(44000, (int) $this->producerUser->fresh()->balance);
    }

    /** Prestation seule : la commission de publication couvre toute la mission, renoncer ne la rend pas. */
    public function test_no_money_moves_on_a_prestation_only_mission(): void
    {
        $place = $this->place('prestation_only');
        $revenue = $this->revenue();

        $this->renounce($place)->assertOk()->assertExactJson(['message' => 'Vous avez renoncé à votre place.']);

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(0, FinancialEvent::query()->count());
        $this->assertSame($revenue, $this->revenue());
        $this->assertNull($place->mission->fresh()->commission_refunded_at);
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_a_second_call_changes_nothing(string $form): void
    {
        $place = $this->place($form);
        $this->renounce($place)->assertOk();
        $before = $this->state($place);

        $this->renounce($place)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.message', 'Votre place dans cette mission est déjà fermée.');

        $this->assertSame($before, $this->state($place));
    }

    /** Libération par le Producteur : règle actuelle, WeAct garde 8 000. Renoncer ensuite n'y ajoute rien. */
    public function test_a_place_freed_by_the_producer_keeps_its_own_amounts_even_if_the_face_renounces_after(): void
    {
        $this->travelTo('2026-12-23 22:59:59'); // dernière seconde avant la période
        $place = $this->place();

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/release")->assertOk();

        $this->assertSame([36000], WalletTransaction::query()->pluck('amount')->map(intval(...))->all());
        $this->assertSame(36000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame([36000], FinancialEvent::query()->pluck('amount')->map(intval(...))->all());
        $this->assertSame(8000, $this->revenue());
        $this->assertEqualsCanonicalizing(
            [[$this->faceUser->id, 'mission_candidature_slot_released'], [$this->producerUser->id, 'mission_candidature_refunded']],
            Notification::query()->get()->map(fn (Notification $n): array => [$n->user_id, $n->type])->all(),
        );
        $before = $this->state($place);

        $this->renounce($place)->assertUnprocessable();
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/release")->assertStatus(400);

        $this->assertSame($before, $this->state($place));
    }

    // ---------------------------------------------------------------- Aucune sanction

    /** Le suivi d'une place renoncée reste « en attente de passage » : la fin de la période ne sanctionne personne. */
    #[DataProvider('prestationPlaceForms')]
    public function test_a_face_that_renounced_is_never_suspended_once_the_period_is_over(string $form): void
    {
        $place = $this->place($form);
        $this->renounce($place)->assertOk();
        $before = $this->state($place);

        $this->travelTo('2027-01-08 08:00:00'); // plus de 48 h après la fin de la période
        foreach (['ugc:enforce-suspensions', 'ugc:process-deadlines', 'ugc:expire-unreconfirmed-candidatures'] as $command) {
            $this->artisan($command)->assertSuccessful();
        }

        $this->assertSame($before, $this->state($place));
        $this->assertSame(0, UgcSuspension::query()->count());
    }

    // ---------------------------------------------------------------- Refus

    #[DataProvider('prestationPlaceForms')]
    public function test_renouncing_after_the_last_day_is_refused_with_the_cost_of_an_absence(string $form): void
    {
        $place = $this->place($form);
        $before = $this->state($place);
        $this->travelTo('2026-12-29 23:00:00'); // minuit au Bénin, le 30

        $this->renounce($place)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'RENOUNCE_TOO_LATE')
            ->assertJsonPath('error.message', "La date pour renoncer sans sanction était le 29 décembre. Si vous ne venez pas avant le 5 janvier, votre accès aux missions UGC est suspendu 7\u{00A0}jours.");

        $this->assertSame($before, $this->state($place));
    }

    public function test_once_the_period_is_over_the_refusal_no_longer_asks_to_come(): void
    {
        $place = $this->place();
        $this->travelTo('2027-01-05 23:00:00');

        $this->renounce($place)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'RENOUNCE_TOO_LATE')
            ->assertJsonPath('error.message', "La période de validité est terminée. Sans passage confirmé, votre accès aux missions UGC est suspendu 7\u{00A0}jours.");
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function placesThatCannotBeRenounced(): array
    {
        return [
            'pas encore confirmée' => ['accepted', "Vous n'avez pas confirmé de place dans cette mission."],
            'passage confirmé' => ['visited', "Vous avez déjà confirmé votre passage\u{00A0}: vous ne pouvez plus renoncer à cette place."],
            'litige ouvert' => ['disputed', "Un litige est ouvert sur cette place\u{00A0}: vous ne pouvez pas y renoncer avant sa fin."],
            'mission produit' => ['product', 'Vous pouvez renoncer seulement à une place dans une mission prestation.'],
        ];
    }

    #[DataProvider('placesThatCannotBeRenounced')]
    public function test_other_places_are_refused_and_left_alone(string $case, string $message): void
    {
        $place = match ($case) {
            'visited' => $this->makeVisitedPrestationPlace('paid_prestation', $this->producer, $this->face),
            'product' => $this->makeReceivedDeal('paid_mission'),
            default => $this->place(),
        };
        $this->assertInstanceOf(Candidature::class, $place);
        if ($case === 'accepted') {
            $place->shipment->delete();
            $place->update(['status' => CandidatureStatus::Accepted, 'confirmed_at' => null]);
        }
        if ($case === 'disputed') {
            $place->ugcDisputes()->create([
                'type' => 'prestation_not_provided', 'status' => 'open', 'opened_by_user_id' => $this->faceUser->id,
                'reason' => 'other', 'message' => 'Le salon a refusé de me recevoir.', 'opened_at' => now(),
            ]);
        }
        $before = $this->state($place);

        $this->renounce($place)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.message', $message);

        $this->assertSame($before, $this->state($place));
    }

    public function test_only_the_face_of_the_place_can_renounce(): void
    {
        $place = $this->place();
        $before = $this->state($place);
        $other = User::factory()->create(['userable_type' => Face::class, 'userable_id' => Face::factory()->create()->id]);

        $this->renounce($place, $other)->assertForbidden();
        $this->renounce($place, $this->producerUser)->assertForbidden();

        $this->assertSame($before, $this->state($place));
    }

    // ---------------------------------------------------------------- La place se rouvre, ou non

    public function test_a_full_mission_reopens_and_the_producer_reads_until_when(): void
    {
        $place = $this->place('prestation_only', ['nombre_faces_voulu' => 1, 'status' => MissionStatus::Closed]);

        $this->renounce($place)->assertOk();

        $this->assertSame(MissionStatus::Published, $place->mission->fresh()->status);
        $this->assertProducerReads(
            "Aïcha Dossou a renoncé à sa place pour « Appel UGC : soin visage éclat ». La place est rouverte aux candidatures jusqu'au 29 décembre 2026.",
            "/producer/missions/{$place->mission->uuid}?tab=candidatures",
        );
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function missionsThatStayClosed(): array
    {
        return [
            'date limite passée' => [['date_limite_candidature' => '2026-12-28']],
            'clôturée par le Producteur' => [['closed_by_producer_at' => '2026-12-27 09:00:00']],
        ];
    }

    /** @param  array<string, mixed>  $mission */
    #[DataProvider('missionsThatStayClosed')]
    public function test_a_mission_closed_to_applications_stays_closed(array $mission): void
    {
        $place = $this->place('paid_prestation', ['nombre_faces_voulu' => 1, 'status' => MissionStatus::Closed, ...$mission]);

        $this->renounce($place)->assertOk();

        $this->assertSame(MissionStatus::Closed, $place->mission->fresh()->status);
        $notice = $this->assertProducerReads(
            'Aïcha Dossou a renoncé à sa place pour « Appel UGC : soin visage éclat ». Les 44 000 F CFA payés pour elle sont crédités sur votre portefeuille WeAct. Les candidatures sont closes : la place reste fermée.',
            '/producer/wallet',
        );
        $this->assertSame(44000, $notice->data['montant']);
    }

    public function test_a_face_that_renounced_cannot_apply_again(): void
    {
        $place = $this->place();
        $this->renounce($place)->assertOk();

        $this->actingAs($this->faceUser)->postJson("/api/v1/face/missions/{$place->mission->uuid}/apply")
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'ALREADY_APPLIED');
    }

    // ---------------------------------------------------------------- Messages

    #[DataProvider('prestationPlaceForms')]
    public function test_each_party_is_told_once(string $form): void
    {
        $place = $this->place($form);

        $this->renounce($place)->assertOk();

        $this->assertEqualsCanonicalizing(
            [[$this->faceUser->id, 'ugc_place_renouncement_recorded'], [$this->producerUser->id, 'ugc_place_renounced']],
            Notification::query()->get()->map(fn (Notification $n): array => [$n->user_id, $n->type])->all(),
        );
        $this->assertSame(
            "Vous avez renoncé à votre place pour « Appel UGC : soin visage éclat ». Aucune sanction ne s'applique à votre compte.",
            Notification::query()->where('user_id', $this->faceUser->id)->sole()->data['message'],
        );
        Mail::assertQueuedCount(1);
        Mail::assertQueued(UgcPlaceRenouncedMail::class, function (UgcPlaceRenouncedMail $mail) use ($form): bool {
            $body = $this->plain(html_entity_decode(strip_tags($mail->render())));
            $this->assertStringContainsString('Aïcha Dossou a renoncé à sa place pour « Appel UGC : soin visage éclat ».', $body);
            $this->assertStringContainsString("La place est rouverte aux candidatures jusqu'au 29 décembre 2026.", $body);
            $this->assertStringContainsString('Voir les candidatures', $body);
            $money = 'Les 44 000 F CFA payés pour elle sont crédités sur votre portefeuille WeAct.';
            $form === 'paid_prestation' ? $this->assertStringContainsString($money, $body) : $this->assertStringNotContainsString('F CFA', $body);

            return $mail->hasTo($this->producerUser->email)
                && $mail->envelope()->subject === 'Aïcha Dossou a renoncé à sa place';
        });
    }

    public function test_the_name_of_a_face_that_deletes_its_account_leaves_the_message(): void
    {
        Storage::fake('public');
        $place = $this->place('prestation_only');
        $this->renounce($place)->assertOk();

        app(AccountErasure::class)->erase($this->faceUser->fresh(), function (): void {});

        $message = Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'ugc_place_renounced')->sole()->data['message'];
        $this->assertStringStartsWith('Utilisateur supprimé a renoncé à sa place pour « Appel UGC : soin visage éclat ».', $message);
        $this->assertStringNotContainsString('Dossou', $message);
    }

    /** Un message perdu n'annule pas un renoncement déjà enregistré. */
    public function test_a_failing_email_does_not_undo_the_renouncement(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP injoignable'));
        $place = $this->place();

        $this->renounce($place)->assertOk();

        $this->assertSame(44000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(2, Notification::query()->count());
    }

    private function assertProducerReads(string $message, string $url): Notification
    {
        $notice = Notification::query()->where('user_id', $this->producerUser->id)->sole();
        $this->assertSame([$message, $url], [$this->plain($notice->data['message']), $notice->data['url']]);

        return $notice;
    }

    private function plain(string $text): string
    {
        return (string) preg_replace('/\s+/u', ' ', str_replace(["\u{00A0}", "\u{202F}"], ' ', $text));
    }
}
