<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\ActionCountController;
use App\Http\Controllers\Api\V1\BookingController;
use App\Http\Controllers\Api\V1\BookingMessageController;
use App\Http\Controllers\Api\V1\BookingRatingController;
use App\Http\Controllers\Api\V1\FaceResponseController;
use App\Http\Controllers\Api\V1\ImageContractController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PriceProofMediaController;
use App\Http\Controllers\Api\V1\ProductPhotoMediaController;
use App\Http\Controllers\Api\V1\PushSubscriptionController;
use App\Http\Controllers\Api\V1\UgcPriceReviewController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Controllers\Api\V1\WhatsappAlertsController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(['auth:sanctum', 'api.token'])->group(function (): void {
    Route::get('/bookings', [BookingController::class, 'index'])
        ->middleware('throttle:60,1')
        ->name('bookings.index');

    Route::post('/bookings', [BookingController::class, 'store'])
        ->middleware('throttle:60,1')
        ->name('bookings.store');

    Route::get('/bookings/{booking}', [BookingController::class, 'show'])
        ->name('bookings.show');

    // Contrat d'autorisation d'image signé (PDF) : les deux parties du booking seulement
    Route::get('/bookings/{booking}/image-contract/pdf', [ImageContractController::class, 'pdf'])
        ->middleware('throttle:60,1')
        ->name('bookings.image-contract.pdf');

    Route::post('/bookings/{booking}/accept', [BookingController::class, 'accept'])
        ->middleware('throttle:60,1')
        ->name('bookings.accept');

    Route::post('/bookings/{booking}/refuse', [BookingController::class, 'refuse'])
        ->middleware('throttle:60,1')
        ->name('bookings.refuse');

    Route::post('/bookings/{booking}/cancel', [BookingController::class, 'cancel'])
        ->middleware('throttle:60,1')
        ->name('bookings.cancel');

    Route::post('/bookings/{booking}/pay', [BookingController::class, 'pay'])
        ->middleware('throttle:60,1')
        ->name('bookings.pay');

    // UGC commission payment (dedicated path — no escrow, charges commission only)
    Route::post('/bookings/{booking}/pay-commission', [BookingController::class, 'payCommission'])
        ->middleware('throttle:60,1')
        ->name('bookings.pay-commission');

    // Demande UGC sans preuve de prix (#316) : le Producteur la corrige et la renvoie.
    Route::post('/bookings/{booking}/price-review/resubmit', [UgcPriceReviewController::class, 'resubmitBooking'])
        ->middleware('throttle:30,1,price-review-resubmit')
        ->name('bookings.price-review.resubmit');

    Route::get('/bookings/{booking}/commission-status', [BookingController::class, 'commissionStatus'])
        ->middleware('throttle:polling')
        ->name('bookings.commission-status');

    Route::post('/bookings/{booking}/confirm', [BookingController::class, 'confirm'])
        ->middleware('throttle:60,1')
        ->name('bookings.confirm');

    Route::post('/bookings/{booking}/report-no-show', [BookingController::class, 'reportNoShow'])
        ->middleware('throttle:60,1')
        ->name('bookings.report-no-show');

    Route::post('/bookings/{booking}/contest', [BookingController::class, 'contest'])
        ->middleware('throttle:60,1')
        ->name('bookings.contest');

    // Changement de date : proposition, réponse de l'autre partie, retrait par l'auteur
    Route::post('/bookings/{booking}/date-change', [BookingController::class, 'proposeDateChange'])
        ->middleware('throttle:60,1')
        ->name('bookings.date-change.propose');

    Route::post('/bookings/{booking}/date-change/respond', [BookingController::class, 'respondDateChange'])
        ->middleware('throttle:60,1')
        ->name('bookings.date-change.respond');

    Route::delete('/bookings/{booking}/date-change', [BookingController::class, 'withdrawDateChange'])
        ->middleware('throttle:60,1')
        ->name('bookings.date-change.withdraw');

    Route::post('/bookings/{booking}/rate', [BookingRatingController::class, 'store'])
        ->middleware('throttle:60,1')
        ->name('bookings.rate');

    Route::get('/bookings/{booking}/payment-status', [BookingController::class, 'checkPaymentStatus'])
        ->middleware('throttle:polling')
        ->name('bookings.payment-status');

    // Booking Chat (b4-1)
    Route::get('/bookings/{booking}/messages', [BookingMessageController::class, 'index'])
        ->middleware('throttle:polling')
        ->name('bookings.messages.index');

    // Délai de réponse de la Face, visible du seul Producteur du booking
    Route::get('/bookings/{booking}/face-response', [FaceResponseController::class, 'booking'])
        ->middleware('throttle:ui-read')
        ->name('bookings.face-response');

    Route::post('/bookings/{booking}/messages', [BookingMessageController::class, 'store'])
        ->middleware('throttle:60,1')
        ->name('bookings.messages.store');

    Route::post('/bookings/{booking}/messages/read', [BookingMessageController::class, 'markRead'])
        ->middleware('throttle:60,1')
        ->name('bookings.messages.read');

    // Shared notifications (Face + Producer — auth:sanctum only, b6-2)
    Route::get('/me/notifications', [NotificationController::class, 'index'])
        ->middleware('throttle:60,1')
        ->name('me.notifications.index');

    Route::get('/me/notifications/unread-count', [NotificationController::class, 'unreadCount'])
        ->middleware('throttle:polling')
        ->name('me.notifications.unread-count');

    Route::post('/me/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])
        ->middleware('throttle:60,1')
        ->name('me.notifications.mark-read');

    Route::post('/me/notifications/read-all', [NotificationController::class, 'markAllAsRead'])
        ->middleware('throttle:30,1')
        ->name('me.notifications.mark-all-read');

    // Compteurs d'actions en attente (badges de navigation, lot D3) — Face + Producer
    Route::get('/me/action-counts', ActionCountController::class)
        ->middleware(['face_or_producer', 'throttle:polling'])
        ->name('me.action-counts');

    // Web push subscriptions (Face + Producer; admins are refused by api.token)
    Route::get('/push/public-key', [PushSubscriptionController::class, 'publicKey'])
        ->middleware('throttle:60,1')
        ->name('push.public-key');

    Route::post('/me/push-subscriptions', [PushSubscriptionController::class, 'store'])
        ->middleware(['verified', 'throttle:30,1'])
        ->name('me.push-subscriptions.store');

    Route::delete('/me/push-subscriptions', [PushSubscriptionController::class, 'destroy'])
        ->middleware('throttle:30,1')
        ->name('me.push-subscriptions.destroy');

    // Alertes WhatsApp (Face + Producer) : 404 tant que la fonctionnalité n'est pas disponible
    Route::put('/me/whatsapp-alerts', [WhatsappAlertsController::class, 'update'])
        ->middleware(['whatsapp.available', 'face_or_producer', 'throttle:30,1'])
        ->name('me.whatsapp-alerts.update');

    Route::post('/me/whatsapp-alerts/dismiss-invite', [WhatsappAlertsController::class, 'dismissInvite'])
        ->middleware(['whatsapp.available', 'face_or_producer', 'throttle:30,1'])
        ->name('me.whatsapp-alerts.dismiss-invite');

    // Wallet (Face + Producer read access)
    Route::get('/wallet', [WalletController::class, 'index'])
        ->middleware(['face_or_producer', 'throttle:60,1'])
        ->name('wallet.index');

    Route::post('/wallet/withdraw', [WalletController::class, 'withdraw'])
        ->middleware(['face_or_producer', 'throttle:withdrawals'])
        ->name('wallet.withdraw');
});

// Photos produit UGC d'un booking — streaming du disque privé (spec photos produit).
// HORS du groupe auth:sanctum+api.token : un <img src> natif ne peut pas porter le
// header api.token → la signature EST la garde (calque producer.deliverables.*,
// D-4.4.c). Les URLs signées (TTL court) ne sont mintées que par les accessors de
// ProductPhoto, sérialisés dans des réponses booking scopées aux DEUX parties
// (Face destinataire + Producteur propriétaire). Les photos de mission (disque
// public) ne passent jamais ici.
Route::prefix('v1')->middleware(['signed', 'throttle:120,1'])->group(function (): void {
    Route::get('/product-photos/{productPhoto}/original', [ProductPhotoMediaController::class, 'original'])
        ->name('product-photos.original');
    Route::get('/product-photos/{productPhoto}/grid', [ProductPhotoMediaController::class, 'grid'])
        ->name('product-photos.grid');
    Route::get('/product-photos/{productPhoto}/large', [ProductPhotoMediaController::class, 'large'])
        ->name('product-photos.large');
});

// Preuves de prix (#315) d'un booking ou d'une mission UGC : disque privé, URL signée (calque des
// photos produit ci-dessus). Les URL ne sont émises que dans des réponses réservées au Producteur,
// à la Face du deal et à l'admin ; sans signature valide, refus 403 même avec l'identifiant.
Route::prefix('v1')->middleware(['signed', 'throttle:120,1,price-proofs'])->group(function (): void {
    Route::get('/price-proofs/{priceProof}', [PriceProofMediaController::class, 'show'])
        ->name('price-proofs.show');
});
