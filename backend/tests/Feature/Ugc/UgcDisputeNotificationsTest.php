<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\AdminRole;
use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\DisputeResolutionOutcome;
use App\Enums\EscrowStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Events\BookingStatusChanged;
use App\Events\UgcDisputeOpened;
use App\Events\UgcDisputeResolved;
use App\Events\UgcDisputeWithdrawn;
use App\Mail\UgcDisputeMail;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Notification;
use App\Models\UgcDispute;
use App\Models\User;
use App\Notifications\WebPushNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as PushNotifications;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Ce que reçoivent la Face et le Producteur à l'ouverture, au retrait et à la décision d'un
 * litige UGC (#272) : dans l'app, par e-mail et par push.
 *
 * Les états que la route admin n'atteint pas encore (produit non reçu, mission close par litige)
 * sont construits en base, puis l'événement est envoyé à la main.
 */
class UgcDisputeNotificationsTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const MESSAGE = 'Le coffret reçu est en plastique rose.';

    private const NOTE = 'Les photos montrent bien le coffret envoyé.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->setUpDisputeParties();
        config(['app.frontend_url' => 'https://weact.test']);
        Mail::fake();
    }

    // --- Ouverture ---

    #[DataProvider('ugcDealForms')]
    public function test_contesting_tells_the_face_the_reason_and_never_the_message(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);

        $this->contest($deal)->assertCreated();

        $notification = $this->soleNotification($this->faceUser, 'ugc_dispute_opened');
        $text = $notification->data['message'];
        $this->assertStringStartsWith('Nala Cosmétiques conteste la réception de « Coffret karité ».', $text);
        $this->assertStringContainsString('« Le produit est différent de celui envoyé »', $text);
        $this->assertStringContainsString('Vos délais continuent', $text);
        $this->assertSame($this->facePath($deal), $notification->data['url']);
        $this->assertSame(0, $this->notificationCount($this->producerUser));

        $html = $this->soleEmail($this->faceUser, 'Nala Cosmétiques conteste votre réception');
        $this->assertStringContainsString('Le produit est différent de celui envoyé', $html);
        $this->assertStringContainsString('https://weact.test'.$this->facePath($deal), $html);
        $this->assertNoEmailFor($this->producerUser);

        $this->assertNowhere('plastique rose');
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_product_not_received_tells_the_producer_to_keep_the_proof_of_shipment(string $form): void
    {
        $deal = $this->makeReceivedDeal($form, ['tunnel_status' => UgcTunnelStatus::Shipped, 'recu_le' => null]);
        $dispute = $this->makeDispute($deal, UgcDisputeType::ProductNotReceived, ['message' => self::MESSAGE]);

        UgcDisputeOpened::dispatch($dispute);

        $notification = $this->soleNotification($this->producerUser, 'ugc_dispute_opened');
        $this->assertStringStartsWith('Aïcha Dossou signale ne pas avoir reçu « Coffret karité ».', $notification->data['message']);
        $this->assertStringContainsString('preuve d\'envoi', $notification->data['message']);
        $this->assertSame($this->producerPath($deal), $notification->data['url']);
        $this->assertSame(0, $this->notificationCount($this->faceUser));

        $this->soleEmail($this->producerUser, 'Aïcha Dossou signale ne pas avoir reçu le produit');
        $this->assertNoEmailFor($this->faceUser);
        $this->assertNowhere('plastique rose');
    }

    // --- Retrait ---

    #[DataProvider('ugcDealForms')]
    public function test_a_withdrawal_tells_the_face_the_dispute_is_closed(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $dispute = $this->makeDispute($deal, attributes: ['message' => self::MESSAGE]);

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw")->assertOk();

        $notification = $this->soleNotification($this->faceUser, 'ugc_dispute_withdrawn');
        $this->assertStringStartsWith('Nala Cosmétiques a retiré sa contestation', $notification->data['message']);
        $this->assertSame($this->facePath($deal), $notification->data['url']);
        $this->assertSame(0, $this->notificationCount($this->producerUser));

        $this->soleEmail($this->faceUser, 'Nala Cosmétiques a retiré sa contestation');
        $this->assertNoEmailFor($this->producerUser);
        $this->assertNowhere('plastique rose');
    }

    public function test_a_product_finally_received_tells_the_producer_the_dispute_is_closed(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $dispute = $this->makeDispute($deal, UgcDisputeType::ProductNotReceived, [
            'status' => UgcDisputeStatus::Withdrawn, 'withdrawn_at' => now(),
        ]);

        UgcDisputeWithdrawn::dispatch($dispute);

        $notification = $this->soleNotification($this->producerUser, 'ugc_dispute_withdrawn');
        $this->assertStringStartsWith('Aïcha Dossou a confirmé la réception.', $notification->data['message']);
        $this->assertSame(0, $this->notificationCount($this->faceUser));
    }

    // --- Décision ---

    #[DataProvider('ugcDealForms')]
    public function test_a_decision_for_the_face_tells_each_party_once_with_the_admin_note(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $dispute = $this->makeDispute($deal, attributes: ['message' => self::MESSAGE]);

        $this->resolve($dispute, 'favor_face')->assertOk();

        $face = $this->soleNotification($this->faceUser, 'ugc_dispute_resolved');
        $this->assertStringStartsWith('Un administrateur vous a donné raison', $face->data['message']);
        $this->assertStringContainsString('le deal continue', $face->data['message']);
        $this->assertStringContainsString(self::NOTE, $face->data['message']);
        $this->assertSame($this->facePath($deal), $face->data['url']);

        $producer = $this->soleNotification($this->producerUser, 'ugc_dispute_resolved');
        $this->assertStringStartsWith('Un administrateur a donné raison à Aïcha Dossou', $producer->data['message']);
        $this->assertStringContainsString('de nouveau valider la vidéo Avis', $producer->data['message']);
        $this->assertStringContainsString(self::NOTE, $producer->data['message']);
        $this->assertSame($this->producerPath($deal), $producer->data['url']);

        $this->assertStringContainsString(self::NOTE, $this->soleEmail($this->faceUser, 'Un administrateur vous a donné raison'));
        $this->assertStringContainsString(self::NOTE, $this->soleEmail($this->producerUser, 'Un administrateur a donné raison à Aïcha Dossou'));
        $this->assertNowhere('plastique rose');
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: list<string>, 3: list<string>}>
     */
    public static function refundedBookings(): array
    {
        return [
            'payant' => ['paid_booking', 36000, [
                '36 000 F CFA ont été crédités sur votre portefeuille.',
                'WeAct garde 8 000 F CFA sur les 44 000 F CFA payés.',
            ], []],
            'produit seul' => ['product_booking', 3000, [
                'Votre commission de 3 000 F CFA a été créditée sur votre portefeuille.',
            ], ['WeAct garde']],
        ];
    }

    /**
     * @param  list<string>  $expected
     * @param  list<string>  $absent
     */
    #[DataProvider('refundedBookings')]
    public function test_a_decision_for_the_producer_tells_the_money_to_the_producer_only(
        string $form,
        int $refund,
        array $expected,
        array $absent,
    ): void {
        $deal = $this->makeReceivedDeal($form);
        $dispute = $this->makeDispute($deal, attributes: ['message' => self::MESSAGE]);

        $this->resolve($dispute, 'favor_producer', $refund)->assertOk();

        $producer = $this->soleNotification($this->producerUser, 'ugc_dispute_resolved')->data['message'];
        $producerMail = $this->soleEmail($this->producerUser, 'Un administrateur vous a donné raison');
        $this->assertStringStartsWith('Un administrateur vous a donné raison', $producer);
        foreach ($expected as $sentence) {
            $this->assertStringContainsString($sentence, $this->plain($producer));
            $this->assertStringContainsString($sentence, $this->plain($producerMail));
        }
        foreach ([...$absent, 'frais de service'] as $sentence) {
            $this->assertStringNotContainsString($sentence, $this->plain($producer.$producerMail));
        }

        $face = $this->soleNotification($this->faceUser, 'ugc_dispute_resolved')->data['message'];
        $faceMail = $this->soleEmail($this->faceUser, 'Un administrateur a donné raison à Nala Cosmétiques');
        $this->assertStringStartsWith('Un administrateur a donné raison à Nala Cosmétiques', $face);
        $this->assertStringContainsString('Le booking est clos', $face);
        $this->assertStringContainsString(self::NOTE, $face);
        $this->assertStringNotContainsString('F CFA', $this->plain($face.$faceMail));
        $this->assertNowhere('plastique rose');
    }

    public function test_money_already_returned_by_a_suspension_is_not_announced_as_a_new_credit(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $deal->escrowTransaction()->update(['status' => EscrowStatus::Refunded->value, 'refunded_at' => now()->subDay()]);
        $dispute = $this->makeDispute($deal);

        $this->resolve($dispute, 'favor_producer', 0)->assertOk();

        $text = $this->plain($this->soleNotification($this->producerUser, 'ugc_dispute_resolved')->data['message']);
        $this->assertStringContainsString('Les 36 000 F CFA vous avaient déjà été rendus.', $text);
        $this->assertStringContainsString('WeAct garde 8 000 F CFA sur les 44 000 F CFA payés.', $text);
        $this->assertStringNotContainsString('crédité', $text);
        $this->assertDoesNotMatchRegularExpression('/(?<!\d )\b0 F CFA/', $text);
    }

    public function test_a_closed_product_only_mission_says_why_no_commission_is_returned(): void
    {
        $deal = $this->makeReceivedDeal('product_mission');
        $deal->mission->update(['date_limite_candidature' => '2099-12-20']);

        $this->resolve($this->makeDispute($deal), 'favor_producer', 0)->assertOk();

        $text = $this->plain($this->soleNotification($this->producerUser, 'ugc_dispute_resolved')->data['message']);
        $this->assertStringContainsString('La commission de la mission couvre toutes les places, elle n\'est donc pas rendue.', $text);
        $this->assertStringContainsString('La place est rouverte aux candidatures jusqu\'au 20 décembre 2099.', $text);
        $this->assertStringNotContainsString('F CFA', $text);
        $this->assertStringContainsString('Le deal est clos', $this->soleNotification($this->faceUser, 'ugc_dispute_resolved')->data['message']);
    }

    public function test_a_closed_paid_mission_tells_the_amount_to_the_producer(): void
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $deal->mission->update(['date_limite_candidature' => now()->subDay()]);

        $this->resolve($this->makeDispute($deal), 'favor_producer', 36000)->assertOk();

        $text = $this->plain($this->soleNotification($this->producerUser, 'ugc_dispute_resolved')->data['message']);
        $this->assertStringContainsString('36 000 F CFA ont été crédités sur votre portefeuille.', $text);
        $this->assertStringContainsString('WeAct garde 8 000 F CFA sur les 44 000 F CFA payés.', $text);
        $this->assertStringNotContainsString('rouverte', $text);
        $this->assertStringNotContainsString('place', $this->soleNotification($this->faceUser, 'ugc_dispute_resolved')->data['message']);
    }

    /** La décision tombe sur un deal déjà terminé : elle s'enregistre, rien d'autre ne change. */
    public function test_a_decision_on_an_ended_deal_promises_nothing(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', ['tunnel_status' => UgcTunnelStatus::Completed]);
        $deal->update(['status' => BookingStatus::Completed]);
        $dispute = $this->makeDispute($deal);

        $this->resolve($dispute, 'favor_producer')->assertOk();

        foreach ([$this->producerUser, $this->faceUser] as $user) {
            $text = $this->soleNotification($user, 'ugc_dispute_resolved')->data['message'];
            $this->assertStringContainsString("Le deal était déjà terminé\u{00A0}: rien ne change.", $text);
            $this->assertStringNotContainsString('est clos', $text);
        }
    }

    /** Face suspendue pendant le litige : lui donner raison ne relance pas le deal. */
    public function test_a_decision_for_a_suspended_face_does_not_say_the_deal_continues(): void
    {
        $dispute = $this->makeDispute($this->makeReceivedDeal('paid_booking', ['tunnel_status' => UgcTunnelStatus::Suspended]));

        $this->resolve($dispute, 'favor_face')->assertOk();

        foreach ([$this->producerUser, $this->faceUser] as $user) {
            $text = $this->soleNotification($user, 'ugc_dispute_resolved')->data['message'];
            $this->assertStringContainsString('Le deal reste suspendu', $text);
            $this->assertStringNotContainsString('continue', $text);
            $this->assertStringNotContainsString('valider la vidéo', $text);
        }
    }

    /** @return iterable<string, array{0: string, 1: UgcTunnelStatus, 2: int}> */
    public static function dealsWithoutARunningDeadline(): iterable
    {
        foreach (['paid_booking', 'paid_mission'] as $form) {
            yield "{$form}, vidéo déjà envoyée" => [$form, UgcTunnelStatus::UnboxingInReview, 2];
            yield "{$form}, délai dépassé" => [$form, UgcTunnelStatus::Received, 30];
        }
    }

    /** La Face n'a plus rien à envoyer à temps : aucun message ne lui parle de délais. Le push reprend le texte de l'app. */
    #[DataProvider('dealsWithoutARunningDeadline')]
    public function test_without_a_running_deadline_no_message_mentions_one(string $form, UgcTunnelStatus $status, int $receivedDaysAgo): void
    {
        $deal = $this->makeReceivedDeal($form, ['tunnel_status' => $status, 'recu_le' => now()->subDays($receivedDaysAgo)]);
        $dispute = $this->makeDispute($deal);

        UgcDisputeOpened::dispatch($dispute);
        $dispute->update(['status' => UgcDisputeStatus::Withdrawn, 'withdrawn_at' => now()]);
        UgcDisputeWithdrawn::dispatch($dispute);
        $dispute->update(['status' => UgcDisputeStatus::Resolved, 'outcome' => DisputeResolutionOutcome::FavorFace, 'admin_note' => self::NOTE, 'resolved_at' => now()]);
        UgcDisputeResolved::dispatch($dispute);

        $messages = Notification::query()->where('user_id', $this->faceUser->id)->get()->pluck('data.message');
        $this->assertCount(3, $messages);
        $mails = Mail::queued(UgcDisputeMail::class, fn (UgcDisputeMail $mail): bool => $mail->hasTo($this->faceUser->email));
        $this->assertCount(3, $mails);
        foreach ([...$messages, ...$mails->map(fn (UgcDisputeMail $mail): string => html_entity_decode($mail->render(), ENT_QUOTES))] as $text) {
            $this->assertStringNotContainsString('délais', $text);
            $this->assertStringNotContainsString('à temps', $text);
        }
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_withdrawal_reminds_a_running_deadline(string $form): void
    {
        $dispute = $this->makeDispute($this->makeReceivedDeal($form));

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw")->assertOk();

        $this->assertStringEndsWith('Vos délais restent les mêmes.', $this->soleNotification($this->faceUser, 'ugc_dispute_withdrawn')->data['message']);
    }

    public function test_a_product_declared_not_received_closes_the_deal_for_both(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', ['recu_le' => null]);
        $dispute = $this->closeForProducer($deal, refunded: 36000, type: UgcDisputeType::ProductNotReceived, outcome: DisputeResolutionOutcome::FavorFace);

        UgcDisputeResolved::dispatch($dispute);

        $face = $this->soleNotification($this->faceUser, 'ugc_dispute_resolved')->data['message'];
        $this->assertStringStartsWith('Un administrateur vous a donné raison', $face);
        $this->assertStringContainsString('Le booking est clos. Vous n\'avez pas de vidéo à envoyer.', $face);
        $this->assertStringNotContainsString('F CFA', $this->plain($face));
        $producer = $this->soleNotification($this->producerUser, 'ugc_dispute_resolved')->data['message'];
        $this->assertStringStartsWith('Un administrateur a donné raison à Aïcha Dossou', $producer);
        $this->assertStringContainsString('36 000 F CFA ont été crédités', $this->plain($producer));
    }

    public function test_a_reception_recorded_by_the_admin_gives_both_the_new_deadline(): void
    {
        $this->travelTo('2026-12-14 09:20:00');
        $deal = $this->makeReceivedDeal('paid_booking', ['recu_le' => now()]);
        $dispute = $this->makeDispute($deal, UgcDisputeType::ProductNotReceived, [
            'status' => UgcDisputeStatus::Resolved, 'outcome' => DisputeResolutionOutcome::FavorProducer,
            'admin_note' => self::NOTE, 'resolved_at' => now(), 'refunded_amount' => 0,
        ]);

        UgcDisputeResolved::dispatch($dispute);

        $face = $this->soleNotification($this->faceUser, 'ugc_dispute_resolved')->data['message'];
        $this->assertStringStartsWith('Un administrateur a enregistré la réception de « Coffret karité ».', $face);
        $this->assertStringContainsString('vidéo Unboxing avant le 21 décembre 2026 à 10:20', $face);
        $producer = $this->soleNotification($this->producerUser, 'ugc_dispute_resolved')->data['message'];
        $this->assertStringStartsWith('Un administrateur vous a donné raison', $producer);
        $this->assertStringContainsString('Aïcha Dossou a jusqu\'au 21 décembre 2026 à 10:20', $producer);
    }

    // --- Push, pannes, pages ouvertes ---

    public function test_the_push_goes_to_the_same_person_with_the_deal_link_and_without_the_message(): void
    {
        config(['webpush.vapid.public_key' => 'public-key-test', 'webpush.vapid.private_key' => 'private-key-test']);
        PushNotifications::fake();
        $this->faceUser->updatePushSubscription('https://fcm.googleapis.com/fcm/send/f', 'k', 'a');
        $this->producerUser->updatePushSubscription('https://fcm.googleapis.com/fcm/send/p', 'k', 'a');
        $deal = $this->makeReceivedDeal('paid_booking');

        $this->contest($deal)->assertCreated();

        PushNotifications::assertSentTo($this->faceUser, WebPushNotification::class, function (WebPushNotification $push) use ($deal): bool {
            $payload = serialize($push);

            return str_contains($payload, 'Nala Cosmétiques conteste la réception')
                && str_contains($payload, $this->facePath($deal))
                && ! str_contains($payload, 'plastique rose');
        });
        PushNotifications::assertNotSentTo($this->producerUser, WebPushNotification::class);

        $this->resolve($deal->ugcDisputes()->sole(), 'favor_face')->assertOk();
        PushNotifications::assertSentTo($this->producerUser, WebPushNotification::class);
        PushNotifications::assertSentToTimes($this->faceUser, WebPushNotification::class, 2);
    }

    public function test_one_failed_in_app_notification_stops_neither_the_other_party_nor_the_emails(): void
    {
        $log = Log::spy();
        $dispute = $this->makeDispute($this->makeReceivedDeal('paid_booking'));
        Notification::creating(function (Notification $notification): void {
            if ($notification->user_id === $this->producerUser->id) {
                throw new \RuntimeException('base indisponible');
            }
        });

        $this->resolve($dispute, 'favor_face')->assertOk();

        $this->soleNotification($this->faceUser, 'ugc_dispute_resolved');
        $this->assertSame(0, $this->notificationCount($this->producerUser));
        $this->soleEmail($this->faceUser, 'Un administrateur vous a donné raison');
        $this->soleEmail($this->producerUser, 'Un administrateur a donné raison à Aïcha Dossou');
        $log->shouldHaveReceived('warning', ['UGC dispute notification failed', \Mockery::type('array')])->once();
    }

    public function test_failed_emails_stop_neither_the_notifications_nor_the_live_refresh(): void
    {
        Event::fake([BookingStatusChanged::class]);
        $log = Log::spy();
        $dispute = $this->makeDispute($this->makeReceivedDeal('paid_booking'));
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('file indisponible'));

        $this->resolve($dispute, 'favor_face')->assertOk();

        $this->soleNotification($this->faceUser, 'ugc_dispute_resolved');
        $this->soleNotification($this->producerUser, 'ugc_dispute_resolved');
        Event::assertDispatchedTimes(BookingStatusChanged::class, 1);
        $log->shouldHaveReceived('warning', ['UGC dispute email failed', \Mockery::type('array')])->twice();
    }

    public function test_opening_and_withdrawing_refresh_the_open_booking_pages(): void
    {
        Event::fake([BookingStatusChanged::class]);
        $deal = $this->makeReceivedDeal('paid_booking');

        $this->contest($deal)->assertCreated();
        Event::assertDispatchedTimes(BookingStatusChanged::class, 1);

        $this->postJson("/api/v1/producer/disputes/{$deal->ugcDisputes()->sole()->uuid}/withdraw")->assertOk();
        Event::assertDispatchedTimes(BookingStatusChanged::class, 2);
        Event::assertDispatched(BookingStatusChanged::class, fn (BookingStatusChanged $e): bool => $e->booking->id === $deal->id);
    }

    public function test_a_dispute_on_a_mission_refreshes_no_booking_page(): void
    {
        Event::fake([BookingStatusChanged::class]);

        $this->contest($this->makeReceivedDeal('paid_mission'))->assertCreated();

        Event::assertNotDispatched(BookingStatusChanged::class);
    }

    // --- Aides ---

    private function contest(Booking|Candidature $deal): TestResponse
    {
        $kind = $deal instanceof Booking ? 'bookings' : 'candidatures';

        return $this->actingAs($this->producerUser)->postJson("/api/v1/producer/{$kind}/{$deal->uuid}/disputes", [
            'reason' => 'different_product',
            'message' => self::MESSAGE,
        ]);
    }

    private function resolve(UgcDispute $dispute, string $outcome, int $expectedRefund = 0): TestResponse
    {
        return $this->actingAs(Admin::factory()->create(['role' => AdminRole::Admin]))
            ->postJson("/api/v1/admin/ugc/disputes/{$dispute->uuid}/resolve", [
                'outcome' => $outcome, 'notes' => self::NOTE, 'expected_refund' => $expectedRefund,
            ]);
    }

    /** Deal clos par litige, tel que la décision le laisse en base. */
    private function closeForProducer(
        Booking|Candidature $deal,
        int $refunded,
        UgcDisputeType $type = UgcDisputeType::ReceptionContested,
        DisputeResolutionOutcome $outcome = DisputeResolutionOutcome::FavorProducer,
    ): UgcDispute {
        $deal->shipment()->update(['tunnel_status' => UgcTunnelStatus::ClosedByDispute]);
        if ($deal instanceof Booking) {
            $deal->update(['status' => BookingStatus::CancelledByFace]);
            $deal->escrowTransaction()->update(['status' => EscrowStatus::Refunded->value, 'refunded_at' => now()]);
        } else {
            $deal->update(['status' => CandidatureStatus::Cancelled]);
            $deal->paymentEntry()->update(['escrow_status' => EscrowStatus::Refunded->value, 'refunded_at' => now()]);
        }

        return $this->makeDispute($deal, $type, [
            'status' => UgcDisputeStatus::Resolved, 'outcome' => $outcome, 'admin_note' => self::NOTE,
            'resolved_at' => now(), 'refunded_amount' => $refunded,
        ]);
    }

    private function soleNotification(User $user, string $type): Notification
    {
        $notification = Notification::query()->where('user_id', $user->id)->whereLike('type', 'ugc_%')
            ->when($type === 'ugc_dispute_resolved', fn ($query) => $query->where('type', $type))->sole();
        $this->assertSame($type, $notification->type);

        return $notification;
    }

    private function notificationCount(User $user): int
    {
        return Notification::query()->where('user_id', $user->id)->count();
    }

    /** Un seul e-mail de litige pour cette personne ; renvoie son HTML. */
    private function soleEmail(User $user, string $subject): string
    {
        $mails = Mail::queued(UgcDisputeMail::class, fn (UgcDisputeMail $mail): bool => $mail->hasTo($user->email));
        $this->assertCount(1, $mails);
        $mail = $mails->first();
        $this->assertSame($subject, $mail->envelope()->subject);
        $html = $mail->render();
        $this->assertStringNotContainsString('—', $html);

        return html_entity_decode($html, ENT_QUOTES);
    }

    private function assertNoEmailFor(User $user): void
    {
        Mail::assertNotQueued(UgcDisputeMail::class, fn (UgcDisputeMail $mail): bool => $mail->hasTo($user->email));
    }

    private function assertNowhere(string $secret): void
    {
        $this->assertStringNotContainsString($secret, Notification::query()->get()->map(fn (Notification $n) => json_encode($n->data, JSON_UNESCAPED_UNICODE))->implode("\n"));
        Mail::queued(UgcDisputeMail::class)->each(
            fn (UgcDisputeMail $mail) => $this->assertStringNotContainsString($secret, $mail->render().serialize($mail)),
        );
    }

    private function facePath(Booking|Candidature $deal): string
    {
        return $deal instanceof Booking
            ? "/face/bookings/{$deal->uuid}#litige-ugc"
            : "/face/missions/{$deal->mission->uuid}#litige-ugc-{$deal->uuid}";
    }

    private function producerPath(Booking|Candidature $deal): string
    {
        return $deal instanceof Booking
            ? "/producer/bookings/{$deal->uuid}#litige-ugc"
            : "/producer/missions/{$deal->mission->uuid}?tab=candidatures#litige-ugc-{$deal->uuid}";
    }

    /** Espaces insécables des montants ramenés à des espaces simples. */
    private function plain(string $text): string
    {
        return str_replace(["\u{202F}", "\u{00A0}"], ' ', $text);
    }
}
