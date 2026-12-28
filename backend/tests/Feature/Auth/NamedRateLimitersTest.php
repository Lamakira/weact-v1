<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\Admin;
use App\Models\Face;
use App\Models\User;
use App\Support\DeadlockRetryingRateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Security-relevant throttles use NAMED limiters keyed per purpose : an inline
 * `throttle:X,Y` shares one counter per user/IP across every route.
 */
class NamedRateLimitersTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return list<string>
     */
    private function middlewareOf(string $routeName): array
    {
        $route = Route::getRoutes()->getByName($routeName);
        $this->assertNotNull($route, "Route {$routeName} missing");

        return $route->gatherMiddleware();
    }

    public function test_security_routes_use_named_limiters_not_inline_counters(): void
    {
        $expected = [
            'auth.login' => 'throttle:login',
            'auth.register.face' => 'throttle:register',
            'auth.register.producer' => 'throttle:register',
            'auth.forgot-password' => 'throttle:forgot-password',
            'auth.reset-password' => 'throttle:reset-password',
            'verification.send' => 'throttle:email-verification-resend',
            'verification.verify' => 'throttle:email-link',
            'email-change.request' => 'throttle:email-change',
            'email-change.confirm' => 'throttle:email-link',
            'password.update' => 'throttle:password-change',
            'admin.login' => 'throttle:admin-login',
            'admin.login.two-factor' => 'throttle:admin-two-factor',
            'admin.forgot-password' => 'throttle:admin-forgot-password',
            'admin.reset-password' => 'throttle:admin-reset-password',
        ];

        foreach ($expected as $routeName => $middleware) {
            $this->assertContains($middleware, $this->middlewareOf($routeName), $routeName);
        }
    }

    public function test_public_browsing_does_not_consume_the_register_allowance(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->getJson('/api/v1/auth/registration-status')->assertOk();
            $this->getJson('/api/v1/public/faces')->assertSuccessful();
        }

        // 5/min register allowance is intact (invalid payload => 422, never 429).
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/register/face', [])->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/register/face', [])->assertStatus(429);
    }

    /** Une petite limite au compteur commun est épuisée par les pages ouvertes juste avant. */
    public function test_small_inline_limits_have_their_own_counter(): void
    {
        $shared = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && preg_match('/^throttle:(\d+),\d+$/', $middleware, $found) && (int) $found[1] < 30) {
                    $shared[] = implode('|', $route->methods()).' '.$route->uri()." ({$middleware})";
                }
            }
        }

        $this->assertSame([], $shared, 'Ajouter un troisième paramètre : throttle:5,60,nom-du-compteur');
    }

    public function test_opening_pages_does_not_stop_someone_from_deleting_their_account(): void
    {
        $user = User::factory()->create(['userable_type' => Face::class, 'userable_id' => Face::factory()->create()->id]);
        for ($i = 0; $i < 12; $i++) {
            $this->actingAs($user)->getJson('/api/v1/wallet')->assertOk();
        }

        $this->actingAs($user)->deleteJson('/api/v1/user/account', ['password' => 'password'])->assertOk();
    }

    public function test_public_browsing_does_not_consume_the_contact_allowance(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->getJson('/api/v1/public/faces')->assertSuccessful();
        }

        $this->postJson('/api/v1/public/contact', [])->assertStatus(422);
    }

    public function test_login_and_register_counters_are_isolated(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/register/producer', [])->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/register/producer', [])->assertStatus(429);

        // Register exhausted, login (same IP) is unaffected.
        $this->postJson('/api/v1/auth/login', ['email' => 'a@test.com', 'password' => 'x'])
            ->assertStatus(401);
    }

    public function test_register_face_and_producer_share_one_register_bucket_but_not_forgot_password(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/register/face', [])->assertStatus(422);
        }

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'a@test.com'])->assertOk();
    }

    public function test_generic_throttled_requests_do_not_shorten_the_password_change_window(): void
    {
        $user = User::factory()->create(['password' => 'OldPassw0rd!']);
        $headers = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken];

        // Burn a lot of unrelated `throttle:60,1` traffic for this user.
        for ($i = 0; $i < 10; $i++) {
            $this->getJson('/api/v1/me/notifications', $headers)->assertOk();
        }

        // The password-change budget (5 / 10 min) is still whole.
        for ($i = 0; $i < 5; $i++) {
            $this->putJson('/api/v1/password', [
                'current_password' => 'wrong',
                'password' => 'NewPassw0rd!2026',
                'password_confirmation' => 'NewPassw0rd!2026',
            ], $headers)->assertStatus(422);
        }
        $this->putJson('/api/v1/password', [], $headers)->assertStatus(429);
    }

    public function test_admin_login_ip_limiter_is_independent_from_admin_forgot_password(): void
    {
        Admin::factory()->withoutTwoFactor()->create(['email' => 'admin@test.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/admin/login', ['email' => "ghost{$i}@test.com", 'password' => 'bad'])
                ->assertStatus(401);
        }
        $this->postJson('/api/v1/admin/login', ['email' => 'ghost9@test.com', 'password' => 'bad'])
            ->assertStatus(429);

        $this->postJson('/api/v1/admin/forgot-password', ['email' => 'admin@test.com'])->assertOk();
    }

    public function test_the_rate_limiter_retries_on_database_deadlocks(): void
    {
        $limiter = app(\Illuminate\Cache\RateLimiter::class);

        $this->assertInstanceOf(DeadlockRetryingRateLimiter::class, $limiter);
        $this->assertSame($limiter, RateLimiter::getFacadeRoot());
    }
}
