<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Events\BookingCommissionPaid;
use App\Events\DeliverableRejected;
use App\Events\DeliverableRetoucheRequested;
use App\Events\DeliverableUploaded;
use App\Events\DeliverableValidated;
use App\Events\FaceUgcReactivated;
use App\Events\ProductReceived;
use App\Events\ShipmentConfirmed;
use App\Events\UgcMissionDealAccepted;
use App\Mail\UgcDeadlineApproachingMail;
use App\Mail\WalletCreditedMail;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\Notification;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Services\MissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Un compte supprimé ne reçoit plus rien au sujet d'un deal UGC, ni dans l'app ni à son adresse
 * neutralisée (#282). Une place de mission va jusqu'au bout ; un booking est clos par la suppression,
 * sauf litige ouvert (#312). Seul un deal dont le séquestre n'est plus bloqué laisse une Face supprimer
 * son compte.
 */
class UgcDeletedAccountMessagesTest extends TestCase
{
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        $this->freezeSecond();
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
        Mail::fake();
        Log::spy();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function productOnlyDeals(): array
    {
        return ['booking' => ['product_booking'], 'mission' => ['product_mission']];
    }

    #[DataProvider('productOnlyDeals')]
    public function test_a_deleted_face_gets_no_deadline_reminder(string $form): void
    {
        $deal = $this->makeReceivedDeal($form, ['recu_le' => now()]);
        $this->deleteAccountOf($this->faceUser);

        // Jours 3, 5 et 6 sur 7 : les trois paliers de rappel.
        foreach ([3, 2, 1] as $days) {
            $this->travel($days)->days();
            $this->processDeadlines();
        }

        $this->assertNothingSentTo($this->faceUser);
        if ($deal instanceof Booking) {
            // #312 : la suppression clôt le booking et rend la commission ; seul le Producteur reçoit un e-mail.
            $this->assertSame(BookingStatus::CancelledByFace, $deal->fresh()->status);
            Mail::assertQueuedCount(1);
            Mail::assertQueued(WalletCreditedMail::class, fn (WalletCreditedMail $mail): bool => $mail->hasTo($this->producerUser->email));
        } else {
            Mail::assertNothingOutgoing();
        }
        $this->assertNoFailureWasSwallowed();
    }

    #[DataProvider('productOnlyDeals')]
    public function test_at_the_deadline_the_deal_stops_and_only_the_producer_is_told(string $form): void
    {
        $deal = $this->makeReceivedDeal($form, ['recu_le' => now()->subDays(8)]);
        $this->deleteAccountOf($this->faceUser);

        if ($deal instanceof Booking) {
            // #312 : la suppression a déjà clos le booking et rendu la commission. À l'échéance, il ne
            // bouge plus : ni suspension, ni avis au Producteur, ni argent.
            $balance = (int) $this->producerUser->fresh()->balance;
            $this->assertSame(BookingStatus::CancelledByFace, $deal->fresh()->status);
            $this->assertSame(['ugc_commission_refunded'], $this->typesSentTo($this->producerUser));

            $this->processDeadlines();

            $this->assertSame(UgcTunnelStatus::Received, $deal->shipment()->first()->tunnel_status);
            $this->assertSame(0, UgcSuspension::query()->count());
            $this->assertSame(['ugc_commission_refunded'], $this->typesSentTo($this->producerUser));
            $this->assertSame($balance, (int) $this->producerUser->fresh()->balance);
            $this->assertNothingSentTo($this->faceUser);
            $this->assertNoFailureWasSwallowed();

            return;
        }

        $this->processDeadlines();

        $this->assertDealStoppedAndOnlyTheProducerTold($deal);
    }

    #[DataProvider('productOnlyDeals')]
    public function test_a_face_deleted_during_a_dispute_won_by_the_producer_gets_nothing_when_the_new_deadline_runs(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $dispute = $this->makeDispute($deal, UgcDisputeType::ProductNotReceived);
        $this->deleteAccountOf($this->faceUser);
        // Booking : la décision le clôt et rend la commission, annoncée à l'admin (point 32).
        $this->resolve($dispute, expectedRefund: $deal instanceof Booking ? 3000 : 0)->assertOk();
        $this->assertSame(UgcTunnelStatus::Received, $deal->shipment()->first()->tunnel_status);

        if ($deal instanceof Booking) {
            // #312 relancé par la décision (correctif de revue, point 6) : le booking continue sans sa
            // Face, il est clos dans la même transaction et la commission rendue. Plus rien à l'échéance.
            $this->assertSame(BookingStatus::CancelledByFace, $deal->fresh()->status);
            $this->assertNotNull($deal->fresh()->commission_refunded_at);
            $balance = (int) $this->producerUser->fresh()->balance;

            $this->travel(8)->days();
            $this->processDeadlines();

            $this->assertSame(0, UgcSuspension::query()->count());
            $this->assertSame($balance, (int) $this->producerUser->fresh()->balance);
            $this->assertNotContains('ugc_video_not_delivered', $this->typesSentTo($this->producerUser));
            $this->assertNothingSentTo($this->faceUser);
            $this->assertNoFailureWasSwallowed();

            return;
        }

        $this->travel(6)->days();
        $this->processDeadlines();
        $this->assertNothingSentTo($this->faceUser);

        $this->travel(2)->days();
        $this->processDeadlines();
        $this->assertDealStoppedAndOnlyTheProducerTold($deal);
    }

    #[DataProvider('productOnlyDeals')]
    public function test_the_other_deals_of_the_same_run_are_processed_normally(string $form): void
    {
        $this->makeReceivedDeal($form, ['recu_le' => now()->subDays(6)]);
        $late = $this->makeReceivedDeal($form, ['recu_le' => now()->subDays(8)]);
        $deleted = $this->faceUser;
        $this->deleteAccountOf($deleted);
        $this->setUpDisputeParties();
        $this->makeReceivedDeal($form, ['recu_le' => now()->subDays(6)]);

        $this->processDeadlines();

        $this->assertNothingSentTo($deleted);
        // #312 : un booking a été clos par la suppression, il ne bouge plus ; une place va jusqu'à la suspension.
        $this->assertSame(
            $late instanceof Booking ? UgcTunnelStatus::Received : UgcTunnelStatus::Suspended,
            $late->shipment()->first()->tunnel_status,
        );
        $this->assertSame(['ugc_deliverable_deadline_approaching'], $this->typesSentTo($this->faceUser));
        Mail::assertQueued(UgcDeadlineApproachingMail::class, 1);
        Mail::assertQueued(UgcDeadlineApproachingMail::class, fn (UgcDeadlineApproachingMail $mail): bool => $mail->hasTo($this->faceUser->email));
    }

    /**
     * Le Producteur continue d'agir sur le deal, et la suspension se lève seule.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function otherMessagesToTheFace(): array
    {
        $cases = ['booking, BookingCommissionPaid' => ['product_booking', BookingCommissionPaid::class]];
        foreach (self::productOnlyDeals() as $name => [$form]) {
            foreach ([ShipmentConfirmed::class, ProductReceived::class, DeliverableValidated::class, DeliverableRejected::class, DeliverableRetoucheRequested::class, FaceUgcReactivated::class] as $event) {
                $cases["{$name}, ".class_basename($event)] = [$form, $event];
            }
        }

        return $cases;
    }

    #[DataProvider('otherMessagesToTheFace')]
    public function test_a_deleted_face_gets_no_other_message_of_the_deal(string $form, string $event): void
    {
        $deal = $this->makeReceivedDeal($form);
        $this->deleteAccountOf($this->faceUser);

        event($this->tunnelEvent($event, $deal));

        $this->assertNothingSentTo($this->faceUser);
        $this->assertNoFailureWasSwallowed();
    }

    /**
     * Une commission en cours retient le compte d'un Producteur, sauf quand sa mission est close.
     */
    #[DataProvider('messagesToTheProducer')]
    public function test_a_deleted_producer_gets_no_message_of_the_deal(string $event): void
    {
        $deal = $this->makeReceivedDeal('product_mission');
        $deal->mission->update(['status' => MissionStatus::Closed]);
        $this->deleteAccountOf($this->producerUser);

        event($this->tunnelEvent($event, $deal));

        $this->assertNothingSentTo($this->producerUser);
        $this->assertNoFailureWasSwallowed();
    }

    public function test_a_deleted_producer_is_not_told_that_the_mission_is_finished(): void
    {
        $mission = $this->makeReceivedDeal('product_mission')->mission;
        $mission->update(['status' => MissionStatus::Closed]);
        $this->deleteAccountOf($this->producerUser);

        app(MissionService::class)->notifyProducerOnCompletion($mission);

        $this->assertNothingSentTo($this->producerUser);
        $this->assertNoFailureWasSwallowed();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function messagesToTheProducer(): array
    {
        return ['réception' => [ProductReceived::class], 'vidéo envoyée' => [DeliverableUploaded::class], 'deal accepté' => [UgcMissionDealAccepted::class]];
    }

    private function tunnelEvent(string $event, Booking|Candidature $deal): object
    {
        return match ($event) {
            BookingCommissionPaid::class, UgcMissionDealAccepted::class => new $event($deal),
            ShipmentConfirmed::class, ProductReceived::class => new $event($deal->shipment()->first()),
            FaceUgcReactivated::class => new $event(UgcSuspension::create([
                'face_id' => $this->face->id,
                'shipment_id' => $deal->shipment()->first()->id,
                'reason' => 'unboxing_deadline_missed',
                'appeal_status' => 'none',
                'suspended_at' => now()->subDays(7),
                'reactivated_at' => now(),
            ])),
            default => new $event($this->unboxingOf($deal)),
        };
    }

    private function unboxingOf(Booking|Candidature $deal): Deliverable
    {
        return $deal->deliverables()->create([
            'kind' => DeliverableKind::Unboxing,
            'validation_status' => DeliverableValidationStatus::InReview,
            'chrono_started_at' => now()->subDay(),
            'deadline_at' => now()->addDays(6),
            'submitted_at' => now(),
            'video_path' => 'ugc/deliverables/unboxing/seed.mp4',
            'duree_seconds' => 42,
        ]);
    }

    private function deleteAccountOf(User $user): void
    {
        $this->actingAs($user)->deleteJson('/api/v1/user/account', ['password' => 'password'])->assertOk();
    }

    private function processDeadlines(): void
    {
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
    }

    private function assertDealStoppedAndOnlyTheProducerTold(Booking|Candidature $deal): void
    {
        $this->assertSame(UgcTunnelStatus::Suspended, $deal->shipment()->first()->tunnel_status);
        $this->assertContains('ugc_video_not_delivered', $this->typesSentTo($this->producerUser));
        $this->assertNothingSentTo($this->faceUser);
        $this->assertNoFailureWasSwallowed();
    }

    /** @return list<string> */
    private function typesSentTo(User $user): array
    {
        return Notification::query()->where('user_id', $user->id)->pluck('type')->all();
    }

    private function assertNothingSentTo(User $user): void
    {
        $this->assertSame([], $this->typesSentTo($user));
        Mail::assertNotOutgoing(\Illuminate\Mail\Mailable::class, fn ($mail): bool => $mail->hasTo($user->fresh()->email));
    }

    /** Les listeners avalent leurs erreurs : un échec ne se verrait que là. */
    private function assertNoFailureWasSwallowed(): void
    {
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('critical');
    }
}
