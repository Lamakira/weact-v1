<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\PushSubscriptionController;
use App\Http\Controllers\Controller;
use App\Http\Requests\StorePushSubscriptionRequest;
use App\Models\Admin;
use App\Services\Mail\MailOutageTracker;
use App\Services\Push\WebPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NotificationChannels\WebPush\PushSubscription;

/**
 * Alertes d'exploitation du back-office : état de l'envoi d'e-mails et appareils
 * (web push) de l'admin connecté. Routes réservées aux rôles superadmin et admin.
 */
class AdminAlertController extends Controller
{
    public function status(Request $request, MailOutageTracker $tracker, WebPushService $push): JsonResponse
    {
        /** @var Admin $admin */
        $admin = $request->user();
        $outage = $tracker->current();

        return response()->json(['data' => [
            'mail' => [
                'state' => $outage !== null ? 'outage' : 'ok',
                'started_at' => $outage?->started_at->toIso8601String(),
                'last_failure_at' => $outage?->last_failure_at->toIso8601String(),
                'failure_count' => $outage !== null ? $outage->failure_count : 0,
                'last_error' => $outage?->last_error,
            ],
            'push' => [
                'public_key' => $push->publicKey(),
                'devices_count' => $admin->pushSubscriptions()->count(),
            ],
        ]]);
    }

    /**
     * Register or refresh this device for the calling admin.
     */
    public function storeSubscription(StorePushSubscriptionRequest $request): JsonResponse
    {
        /** @var Admin $admin */
        $admin = $request->user();

        /** @var array{endpoint: string, keys: array{p256dh: string, auth: string}, content_encoding?: string|null} $data */
        $data = $request->validated();

        $admin->updatePushSubscription(
            $data['endpoint'],
            $data['keys']['p256dh'],
            $data['keys']['auth'],
            $data['content_encoding'] ?? 'aes128gcm',
        );

        // Cap per admin: prune the least recently refreshed devices.
        $admin->pushSubscriptions()
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->skip(PushSubscriptionController::MAX_SUBSCRIPTIONS_PER_USER)->take(PHP_INT_MAX)
            ->pluck('id')
            ->whenNotEmpty(fn ($ids) => PushSubscription::whereIn('id', $ids)->delete());

        return response()->json(['data' => null, 'message' => 'Alertes activées sur cet appareil'], 201);
    }

    /**
     * Forget this device (only the caller's own subscription for that endpoint).
     */
    public function destroySubscription(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:'.PushSubscription::ENDPOINT_MAX_LENGTH],
        ]);

        /** @var Admin $admin */
        $admin = $request->user();
        $admin->deletePushSubscription($validated['endpoint']);

        return response()->json(['data' => null, 'message' => 'Alertes désactivées sur cet appareil']);
    }
}
