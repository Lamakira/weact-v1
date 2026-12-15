<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\MailOutage;
use App\Notifications\WebPushNotification;
use App\Services\Push\WebPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AdminAlertApiTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/admin-device';

    private Admin $admin;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'webpush.vapid.public_key' => 'public-key-test',
            'webpush.vapid.private_key' => 'private-key-test',
        ]);

        $this->admin = Admin::factory()->create();
        $this->token = $this->admin->createToken('t', ['2fa'])->plainTextToken;
    }

    /**
     * @return array<string, mixed>
     */
    private function body(string $endpoint = self::ENDPOINT): array
    {
        return [
            'endpoint' => $endpoint,
            'keys' => ['p256dh' => 'p256dh-value', 'auth' => 'auth-value'],
            'content_encoding' => 'aes128gcm',
        ];
    }

    public function test_status_is_ok_without_outage(): void
    {
        $this->withToken($this->token)->getJson('/api/v1/admin/alerts/status')
            ->assertOk()
            ->assertExactJson(['data' => [
                'mail' => ['state' => 'ok', 'started_at' => null, 'last_failure_at' => null, 'failure_count' => 0, 'last_error' => null],
                'push' => ['public_key' => 'public-key-test', 'devices_count' => 0],
            ]]);
    }

    public function test_status_reports_a_detected_outage(): void
    {
        $outage = MailOutage::create([
            'started_at' => now()->subHours(2),
            'detected_at' => now()->subHour(),
            'last_failure_at' => now()->subMinutes(5),
            'failure_count' => 7,
            'last_error' => 'Expected response code "250" but got code "554"',
            'open_key' => 1,
        ]);

        $this->withToken($this->token)->getJson('/api/v1/admin/alerts/status')
            ->assertOk()
            ->assertJsonPath('data.mail.state', 'outage')
            ->assertJsonPath('data.mail.failure_count', 7)
            ->assertJsonPath('data.mail.started_at', $outage->started_at->toIso8601String())
            ->assertJsonPath('data.mail.last_failure_at', $outage->last_failure_at->toIso8601String())
            ->assertJsonPath('data.mail.last_error', 'Expected response code "250" but got code "554"');
    }

    public function test_a_streak_not_yet_confirmed_is_reported_as_ok(): void
    {
        MailOutage::create([
            'started_at' => now(),
            'last_failure_at' => now(),
            'failure_count' => 2,
            'open_key' => 1,
        ]);

        $this->withToken($this->token)->getJson('/api/v1/admin/alerts/status')
            ->assertOk()
            ->assertJsonPath('data.mail.state', 'ok')
            ->assertJsonPath('data.mail.failure_count', 0);
    }

    public function test_store_then_status_counts_the_device_then_destroy_removes_it(): void
    {
        $this->withToken($this->token)->postJson('/api/v1/admin/push-subscriptions', $this->body())
            ->assertCreated()
            ->assertJsonPath('message', 'Alertes activées sur cet appareil');

        $this->withToken($this->token)->getJson('/api/v1/admin/alerts/status')
            ->assertJsonPath('data.push.devices_count', 1);

        $this->withToken($this->token)->deleteJson('/api/v1/admin/push-subscriptions', ['endpoint' => self::ENDPOINT])
            ->assertOk()
            ->assertJsonPath('message', 'Alertes désactivées sur cet appareil');

        $this->assertSame(0, $this->admin->pushSubscriptions()->count());
    }

    public function test_store_keeps_at_most_ten_devices(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->withToken($this->token)
                ->postJson('/api/v1/admin/push-subscriptions', $this->body("https://fcm.googleapis.com/fcm/send/d{$i}"))
                ->assertCreated();
        }

        $this->assertSame(10, $this->admin->pushSubscriptions()->count());
    }

    public function test_store_rejects_a_foreign_endpoint_host(): void
    {
        $this->withToken($this->token)
            ->postJson('/api/v1/admin/push-subscriptions', $this->body('https://evil.example.com/x'))
            ->assertUnprocessable();
    }

    public function test_editor_is_forbidden_everywhere(): void
    {
        $editor = Admin::factory()->editor()->create();
        $token = $editor->createToken('t', ['2fa'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/admin/alerts/status')->assertForbidden();
        $this->withToken($token)->postJson('/api/v1/admin/push-subscriptions', $this->body())->assertForbidden();
        $this->withToken($token)->deleteJson('/api/v1/admin/push-subscriptions', ['endpoint' => self::ENDPOINT])->assertForbidden();
    }

    public function test_unauthenticated_is_rejected(): void
    {
        $this->getJson('/api/v1/admin/alerts/status')->assertUnauthorized();
        $this->postJson('/api/v1/admin/push-subscriptions', $this->body())->assertUnauthorized();
        $this->deleteJson('/api/v1/admin/push-subscriptions', ['endpoint' => self::ENDPOINT])->assertUnauthorized();
    }

    public function test_send_to_admins_reaches_superadmin_and_admin_subscribers_only(): void
    {
        Notification::fake();

        $superAdmin = Admin::factory()->superAdmin()->create();
        $editor = Admin::factory()->editor()->create();
        $withoutDevice = Admin::factory()->create();
        foreach ([$superAdmin, $this->admin, $editor] as $i => $subscriber) {
            $subscriber->updatePushSubscription("https://fcm.googleapis.com/fcm/send/s{$i}", 'k', 'a');
        }

        app(WebPushService::class)->sendToAdmins([
            'title' => 'T', 'body' => 'B', 'url' => '/admin/security', 'tag' => 'mail-outage', 'ttl' => 86400,
        ]);

        Notification::assertSentTo($superAdmin, WebPushNotification::class);
        Notification::assertSentTo($this->admin, WebPushNotification::class);
        Notification::assertNotSentTo($editor, WebPushNotification::class);
        Notification::assertNotSentTo($withoutDevice, WebPushNotification::class);
    }

    public function test_send_to_admins_is_a_noop_when_push_is_disabled(): void
    {
        Notification::fake();
        config(['webpush.vapid.public_key' => null, 'webpush.vapid.private_key' => null]);
        $this->admin->updatePushSubscription(self::ENDPOINT, 'k', 'a');

        app(WebPushService::class)->sendToAdmins(['title' => 'T', 'body' => 'B', 'url' => '/', 'tag' => 't', 'ttl' => 1]);

        Notification::assertNothingSent();
    }

    public function test_deleting_an_admin_deletes_their_push_subscriptions(): void
    {
        $other = Admin::factory()->create();
        $this->admin->updatePushSubscription(self::ENDPOINT, 'k', 'a');
        $other->updatePushSubscription('https://fcm.googleapis.com/fcm/send/other', 'k', 'a');

        $this->admin->delete();

        $this->assertSame(0, $this->admin->pushSubscriptions()->count());
        $this->assertSame(1, $other->pushSubscriptions()->count());
    }
}
