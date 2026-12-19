<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcRefundReason;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\Face;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Account\DeletedNameInNotifications;
use App\Services\PlatformRevenueService;
use App\Services\Ugc\UgcSuspensionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Décision du 2026-12-17 : une Face suspendue qui ne reprend pas son deal de mission dans les 7 jours
 * perd sa place. Aucun argent ne bouge, la suspension l'a déjà réglé. Le départ se construit par le
 * vrai chemin : `ugc:process-deadlines` suspend, `ugc:enforce-suspensions` lève puis libère.
 */
class AbandonedUgcPlaceReleaseTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Mail::fake();
        $this->setUpDisputeParties();
    }

    /** @return array<string, array{0: string}> */
    public static function forms(): array
    {
        return ['payante' => ['paid_mission'], 'produit seul' => ['product_mission']];
    }

    #[DataProvider('forms')]
    public function test_the_place_is_freed_after_the_window_and_no_money_moves(string $form): void
    {
        $place = $this->suspendedPlace($form);
        $money = $this->money();

        $this->travel(7)->days();
        $this->enforce();
        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status, 'Dernière seconde de la fenêtre.');

        $this->travel(1)->seconds();
        $this->enforce();

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertSame(UgcTunnelStatus::Suspended, $place->shipment()->first()->tunnel_status);
        $this->assertSame(MissionStatus::Published, $place->mission->fresh()->status);
        $this->assertSame($money, $this->money());

        // Rejouable : rien ne bouge, personne n'est prévenu deux fois.
        $notices = Notification::query()->count();
        $this->enforce();
        $this->assertSame($notices, Notification::query()->count());
        $this->assertSame($money, $this->money());
    }

    #[DataProvider('forms')]
    public function test_each_party_is_told_once_and_the_producer_never_learns_the_suspension(string $form): void
    {
        $place = $this->suspendedPlace($form);
        Notification::query()->delete();

        $this->passWindow();

        $toProducer = Notification::query()->where('user_id', $this->producerUser->id)->sole();
        $until = $place->mission->date_limite_candidature->locale('fr')->translatedFormat('j F Y');
        $this->assertSame(
            "Aïcha Dossou n'a pas terminé ses vidéos pour la mission « Appel UGC : coffret karité ». Sa place est libérée et rouverte aux candidatures jusqu'au {$until}.",
            $toProducer->data['message'],
        );
        $this->assertStringNotContainsStringIgnoringCase('susp', (string) json_encode($toProducer->data));
        $this->assertSame(1, Notification::query()->where('user_id', $this->faceUser->id)->where('type', 'mission_candidature_slot_released')->count());
    }

    /** La mission garde une autre Face vivante : c'est la candidature qui désigne celle qui est partie. */
    public function test_the_notice_loses_the_name_of_a_face_who_then_deletes_her_account(): void
    {
        $place = $this->suspendedPlace('paid_mission');
        Candidature::factory()->create(['mission_id' => $place->mission_id, 'face_id' => Face::factory()->create()->id]);
        Notification::query()->delete();
        $this->passWindow();

        app(DeletedNameInNotifications::class)->replace($this->faceUser);

        $message = Notification::query()->where('user_id', $this->producerUser->id)->sole()->data['message'];
        $this->assertStringStartsWith("Utilisateur supprimé n'a pas terminé ses vidéos pour la mission « Appel UGC : coffret karité ».", $message);
    }

    /** Les places de production : suspension déjà levée, envoi resté suspendu. */
    public function test_a_place_whose_suspension_was_already_lifted_is_freed_on_the_first_run(): void
    {
        $place = $this->suspendedPlace('paid_mission');
        $this->travel(20)->days();
        UgcSuspension::query()->update(['reactivated_at' => now()->subDays(13)]);

        $this->enforce();

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
    }

    /** Suspension levée plus tôt par un admin : la Face garde ses 7 jours avant de perdre sa place. */
    public function test_a_suspension_lifted_early_does_not_free_the_place_before_the_window_ends(): void
    {
        $place = $this->suspendedPlace('product_mission');
        app(UgcSuspensionService::class)->reactivate(UgcSuspension::query()->sole());

        $this->enforce();
        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);

        $this->passWindow();
        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
    }

    /** Deuxième deal d'une Face déjà suspendue : il n'a pas de suspension à lui, celle de la Face compte. */
    public function test_a_second_deal_follows_the_suspension_of_the_face(): void
    {
        $first = $this->suspendedPlace('product_mission');
        $second = $this->suspendedPlace('paid_mission');
        $this->assertSame(1, UgcSuspension::query()->count());

        $this->travel(6)->days();
        $this->enforce();
        $this->assertSame(CandidatureStatus::Confirmed, $second->fresh()->status);

        $this->passWindow();
        $this->assertSame(CandidatureStatus::Cancelled, $first->fresh()->status);
        $this->assertSame(CandidatureStatus::Cancelled, $second->fresh()->status);
    }

    public function test_a_deal_with_an_open_dispute_is_left_to_the_admin(): void
    {
        $place = $this->suspendedPlace('paid_mission');
        $dispute = $this->makeDispute($place);

        $this->passWindow();
        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);

        $dispute->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        $this->enforce();
        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
    }

    public function test_a_deal_resumed_late_is_kept_while_it_is_in_time(): void
    {
        $place = $this->suspendedPlace('product_mission');
        $this->travel(6)->days();
        $this->resume()->assertOk();

        $this->enforce();
        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);
        $this->assertSame(UgcTunnelStatus::Received, $place->shipment()->first()->tunnel_status);

        // Vidéo envoyée à temps, encore à valider après les 7 jours : le deal continue.
        $place->shipment()->update(['tunnel_status' => UgcTunnelStatus::UnboxingInReview]);
        $this->passWindow();
        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);
    }

    /**
     * Reprise, Unboxing validé, et 14 jours pour la vidéo Avis : le délai court encore à la levée de la
     * suspension. La Face garde son deal, jusqu'à ce délai-là.
     */
    #[DataProvider('forms')]
    public function test_a_resumed_deal_whose_next_video_is_still_in_time_goes_on(string $form): void
    {
        $place = $this->suspendedPlace($form);
        $money = $this->money();
        $this->travel(6)->days();
        $this->resume()->assertOk();
        Deliverable::factory()->create([
            'owner_type' => $place->getMorphClass(), 'owner_id' => $place->id,
            'kind' => DeliverableKind::Unboxing, 'validation_status' => DeliverableValidationStatus::Validated, 'validated_at' => now(),
        ]);
        $place->shipment()->update(['tunnel_status' => UgcTunnelStatus::AvisPending]);

        $this->travel(2)->days();
        $this->enforce();
        $this->artisan('ugc:process-deadlines')->assertSuccessful();

        $this->assertNotNull(UgcSuspension::query()->sole()->reactivated_at);
        $this->assertSame(UgcTunnelStatus::AvisPending, $place->shipment()->first()->tunnel_status);
        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);

        // Vidéo Avis jamais envoyée : nouvelle suspension, nouvelle fenêtre, puis la place se libère.
        $this->travel(13)->days();
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(UgcTunnelStatus::Suspended, $place->shipment()->first()->tunnel_status);
        $this->enforce();
        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);
        $this->passWindow();
        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertSame($money, $this->money(), 'Rien de rendu deux fois.');
    }

    /** Reprise sans rien envoyer : à la fin des 7 jours, la place se libère comme sans reprise. */
    public function test_a_resumed_deal_without_any_video_is_freed_at_the_end_of_the_window(): void
    {
        $place = $this->suspendedPlace('product_mission');
        $this->travel(6)->days();
        $this->resume()->assertOk();

        $this->passWindow();

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
    }

    /** Reprise et libération en même temps : la Face a gagné, la commande relit l'envoi sous verrou. */
    public function test_the_release_reads_the_shipment_again_under_lock(): void
    {
        $place = $this->suspendedPlace('product_mission');
        $this->travel(8)->days();
        $stale = $place->shipment()->first();
        $place->shipment()->update(['tunnel_status' => UgcTunnelStatus::Received]);

        $this->assertFalse(app(UgcSuspensionService::class)->releaseAbandonedPlace($stale));
        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);
    }

    public function test_a_face_coming_back_too_late_is_told_her_place_is_gone(): void
    {
        $this->suspendedPlace('product_mission');
        $this->passWindow();

        $this->resume()->assertUnprocessable()
            ->assertJsonPath('error.message', "Le délai pour terminer ce deal est passé\u{00A0}: votre place sur la mission a été libérée.");
    }

    /** Argent encore bloqué : anomalie, rien n'est touché. */
    public function test_a_place_whose_money_is_still_held_is_not_touched(): void
    {
        $place = $this->suspendedPlace('paid_mission');
        $place->paymentEntry()->update(['escrow_status' => EscrowStatus::Locked->value]);
        $money = $this->money();

        $this->passWindow();

        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);
        $this->assertSame($money, $this->money());
    }

    /** Un booking suit sa propre règle (#311, AbandonedUgcBookingClosureTest) : clos, jamais libéré comme une place. */
    public function test_a_suspended_booking_follows_its_own_rule(): void
    {
        $booking = $this->makeReceivedDeal('paid_booking', ['recu_le' => now()->subDays(30)]);
        $this->assertInstanceOf(Booking::class, $booking);
        $this->artisan('ugc:process-deadlines')->assertSuccessful();

        $this->passWindow();

        $this->assertSame(BookingStatus::CancelledByFace, $booking->fresh()->status);
        $this->assertSame(UgcRefundReason::FaceSuspendedWithoutResume, $booking->fresh()->commission_refund_reason);
    }

    // ---------------------------------------------------------------- Fin de la mission

    public function test_a_mission_closed_by_the_producer_stays_closed(): void
    {
        $place = $this->suspendedPlace('product_mission');
        $place->mission->update(['status' => MissionStatus::Closed, 'closed_by_producer_at' => now()]);
        Notification::query()->delete();

        $this->passWindow();

        $this->assertSame(MissionStatus::Closed, $place->mission->fresh()->status);
        $this->assertStringEndsWith('Sa place est libérée.', Notification::query()->where('user_id', $this->producerUser->id)->sole()->data['message']);
    }

    public function test_a_full_mission_is_open_again(): void
    {
        $place = $this->suspendedPlace('product_mission');
        $place->mission->update(['status' => MissionStatus::Closed, 'nombre_faces_voulu' => 1]);

        $this->passWindow();

        $this->assertSame(MissionStatus::Published, $place->mission->fresh()->status);
    }

    /** Date limite passée, aucune livraison : clôturée par le système, jamais « terminée », commission gardée. */
    #[DataProvider('forms')]
    public function test_a_mission_whose_places_were_all_abandoned_is_closed_after_its_deadline(string $form): void
    {
        $place = $this->suspendedPlace($form);
        $place->update(['confirmed_at' => now()->subDays(9)]);
        $place->mission->update(['date_limite_candidature' => now()->addDay()]);
        $money = $this->money();

        $this->passWindow();
        $this->assertSame(MissionStatus::Published, $place->mission->fresh()->status);
        $this->finish();

        $mission = $place->mission->fresh();
        $this->assertSame(MissionStatus::Closed, $mission->status);
        $this->assertNull($mission->closed_by_producer_at);
        $this->assertNull($mission->commission_refunded_at);
        $this->assertSame($money, $this->money());
    }

    public function test_a_mission_with_a_finished_delivery_is_completed(): void
    {
        $place = $this->suspendedPlace('product_mission');
        $place->mission->update(['date_limite_candidature' => now()->addDay()]);
        $other = Candidature::factory()->create(['mission_id' => $place->mission_id, 'status' => CandidatureStatus::Completed]);

        $this->finish();
        $this->assertSame(MissionStatus::Published, $place->mission->fresh()->status);

        $this->passWindow();
        $this->finish();

        $this->assertSame(MissionStatus::Completed, $place->mission->fresh()->status);
        $this->assertSame(CandidatureStatus::Completed, $other->fresh()->status);
    }

    // ---------------------------------------------------------------- Aides

    /** Produit reçu, vidéo jamais envoyée : le cron suspend la Face et rend l'argent dû. */
    private function suspendedPlace(string $form): Candidature
    {
        $place = $this->makeReceivedDeal($form, ['recu_le' => now()->subDays(30)]);
        $this->assertInstanceOf(Candidature::class, $place);
        $place->mission->update(['date_limite_candidature' => now()->addWeeks(4)]);
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(UgcTunnelStatus::Suspended, $place->shipment()->first()->tunnel_status);

        return $place->fresh(['mission']);
    }

    private function enforce(): void
    {
        $this->artisan('ugc:enforce-suspensions')->assertSuccessful();
    }

    private function passWindow(): void
    {
        $this->travel(8)->days();
        $this->enforce();
    }

    /** Les autres commandes horaires, qui pourraient terminer, clôturer ou rembourser. */
    private function finish(): void
    {
        $this->artisan('ugc:expire-unaccepted-deals')->assertSuccessful();
        $this->artisan('missions:complete-finished-ugc')->assertSuccessful();
        $this->artisan('ugc:expire-unaccepted-deals')->assertSuccessful();
    }

    private function resume(): TestResponse
    {
        return $this->actingAs($this->faceUser)->postJson('/api/v1/face/ugc/suspension/resume');
    }

    /** @return array<string, mixed> */
    private function money(): array
    {
        return [
            'soldes' => User::query()->orderBy('id')->pluck('balance', 'id')->all(),
            'mouvements' => WalletTransaction::query()->count(),
            'journal' => FinancialEvent::query()->count(),
            'séquestres' => Candidature::query()->with('paymentEntry')->get()->map(fn (Candidature $c) => $c->paymentEntry?->escrow_status)->all(),
            'revenu' => app(PlatformRevenueService::class)->fromMissions(),
            'commissions rendues' => Mission::query()->whereNotNull('commission_refunded_at')->count(),
        ];
    }
}
