<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Auth\EmailChangeController;
use App\Http\Controllers\Api\V1\Auth\EmailVerificationController;
use App\Http\Controllers\Api\V1\Auth\ForgotPasswordController;
use App\Http\Controllers\Api\V1\Auth\GoogleAuthController;
use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\LogoutController;
use App\Http\Controllers\Api\V1\Auth\PasswordChangeController;
use App\Http\Controllers\Api\V1\Auth\RegisterFaceController;
use App\Http\Controllers\Api\V1\Auth\RegisterProducerController;
use App\Http\Controllers\Api\V1\Auth\ResetPasswordController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\UserDataController;
use App\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group.
|
*/

Route::prefix('v1')->group(function (): void {
    // Health check endpoint
    Route::get('/health', fn () => response()->json([
        'data' => ['status' => 'ok'],
        'meta' => ['timestamp' => now()->toIso8601String()],
        'message' => 'API is running',
    ]));

    // Authentication routes (public)
    Route::prefix('auth')->group(function (): void {
        Route::get('/registration-status', fn () => response()->json([
            'data' => [
                'enabled' => (bool) config('app.registration_enabled', true),
                // Same probe rather than a second endpoint: both register pages and
                // the login page already fetch this one, and it is already cached.
                'google_enabled' => (bool) config('services.google.enabled', false),
            ],
        ])->header('Cache-Control', 'private, max-age=300'))->name('auth.registration-status');

        Route::post('/register/face', RegisterFaceController::class)
            ->middleware('throttle:register')
            ->name('auth.register.face');

        Route::post('/register/producer', RegisterProducerController::class)
            ->middleware('throttle:register')
            ->name('auth.register.producer');

        Route::post('/login', LoginController::class)
            // Coarse per-IP backstop vs password spraying (30/min, tunable in
            // AppServiceProvider). The per-account limit (5/min) lives in LoginController.
            ->middleware('throttle:login')
            ->name('auth.login');

        Route::post('/forgot-password', ForgotPasswordController::class)
            ->middleware('throttle:forgot-password')
            ->name('auth.forgot-password');

        Route::post('/reset-password', ResetPasswordController::class)
            ->middleware('throttle:reset-password') // parity with forgot-password: bound reset attempts per IP
            ->name('auth.reset-password');

        // Email verification (public - signature validation handled in controller)
        Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
            ->middleware('throttle:email-link')
            ->name('verification.verify');

        // Email change confirmation (public - signature validation handled in controller)
        Route::get('/email/change/confirm/{id}/{hash}', [EmailChangeController::class, 'confirmChange'])
            ->middleware('throttle:email-link')
            ->name('email-change.confirm');

        // Google Sign-In. The callback lives here, not in routes/web.php: it is a
        // top-level browser navigation (no Origin header, so CORS does not apply)
        // that mints no token (it hands the SPA a one-shot code, traded at /exchange)
        // — dragging in the session + VerifyCsrfToken stack would reintroduce exactly
        // what EnsureApiBearerToken exists to bypass. cors.php and statefulApi() are
        // unchanged.
        //
        // `google.enabled` (feature flag, 403 before validation) guards the three JSON
        // endpoints but NOT the callback, which must keep bouncing to the SPA.
        Route::get('/google/redirect', [GoogleAuthController::class, 'redirect'])
            ->middleware(['google.enabled', 'throttle:10,1,google-redirect'])
            ->name('auth.google.redirect');

        Route::get('/google/callback', [GoogleAuthController::class, 'callback'])
            ->middleware('throttle:20,1,google-callback')
            ->name('auth.google.callback');

        // Defence in depth: a 64-char random code is not guessable, this only caps
        // a cache sweep.
        Route::post('/google/exchange', [GoogleAuthController::class, 'exchange'])
            ->middleware(['google.enabled', 'throttle:20,1,google-exchange'])
            ->name('auth.google.exchange');

        Route::post('/google/complete-registration', [GoogleAuthController::class, 'completeRegistration'])
            ->middleware(['google.enabled', 'throttle:5,1,google-registration'])
            ->name('auth.google.complete-registration');
    });

    // Protected routes
    Route::middleware(['auth:sanctum', 'api.token'])->group(function (): void {
        // Note: Explicit token validation is required because Sanctum can use
        // session-based auth which may cache the user across requests.
        // This ensures token validity is checked on each request.
        Route::get('/user', function (Request $request) {
            // api.token already validated the bearer and pinned it on the user.
            $token = $request->user()->currentAccessToken();

            if (! $token instanceof PersonalAccessToken) {
                return response()->json([
                    'error' => [
                        'message' => 'Unauthenticated',
                        'code' => 'UNAUTHENTICATED',
                    ],
                ], Response::HTTP_UNAUTHORIZED);
            }

            $user = $request->user()->loadMissing('userable');

            return UserResource::forOwner($user)->additional([
                'meta' => [],
                'message' => 'Authenticated user retrieved',
            ]);
        });

        // Protected auth routes
        Route::prefix('auth')->group(function (): void {
            Route::post('/logout', LogoutController::class)
                ->name('auth.logout');
        });

        // Email verification routes (authenticated)
        Route::prefix('email')->group(function (): void {
            Route::post('/verification-notification', [EmailVerificationController::class, 'sendVerificationNotification'])
                ->middleware('throttle:email-verification-resend')
                ->name('verification.send');

            Route::get('/verification-status', [EmailVerificationController::class, 'status'])
                ->name('verification.status');

            // Email change routes
            Route::post('/change', [EmailChangeController::class, 'requestChange'])
                ->middleware('throttle:email-change')
                ->name('email-change.request');

            Route::delete('/change', [EmailChangeController::class, 'cancelChange'])
                ->name('email-change.cancel');

            Route::get('/change/status', [EmailChangeController::class, 'status'])
                ->name('email-change.status');
        });

        // Password change route
        Route::put('/password', [PasswordChangeController::class, 'update'])
            ->middleware('throttle:password-change')
            ->name('password.update');

        // User data rights (Art. 437-443 Code du Numerique)
        Route::get('/user/data-export', [UserDataController::class, 'export'])
            ->name('user.data-export');

        Route::delete('/user/account', [UserDataController::class, 'destroy'])
            ->middleware('throttle:5,60,account-deletion')
            ->name('user.account.destroy');

        // Content reporting (Art. 498 Code du Numérique)
        Route::post('/reports', [ReportController::class, 'store'])
            ->middleware('throttle:10,60,reports')
            ->name('reports.store');
    });
});

// Include modular route files
require __DIR__.'/api/admin.php';
require __DIR__.'/api/bookings.php';
require __DIR__.'/api/face.php';
require __DIR__.'/api/image-contract.php';
require __DIR__.'/api/producer.php';
require __DIR__.'/api/public.php';
require __DIR__.'/api/webhooks.php';
