<?php

namespace App\Providers;

use App\Logging\CriticalLogAlerter;
use App\Mail\OutageAwareMailManager;
use App\Mail\SkipMailToDeletedAccounts;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\PersonalAccessToken;
use App\Observers\MissionObserver;
use App\Observers\NotificationObserver;
use App\Services\Mail\CurrentQueueJob;
use App\Support\DeadlockRetryingRateLimiter;
use Carbon\Carbon;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Enveloppe chaque transport d'e-mail réel pour détecter les pannes d'envoi (alerte web push admin).
        $this->app->extend('mail.manager', fn ($manager, $app) => new OutageAwareMailManager($app));

        $this->app->singleton(CurrentQueueJob::class);

        // Limite de débit : réessaie sur interblocage MySQL au lieu de répondre 500.
        // `extend` et non `singleton` : le fournisseur de cache du framework est différé et
        // relierait la classe par-dessus une liaison posée ici.
        $this->app->extend(CacheRateLimiter::class, fn ($limiter, $app) => new DeadlockRetryingRateLimiter(
            $app->make('cache')->driver($app['config']->get('cache.limiter'))
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Block destructive database commands (migrate:fresh, migrate:refresh, db:wipe)
        // everywhere except the testing env — RefreshDatabase needs them on weact_test.
        // Blocks accidental wipes of the dev `weact` database from a stray `artisan migrate:fresh`.
        DB::prohibitDestructiveCommands(
            ! $this->app->environment('testing')
        );

        // Custom token model: last_used_at is persisted at most once a minute.
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Broadcast NotificationCreated event whenever a notification is persisted
        Notification::observe(NotificationObserver::class);

        // First publication of a mission : published_at + MissionPublished (new-mission push/mail).
        Mission::observe(MissionObserver::class);

        // Alertes e-mail admin sur logs critical/alert/emergency (no-op si ADMIN_ALERT_EMAILS vide).
        // Enregistrement explicite : après un déploiement, rafraîchir le cache d'événements (event:cache).
        Event::listen(MessageLogged::class, [CriticalLogAlerter::class, 'handle']);

        // Aucun e-mail vers l'adresse neutralisée d'un compte supprimé.
        Event::listen(MessageSending::class, [SkipMailToDeletedAccounts::class, 'handle']);

        // Job en cours : permet de reconnaître un même e-mail réessayé par la file (MailOutageTracker).
        Event::listen(JobProcessing::class, [CurrentQueueJob::class, 'started']);
        Event::listen(JobAttempted::class, [CurrentQueueJob::class, 'ended']);

        // Set Carbon locale globally for French date formatting
        Carbon::setLocale('fr');

        // Rate limiter for upload routes — keyed by authenticated user ID, not IP
        RateLimiter::for('uploads', function (Request $request) {
            return Limit::perMinute(20)->by($request->user()?->id ?: $request->ip());
        });

        // Envoi de code de signature : 10/min par utilisateur, compteur propre à cette route
        RateLimiter::for('signature-code', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
        });

        // Rate limiter for polling routes — generous limit keyed by user ID to avoid false throttling
        RateLimiter::for('polling', function (Request $request) {
            return Limit::perMinute(120)->by($request->user()?->id ?: $request->ip());
        });

        // Rate limiter for authenticated SPA read endpoints.
        // The UI mounts multiple independent sections in parallel, so 60/min is too tight
        // for profile and dashboard pages despite being harmless read traffic.
        RateLimiter::for('ui-read', function (Request $request) {
            return Limit::perMinute(240)->by($request->user()?->id ?: $request->ip());
        });

        // Rate limiter for withdrawal — 5 attempts per 10 minutes per user
        RateLimiter::for('withdrawals', function (Request $request) {
            return Limit::perMinutes(10, 5)
                ->by($request->user()?->id ?: $request->ip())
                ->response(function () {
                    return response()->json([
                        'message' => 'Trop de tentatives de retrait. Veuillez réessayer dans quelques minutes.',
                    ], 429);
                });
        });

        $this->registerSecurityRateLimiters();
    }

    /**
     * Named limiters for the security-relevant endpoints.
     *
     * An inline `throttle:X,Y` keys on user-id/IP only, so every inline limit on
     * the same principal shares ONE counter regardless of route (public browsing
     * ate the register/forgot-password allowance, a `throttle:60,1` request
     * shortened the 10-minute password-change window). A named limiter's key is
     * prefixed by its name, giving each purpose its own bucket.
     */
    private function registerSecurityRateLimiters(): void
    {
        $byIp = fn (Request $request): string => (string) $request->ip();
        // Authenticated user routes (admins are refused there by `api.token`).
        $byUserOrIp = fn (Request $request): string => (string) ($request->user()?->id ?: $request->ip());

        // Coarse per-IP backstop vs password spraying; the per-account limit lives in LoginController.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(30)->by($byIp($request)));
        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(5)->by($byIp($request)));
        RateLimiter::for('forgot-password', fn (Request $request) => Limit::perMinute(5)->by($byIp($request)));
        RateLimiter::for('reset-password', fn (Request $request) => Limit::perMinute(5)->by($byIp($request)));
        RateLimiter::for('email-verification-resend', fn (Request $request) => Limit::perMinute(1)->by($byUserOrIp($request)));
        RateLimiter::for('email-change', fn (Request $request) => Limit::perMinutes(10, 3)->by($byUserOrIp($request)));
        RateLimiter::for('password-change', fn (Request $request) => Limit::perMinutes(10, 5)->by($byUserOrIp($request)));

        // Signed public links (verify email / confirm email change): one bucket per route and IP.
        RateLimiter::for('email-link', fn (Request $request) => Limit::perMinute(10)
            ->by(($request->route()?->getName() ?? 'email-link').'|'.$request->ip()));

        // Admin surface: per-IP backstops; the per-account limit lives in AdminAuthThrottle.
        RateLimiter::for('admin-login', fn (Request $request) => Limit::perMinute(5)->by($byIp($request)));
        RateLimiter::for('admin-two-factor', fn (Request $request) => Limit::perMinute(10)->by($byIp($request)));
        RateLimiter::for('admin-forgot-password', fn (Request $request) => Limit::perMinute(5)->by($byIp($request)));
        RateLimiter::for('admin-reset-password', fn (Request $request) => Limit::perMinute(5)->by($byIp($request)));
    }
}
