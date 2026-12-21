<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Admin\AdminAlertController;
use App\Http\Controllers\Api\V1\Admin\AdminAttendanceDisputeController;
use App\Http\Controllers\Api\V1\Admin\AdminBookingDisputeController;
use App\Http\Controllers\Api\V1\Admin\AdminController;
use App\Http\Controllers\Api\V1\Admin\AdminDashboardController;
use App\Http\Controllers\Api\V1\Admin\AdminDeliverableMediaController;
use App\Http\Controllers\Api\V1\Admin\AdminEngagementController;
use App\Http\Controllers\Api\V1\Admin\AdminFaceSubscriptionController;
use App\Http\Controllers\Api\V1\Admin\AdminFinanceController;
use App\Http\Controllers\Api\V1\Admin\AdminForgotPasswordController;
use App\Http\Controllers\Api\V1\Admin\AdminReliabilityReportController;
use App\Http\Controllers\Api\V1\Admin\AdminResetPasswordController;
use App\Http\Controllers\Api\V1\Admin\AdminTwoFactorController;
use App\Http\Controllers\Api\V1\Admin\AdminUgcDisputeController;
use App\Http\Controllers\Api\V1\Admin\AdminUgcPriceReviewController;
use App\Http\Controllers\Api\V1\Admin\AdminUgcSuspensionController;
use App\Http\Controllers\Api\V1\Admin\ArticleController;
use App\Http\Controllers\Api\V1\Admin\AuthController;
use App\Http\Controllers\Api\V1\Admin\BookingController;
use App\Http\Controllers\Api\V1\Admin\FaceController;
use App\Http\Controllers\Api\V1\Admin\MissionController;
use App\Http\Controllers\Api\V1\Admin\ProducerController;
use App\Http\Controllers\Api\V1\Admin\WithdrawalRequestController;
use Illuminate\Support\Facades\Route;

// Public admin routes (no auth)
Route::prefix('v1/admin')->group(function () {
    // Per-IP backstop only (named limiter, own counter). The per-account limit
    // (5 failures / 15 min per email) lives in AdminLoginService.
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:admin-login')
        ->name('admin.login');

    // Second login step: challenge id + TOTP or recovery code -> token.
    Route::post('/login/two-factor', [AuthController::class, 'twoFactorChallenge'])
        ->middleware('throttle:admin-two-factor')
        ->name('admin.login.two-factor');

    Route::post('/forgot-password', AdminForgotPasswordController::class)
        ->middleware('throttle:admin-forgot-password')
        ->name('admin.forgot-password');

    Route::post('/reset-password', AdminResetPasswordController::class)
        ->middleware('throttle:admin-reset-password')
        ->name('admin.reset-password');
});

// Admin routes reachable WITHOUT confirmed 2FA: logout + enrolment/management.
// (`admin.2fa` below blocks everything else with 403 ADMIN_2FA_REQUIRED.)
Route::prefix('v1/admin')->middleware(['auth:sanctum', 'api.token:admin', 'admin'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('admin.logout');

    Route::prefix('two-factor')->group(function () {
        Route::get('/', [AdminTwoFactorController::class, 'status'])->name('admin.two-factor.status');
        Route::post('/enable', [AdminTwoFactorController::class, 'enable'])
            ->middleware('throttle:admin-two-factor')
            ->name('admin.two-factor.enable');
        Route::post('/confirm', [AdminTwoFactorController::class, 'confirm'])
            ->middleware('throttle:admin-two-factor')
            ->name('admin.two-factor.confirm');
        Route::post('/disable', [AdminTwoFactorController::class, 'disable'])
            ->middleware('throttle:admin-two-factor')
            ->name('admin.two-factor.disable');
        Route::post('/recovery-codes', [AdminTwoFactorController::class, 'regenerateRecoveryCodes'])
            ->middleware('throttle:admin-two-factor')
            ->name('admin.two-factor.recovery-codes');
    });
});

