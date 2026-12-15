<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\AdminRole;
use App\Jobs\SendAdminWebPush;
use App\Mail\AdminUgcDisputeOpenedMail;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Notifications\WebPushNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Push aux admins abonnés à l'ouverture d'un litige UGC (#276).
 */
class UgcDisputeAdminPushTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const MESSAGE = 'Le coffret reçu est en plastique rose.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDisputeParties();
        config(['alerts.critical.recipients' => ['afi@weact.test']]);
    }

    #[DataProvider('ugcDealForms')]
    public function test_opening_a_dispute_pushes_type_and_parties_without_the_message(string $form): void
    {
        Queue::fake();
        $deal = $this->makeReceivedDeal($form);

        $this->contest($deal)->assertCreated();
        $uuid = $deal->ugcDisputes()->sole()->uuid;

        Queue::assertPushed(SendAdminWebPush::class, 1);
        Queue::assertPushed(SendAdminWebPush::class, function (SendAdminWebPush $job) use ($uuid): bool {
            $this->assertSame("Litige UGC\u{00A0}: Réception contestée", $job->payload['title']);
            $this->assertStringContainsString('Nala Cosmétiques', $job->payload['body']);
            $this->assertStringContainsString('Aïcha Dossou', $job->payload['body']);
            $this->assertSame("/admin/ugc/disputes?litige={$uuid}", $job->payload['url']);
            $this->assertSame("ugc-dispute:{$uuid}", $job->payload['tag']);
            $this->assertStringNotContainsString('plastique rose', serialize($job->payload));

            return true;
        });
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_product_not_received_is_pushed_the_same_way(string $form): void
    {
        Queue::fake();
        $deal = $this->makeShippedDeal($form);

        $this->reportNotReceived($deal, 'Le colis en plastique rose est introuvable.')->assertCreated();

        Queue::assertPushed(SendAdminWebPush::class, 1);
        Queue::assertPushed(SendAdminWebPush::class, function (SendAdminWebPush $job): bool {
            $this->assertSame("Litige UGC\u{00A0}: Produit non reçu", $job->payload['title']);
            $this->assertStringContainsString('Aïcha Dossou', $job->payload['body']);
            $this->assertStringNotContainsString('plastique rose', serialize($job->payload));

            return true;
        });
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_party_without_a_name_is_called_by_its_role(string $form): void
    {
        Queue::fake();
        $this->eraseDisputePartyNames();

        $this->contest($this->makeReceivedDeal($form))->assertCreated();

        Queue::assertPushed(SendAdminWebPush::class, fn (SendAdminWebPush $job): bool => $job->payload['body'] === 'Le Producteur et la Face');
    }

    public function test_two_disputes_get_two_distinct_tags_so_one_push_never_replaces_the_other(): void
    {
        Queue::fake();
        $this->contest($this->makeReceivedDeal('paid_booking'))->assertCreated();
        $this->contest($this->makeReceivedDeal('paid_mission'))->assertCreated();

        $tags = [];
        Queue::assertPushed(SendAdminWebPush::class, function (SendAdminWebPush $job) use (&$tags): bool {
            $tags[] = $job->payload['tag'];

            return true;
        });
        $this->assertCount(2, array_unique($tags));
    }

    public function test_only_subscribed_admins_and_admin_roles_receive_it_not_the_editor(): void
    {
        config(['webpush.vapid.public_key' => 'public-key-test', 'webpush.vapid.private_key' => 'private-key-test']);
        Notification::fake();
        $admin = Admin::factory()->create(['role' => AdminRole::Admin]);
        $editor = Admin::factory()->create(['role' => AdminRole::Editor]);
        $admin->updatePushSubscription('https://fcm.googleapis.com/fcm/send/a', 'k', 'a');
        $editor->updatePushSubscription('https://fcm.googleapis.com/fcm/send/e', 'k', 'a');

        $this->contest($this->makeReceivedDeal('paid_booking'))->assertCreated();

        Notification::assertSentTo($admin, WebPushNotification::class);
        Notification::assertNotSentTo($editor, WebPushNotification::class);
    }

    public function test_a_push_failure_is_logged_as_warning_and_cancels_neither_the_dispute_nor_the_email(): void
    {
        Mail::fake();
        $log = Log::spy();
        $this->app->instance('queue', \Mockery::mock($this->app->make('queue'), function ($mock): void {
            $mock->shouldReceive('connection')->andThrow(new \RuntimeException('file indisponible'));
        }));

        $this->contest($this->makeReceivedDeal('paid_booking'))->assertCreated();

        $this->assertDatabaseCount('ugc_disputes', 1);
        Mail::assertQueued(AdminUgcDisputeOpenedMail::class, 1);
        $log->shouldHaveReceived('warning', ['Admin UGC dispute push dispatch failed', \Mockery::type('array')]);
    }

    private function contest(Booking|Candidature $deal): TestResponse
    {
        $kind = $deal instanceof Booking ? 'bookings' : 'candidatures';

        return $this->actingAs($this->producerUser)->postJson("/api/v1/producer/{$kind}/{$deal->uuid}/disputes", [
            'reason' => 'different_product',
            'message' => self::MESSAGE,
        ]);
    }
}
