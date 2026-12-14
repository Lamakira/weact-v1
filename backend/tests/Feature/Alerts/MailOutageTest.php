<?php

declare(strict_types=1);

namespace Tests\Feature\Alerts;

use App\Jobs\SendAdminWebPush;
use App\Mail\SignatureCodeMail;
use App\Mail\Transport\OutageReportingTransport;
use App\Models\MailOutage;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use App\Services\Mail\MailOutageTracker;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;
use Throwable;

class MailOutageTest extends TestCase
{
    use RefreshDatabase;

    private const REFUSAL = 'Expected response code "250" but got code "554", with message "554 5.7.1 Outbound sending is disabled for this account".';

    private MailOutageTracker $tracker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tracker = app(MailOutageTracker::class);
    }

    private function refusal(): UnexpectedResponseException
    {
        return new UnexpectedResponseException(self::REFUSAL, 554);
    }

    private function refuse(int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->tracker->recordFailure($this->refusal());
        }
    }

    public function test_two_refusals_do_not_confirm_an_outage_and_the_third_dispatches_one_push(): void
    {
        Queue::fake();

        $this->refuse(2);

        $this->assertNull($this->tracker->current());
        Queue::assertNotPushed(SendAdminWebPush::class);

        $this->refuse(1);

        $outage = $this->tracker->current();
        $this->assertNotNull($outage);
        $this->assertNotNull($outage->detected_at);
        $this->assertSame(3, $outage->failure_count);
        Queue::assertPushed(SendAdminWebPush::class, 1);

        $this->refuse(1);

        $this->assertSame(4, $outage->fresh()->failure_count);
        Queue::assertPushed(SendAdminWebPush::class, 1);
        $this->assertSame(1, MailOutage::count());
    }

    public function test_a_success_after_two_refusals_deletes_the_streak(): void
    {
        Queue::fake();

        $this->refuse(2);
        $this->tracker->recordSuccess();

        $this->assertSame(0, MailOutage::count());

        $this->refuse(2);
        $this->assertNull($this->tracker->current());

        $this->refuse(1);
        $this->assertNotNull($this->tracker->current());
        Queue::assertPushed(SendAdminWebPush::class, 1);
    }

    public function test_a_success_during_a_detected_outage_resolves_it_and_a_later_outage_gets_a_new_row(): void
    {
        Queue::fake();

        $this->refuse(3);
        $first = MailOutage::first();

        $this->tracker->recordSuccess();

        $first->refresh();
        $this->assertNotNull($first->resolved_at);
        $this->assertNull($first->open_key);
        $this->assertNull($this->tracker->current());
        Queue::assertPushed(SendAdminWebPush::class, 2);
        Queue::assertPushed(SendAdminWebPush::class, fn (SendAdminWebPush $job) => $job->payload['title'] === "Envoi d'e-mails rétabli"
            && $job->payload['url'] === '/admin/security#alertes'
            && $job->payload['tag'] === 'mail-outage');

        $this->refuse(3);

        $this->assertSame(2, MailOutage::count());
        $this->assertNotSame($first->id, $this->tracker->current()?->id);
    }

    public function test_recipient_level_refusals_are_ignored(): void
    {
        Queue::fake();

        // Exactement le message construit par SmtpTransport::doRcptToCommand.
        $rcpt = new UnexpectedResponseException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 User unknown".', 550);

        for ($i = 0; $i < 3; $i++) {
            $this->tracker->recordFailure($rcpt);
        }

        $this->assertSame(0, MailOutage::count());

        // Ne remet pas à zéro une série en cours.
        $this->refuse(2);
        $this->tracker->recordFailure($rcpt);
        $this->assertSame(2, MailOutage::first()->failure_count);
        Queue::assertNotPushed(SendAdminWebPush::class);
    }

    public function test_last_error_never_contains_an_address_and_is_capped(): void
    {
        $this->tracker->recordFailure(new TransportException('Refus pour jean.dupont+test@example.co.uk puis autre@exemple.bj : '.str_repeat('x', 400)));

        $error = MailOutage::first()->last_error;

        $this->assertStringNotContainsString('@', $error);
        $this->assertStringContainsString('[adresse]', $error);
        $this->assertLessThanOrEqual(255, mb_strlen($error));
    }

    public function test_decorator_rethrows_the_same_exception_and_returns_the_inner_sent_message(): void
    {
        $exception = $this->refusal();
        $failing = new class($exception) implements TransportInterface
        {
            public function __construct(private readonly Throwable $e) {}

            public function send(RawMessage $message, $envelope = null): ?SentMessage
            {
                throw $this->e;
            }

            public function __toString(): string
            {
                return 'fail://';
            }
        };

        try {
            (new OutageReportingTransport($failing, $this->tracker))->send(new Email);
            $this->fail('Exception attendue');
        } catch (UnexpectedResponseException $caught) {
            $this->assertSame($exception, $caught);
        }
        $this->assertSame(1, MailOutage::first()->failure_count);

        $sent = new SentMessage((new Email)->from('a@b.test')->to('c@d.test')->text('x'), new \Symfony\Component\Mailer\Envelope(
            new \Symfony\Component\Mime\Address('a@b.test'),
            [new \Symfony\Component\Mime\Address('c@d.test')],
        ));
        $ok = new class($sent) implements TransportInterface
        {
            public function __construct(private readonly SentMessage $sent) {}

            public function send(RawMessage $message, $envelope = null): ?SentMessage
            {
                return $this->sent;
            }

            public function __toString(): string
            {
                return 'ok://';
            }
        };
        $decorator = new OutageReportingTransport($ok, $this->tracker);

        $this->assertSame($sent, $decorator->send(new Email));
        $this->assertSame('ok://', (string) $decorator);
        $this->assertSame(0, MailOutage::count());
    }

    private function useDeadSmtp(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.port' => 1,
            'mail.mailers.smtp.timeout' => 2,
        ]);
        app('mail.manager')->forgetMailers();
    }

    public function test_the_production_smtp_transport_is_wrapped_by_the_manager_extension(): void
    {
        $this->useDeadSmtp();
        $user = User::factory()->create();

        for ($i = 0; $i < 3; $i++) {
            try {
                $user->notify(new VerifyEmailNotification);
            } catch (Throwable) {
                // Attendu : le serveur SMTP est injoignable.
            }
        }

        $this->assertNotNull($this->tracker->current());
        $this->assertSame(3, MailOutage::first()->failure_count);
    }

    public function test_the_after_response_verification_path_is_counted(): void
    {
        $this->useDeadSmtp();
        $user = User::factory()->create();

        for ($i = 0; $i < 3; $i++) {
            $user->sendEmailVerificationNotificationAfterResponse();
            $this->app->terminate();
        }

        $this->assertNotNull($this->tracker->current());
    }

    public function test_a_queued_mailable_on_the_sync_queue_is_counted(): void
    {
        $this->useDeadSmtp();

        for ($i = 0; $i < 3; $i++) {
            try {
                Mail::to('destinataire@example.test')->queue(new SignatureCodeMail('123456', 10, 'Test', false));
            } catch (Throwable) {
                // Attendu : le job synchrone relance l'exception du transport.
            }
        }

        $this->assertNotNull($this->tracker->current());
    }

    public function test_mail_fake_still_works(): void
    {
        Mail::fake();

        Mail::to('x@example.test')->send(new SignatureCodeMail('123456', 10, 'Test', false));

        Mail::assertSent(SignatureCodeMail::class, 1);
        $this->assertSame(0, MailOutage::count());
    }

    public function test_reminder_command_waits_24h_then_sends_once_per_day(): void
    {
        Queue::fake();

        $this->artisan('mail:outage-remind')->assertSuccessful();
        Queue::assertNotPushed(SendAdminWebPush::class);

        $this->refuse(3);
        Queue::assertPushed(SendAdminWebPush::class, 1);

        $this->travel(23)->hours();
        $this->artisan('mail:outage-remind')->assertSuccessful();
        Queue::assertPushed(SendAdminWebPush::class, 1);

        $this->travel(2)->hours();
        $this->artisan('mail:outage-remind')->assertSuccessful();
        Queue::assertPushed(SendAdminWebPush::class, 2);
        Queue::assertPushed(SendAdminWebPush::class, fn (SendAdminWebPush $job) => $job->payload['title'] === "Envoi d'e-mails toujours en panne"
            && str_contains($job->payload['body'], '3 e-mails refusés'));

        $this->travel(10)->hours();
        $this->artisan('mail:outage-remind')->assertSuccessful();
        Queue::assertPushed(SendAdminWebPush::class, 2);

        $this->travel(15)->hours();
        $this->artisan('mail:outage-remind')->assertSuccessful();
        Queue::assertPushed(SendAdminWebPush::class, 3);
    }

    public function test_the_restored_push_states_the_outage_duration_in_french(): void
    {
        Queue::fake();

        $this->refuse(3);
        $this->travel(61)->hours();
        $this->tracker->recordSuccess();

        Queue::assertPushed(SendAdminWebPush::class, fn (SendAdminWebPush $job) => $job->payload['title'] === "Envoi d'e-mails rétabli"
            && str_contains($job->payload['body'], 'La panne a duré 2 jours et 13 heures.'));
    }

    public function test_the_tracker_never_throws(): void
    {
        $this->mock(Dispatcher::class, fn ($mock) => $mock->shouldReceive('dispatch')->andThrow(new RuntimeException('file de jobs indisponible')));

        $this->refuse(3);
        $this->tracker->recordSuccess();

        $this->assertSame(1, MailOutage::count());
        $this->assertNotNull(MailOutage::first()->resolved_at);
    }
}