// Protected admin routes (2FA enrolment enforced)
Route::prefix('v1/admin')->middleware(['auth:sanctum', 'api.token:admin', 'admin', 'admin.2fa'])->group(function () {
    // Auth routes (all admin roles)
    Route::get('/me', [AuthController::class, 'me'])->name('admin.me');

    // Article management routes (all admin roles - editors manage articles)
    Route::get('/articles', [ArticleController::class, 'index'])
        ->middleware('throttle:30,1')
        ->name('admin.articles.index');

    Route::get('/articles/{article}', [ArticleController::class, 'show'])
        ->name('admin.articles.show');

    Route::post('/articles', [ArticleController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('admin.articles.store');

    Route::put('/articles/{article}', [ArticleController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('admin.articles.update');

    Route::delete('/articles/{article}', [ArticleController::class, 'destroy'])
        ->middleware('throttle:30,1')
        ->name('admin.articles.destroy');

    Route::patch('/articles/{article}/category', [ArticleController::class, 'updateCategory'])
        ->middleware('throttle:30,1')
        ->name('admin.articles.update-category');

    Route::patch('/articles/{article}/status', [ArticleController::class, 'updateStatus'])
        ->middleware('throttle:30,1')
        ->name('admin.articles.update-status');

    // Admin + SuperAdmin only (editor blocked)
    Route::middleware('admin.role:superadmin,admin')->group(function () {
        // Dashboard routes
        Route::get('/dashboard/stats', [AdminDashboardController::class, 'stats'])
            ->middleware('throttle:30,1')
            ->name('admin.dashboard.stats');
        Route::get('/dashboard/trends', [AdminDashboardController::class, 'trends'])
            ->middleware('throttle:30,1')
            ->name('admin.dashboard.trends');
        Route::get('/dashboard/recent-activity', [AdminDashboardController::class, 'recentActivity'])
            ->middleware('throttle:30,1')
            ->name('admin.dashboard.recent-activity');

        // Alertes d'exploitation : état de l'envoi d'e-mails + appareils web push de l'admin
        Route::get('/alerts/status', [AdminAlertController::class, 'status'])
            ->middleware('throttle:30,1')
            ->name('admin.alerts.status');
        Route::post('/push-subscriptions', [AdminAlertController::class, 'storeSubscription'])
            ->middleware('throttle:30,1')
            ->name('admin.push-subscriptions.store');
        Route::delete('/push-subscriptions', [AdminAlertController::class, 'destroySubscription'])
            ->middleware('throttle:30,1')
            ->name('admin.push-subscriptions.destroy');

        // Face management routes
        Route::get('/faces', [FaceController::class, 'index'])->name('admin.faces.index');
        Route::get('/faces/{face}', [FaceController::class, 'show'])->name('admin.faces.show');
        Route::put('/faces/{face}', [FaceController::class, 'update'])
            ->middleware('throttle:30,1')
            ->name('admin.faces.update');
        Route::patch('/faces/{face}/toggle-active', [FaceController::class, 'toggleActive'])
            ->middleware('throttle:30,1')
            ->name('admin.faces.toggle-active');
        Route::delete('/faces/{face}', [FaceController::class, 'destroy'])
            ->middleware('throttle:30,1')
            ->name('admin.faces.destroy');

        // Producer management routes
        Route::get('/producers', [ProducerController::class, 'index'])->name('admin.producers.index');
        Route::get('/producers/{producer}', [ProducerController::class, 'show'])->name('admin.producers.show');
        Route::put('/producers/{producer}', [ProducerController::class, 'update'])
            ->middleware('throttle:30,1')
            ->name('admin.producers.update');
        Route::patch('/producers/{producer}/toggle-active', [ProducerController::class, 'toggleActive'])
            ->middleware('throttle:30,1')
            ->name('admin.producers.toggle-active');
        Route::delete('/producers/{producer}', [ProducerController::class, 'destroy'])
            ->middleware('throttle:30,1')
            ->name('admin.producers.destroy');

        // Mission management routes (read-only)
        Route::get('/missions', [MissionController::class, 'index'])->name('admin.missions.index');
        Route::get('/missions/{mission}', [MissionController::class, 'show'])->name('admin.missions.show');

        // Booking management routes (read-only)
        Route::get('/bookings', [BookingController::class, 'index'])->name('admin.bookings.index');
        Route::get('/bookings/{booking}', [BookingController::class, 'show'])->name('admin.bookings.show');

        // Engagements — unified "Faces à contacter" monitoring (read-only)
        Route::get('/engagements', [AdminEngagementController::class, 'index'])
            ->middleware('throttle:30,1')
            ->name('admin.engagements.index');

        // Finance routes (read-only)
        Route::get('/finance/overview', [AdminFinanceController::class, 'overview'])
            ->middleware('throttle:30,1')
            ->name('admin.finance.overview');
        Route::get('/finance/recent-withdrawals', [AdminFinanceController::class, 'recentWithdrawals'])
            ->middleware('throttle:30,1')
            ->name('admin.finance.recent-withdrawals');
        Route::get('/finance/withdrawal-requests', [WithdrawalRequestController::class, 'index'])
            ->middleware('throttle:30,1')
            ->name('admin.finance.withdrawal-requests.index');
        Route::post('/finance/withdrawal-requests/{withdrawalRequest}/approve', [WithdrawalRequestController::class, 'approve'])
            ->middleware('throttle:30,1')
            ->name('admin.finance.withdrawal-requests.approve');
        Route::post('/finance/withdrawal-requests/{withdrawalRequest}/reject', [WithdrawalRequestController::class, 'reject'])
            ->middleware('throttle:30,1')
            ->name('admin.finance.withdrawal-requests.reject');

        // Mission attendance dispute resolution (FIX-26.8)
        Route::get('/attendance-disputes', [AdminAttendanceDisputeController::class, 'index'])
            ->middleware('throttle:30,1')
            ->name('admin.attendance-disputes.index');
        Route::post('/attendance-disputes/{entry}/resolve', [AdminAttendanceDisputeController::class, 'resolve'])
            ->middleware('throttle:30,1')
            ->name('admin.attendance-disputes.resolve');

        // Booking dispute resolution (absence Face / annulation Producteur tardive, fenêtre 72 h)
        Route::get('/booking-disputes', [AdminBookingDisputeController::class, 'index'])
            ->middleware('throttle:30,1')
            ->name('admin.booking-disputes.index');
        Route::post('/booking-disputes/{booking}/resolve', [AdminBookingDisputeController::class, 'resolve'])
            ->middleware('throttle:30,1')
            ->name('admin.booking-disputes.resolve');

        // Litiges UGC : réceptions contestées et produits non reçus. Préfixe de throttle dédié :
        // `count` part à chaque chargement du back-office et viderait sinon le quota partagé.
        Route::get('/ugc/disputes', [AdminUgcDisputeController::class, 'index'])
            ->middleware('throttle:60,1,ugc-disputes')
            ->name('admin.ugc-disputes.index');
        // Avant toute route à paramètre du même préfixe.
        Route::get('/ugc/disputes/history', [AdminUgcDisputeController::class, 'history'])
            ->middleware('throttle:60,1,ugc-disputes')
            ->name('admin.ugc-disputes.history');
        Route::get('/ugc/disputes/count', [AdminUgcDisputeController::class, 'count'])
            ->middleware('throttle:60,1,ugc-disputes')
            ->name('admin.ugc-disputes.count');
        Route::post('/ugc/disputes/{ugcDispute}/resolve', [AdminUgcDisputeController::class, 'resolve'])
            ->middleware('throttle:30,1')
            ->name('admin.ugc-disputes.resolve');

        // Demandes UGC envoyées sans preuve de prix, à vérifier (#316).
        Route::get('/ugc/price-reviews', [AdminUgcPriceReviewController::class, 'index'])
            ->middleware('throttle:60,1,ugc-price-reviews')
            ->name('admin.ugc-price-reviews.index');
        // Avant toute route à paramètre du même préfixe.
        Route::get('/ugc/price-reviews/count', [AdminUgcPriceReviewController::class, 'count'])
            ->middleware('throttle:60,1,ugc-price-reviews-count')
            ->name('admin.ugc-price-reviews.count');
        Route::get('/ugc/price-reviews/bookings/{booking}', [AdminUgcPriceReviewController::class, 'showBooking'])
            ->middleware('throttle:60,1,ugc-price-reviews')
            ->name('admin.ugc-price-reviews.bookings.show');
        Route::get('/ugc/price-reviews/missions/{mission}', [AdminUgcPriceReviewController::class, 'showMission'])
            ->middleware('throttle:60,1,ugc-price-reviews')
            ->name('admin.ugc-price-reviews.missions.show');
        Route::post('/ugc/price-reviews/bookings/{booking}/approve', [AdminUgcPriceReviewController::class, 'approveBooking'])
            ->middleware('throttle:30,1,ugc-price-review-decisions')
            ->name('admin.ugc-price-reviews.bookings.approve');
        Route::post('/ugc/price-reviews/bookings/{booking}/refuse', [AdminUgcPriceReviewController::class, 'refuseBooking'])
            ->middleware('throttle:30,1,ugc-price-review-decisions')
            ->name('admin.ugc-price-reviews.bookings.refuse');
        Route::post('/ugc/price-reviews/missions/{mission}/approve', [AdminUgcPriceReviewController::class, 'approveMission'])
            ->middleware('throttle:30,1,ugc-price-review-decisions')
            ->name('admin.ugc-price-reviews.missions.approve');
        Route::post('/ugc/price-reviews/missions/{mission}/refuse', [AdminUgcPriceReviewController::class, 'refuseMission'])
            ->middleware('throttle:30,1,ugc-price-review-decisions')
            ->name('admin.ugc-price-reviews.missions.refuse');

        // Signalements de fiabilité (#317) : « Non » à la question de valeur, classés par l'admin.
        Route::get('/ugc/reliability-reports', [AdminReliabilityReportController::class, 'index'])
            ->middleware('throttle:60,1,reliability-reports')
            ->name('admin.reliability-reports.index');
        Route::get('/ugc/reliability-reports/count', [AdminReliabilityReportController::class, 'count'])
            ->middleware('throttle:60,1,reliability-reports-count')
            ->name('admin.reliability-reports.count');
        Route::post('/ugc/reliability-reports/{reliabilityReport}/decide', [AdminReliabilityReportController::class, 'decide'])
            ->middleware('throttle:30,1,reliability-reports-decide')
            ->name('admin.reliability-reports.decide');
        Route::post('/ugc/reliability-reports/{reliabilityReport}/supplement/cancel', [AdminReliabilityReportController::class, 'cancelSupplement'])
            ->middleware('throttle:30,1,reliability-reports-supplement-cancel')
            ->name('admin.reliability-reports.supplement.cancel');

        // UGC soft-suspension appeals review + reactivation (épic 5, story 5.3)
        Route::get('/ugc/suspensions', [AdminUgcSuspensionController::class, 'index'])
            ->middleware('throttle:30,1')
            ->name('admin.ugc-suspensions.index');
        Route::post('/ugc/suspensions/{ugcSuspension}/reactivate', [AdminUgcSuspensionController::class, 'reactivate'])
            ->middleware('throttle:30,1')
            ->name('admin.ugc-suspensions.reactivate');
        Route::post('/ugc/suspensions/{ugcSuspension}/reject-appeal', [AdminUgcSuspensionController::class, 'rejectAppeal'])
            ->middleware('throttle:30,1')
            ->name('admin.ugc-suspensions.reject-appeal');

        // Subscriptions back-office — cross-Face read-only list + KPIs.
        // ⚠️ `stats` is declared BEFORE any `{subscription}` binding route to
        // avoid the literal segment colliding with the route-model binding.
        // Dedicated throttle prefix: inline `throttle` keys on the admin id
        // alone, so without a prefix these chatty routes (mount, debounced
        // search, refetch after mutation) would drain the single 30/min bucket
        // shared by EVERY other `throttle:30,1` admin route and 429 them all.
        // 60/min (not 30): each inline mutation refetches list+stats (2-3 GETs)
        // and an intense triage minute brushed the 30 ceiling; the bucket is
        // per-admin AND page-local, so the higher limit exposes nothing else.
        Route::get('/face-subscriptions', [AdminFaceSubscriptionController::class, 'list'])
            ->middleware('throttle:60,1,face-subscriptions-page')
            ->name('admin.face-subscriptions.list');
        Route::get('/face-subscriptions/stats', [AdminFaceSubscriptionController::class, 'stats'])
            ->middleware('throttle:60,1,face-subscriptions-page')
            ->name('admin.face-subscriptions.stats');

        // Face subscription operations (FEATURE-FP-1.4)
        Route::get('/faces/{face}/subscriptions', [AdminFaceSubscriptionController::class, 'index'])
            ->middleware('throttle:30,1')
            ->name('admin.faces.subscriptions.index');
        Route::post('/faces/{face}/subscriptions/activate', [AdminFaceSubscriptionController::class, 'activate'])
            ->middleware('throttle:30,1')
            ->name('admin.faces.subscriptions.activate');
        Route::post('/face-subscriptions/{subscription}/extend', [AdminFaceSubscriptionController::class, 'extend'])
            ->middleware('throttle:30,1')
            ->name('admin.face-subscriptions.extend');
        Route::post('/face-subscriptions/{subscription}/cancel', [AdminFaceSubscriptionController::class, 'cancel'])
            ->middleware('throttle:30,1')
            ->name('admin.face-subscriptions.cancel');
        Route::post('/face-subscriptions/{subscription}/correct', [AdminFaceSubscriptionController::class, 'correct'])
            ->middleware('throttle:30,1')
            ->name('admin.face-subscriptions.correct');
        Route::post('/face-subscriptions/{subscription}/change-tier', [AdminFaceSubscriptionController::class, 'changeTier'])
            ->middleware('throttle:30,1')
            ->name('admin.face-subscriptions.change-tier');
    });

    // SuperAdmin only
    Route::middleware('superadmin')->group(function () {
        Route::get('/admins', [AdminController::class, 'index'])->name('admin.admins.index');
        Route::post('/admins', [AdminController::class, 'store'])
            ->middleware('throttle:30,1')
            ->name('admin.admins.store');
        Route::get('/admins/{admin}', [AdminController::class, 'show'])->name('admin.admins.show');
        Route::put('/admins/{admin}', [AdminController::class, 'update'])
            ->middleware('throttle:30,1')
            ->name('admin.admins.update');
        Route::delete('/admins/{admin}', [AdminController::class, 'destroy'])
            ->middleware('throttle:30,1')
            ->name('admin.admins.destroy');

        Route::post('/admins/{admin}/send-reset-link', [AdminController::class, 'sendPasswordReset'])
            ->middleware('throttle:30,1')
            ->name('admin.admins.send-reset-link');

        Route::post('/admins/{admin}/two-factor/reset', [AdminTwoFactorController::class, 'reset'])
            ->middleware('throttle:30,1')
            ->name('admin.admins.two-factor.reset');
    });
});

// Vidéos UGC d'un deal en litige, pour la fiche admin (#313). HORS du groupe auth:sanctum+api.token :
// un <video src> ne peut pas porter le header api.token, la signature EST la garde (calque des photos
// produit de la même fiche). URLs émises seulement par AdminUgcDisputeResource. Ne regarde pas
// `withdrawn_at` : l'admin garde la preuve d'une vidéo retirée au Producteur.
Route::prefix('v1/admin/ugc')->middleware(['signed', 'throttle:120,1,admin-ugc-media'])->group(function (): void {
    Route::get('/deliverables/{deliverable}/video', [AdminDeliverableMediaController::class, 'video'])
        ->name('admin.ugc-deliverables.video');
    Route::get('/deliverables/{deliverable}/thumbnail', [AdminDeliverableMediaController::class, 'thumbnail'])
        ->name('admin.ugc-deliverables.thumbnail');
});
