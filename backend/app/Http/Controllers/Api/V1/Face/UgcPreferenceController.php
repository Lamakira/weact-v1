<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Face;

use App\Http\Controllers\Controller;
use App\Http\Requests\Face\UpdateUgcPreferenceRequest;
use App\Models\Face;
use App\Services\FaceEntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Préférence « UGC payants uniquement ». `available` suit la capacité du PALIER
 * (pas canAccessUgc) : une Face Pro suspendue de l'UGC garde la main sur sa préférence.
 */
class UgcPreferenceController extends Controller
{
    public function __construct(private readonly FaceEntitlementService $entitlement) {}

    public function show(Request $request): JsonResponse
    {
        $result = $this->getAuthenticatedFace($request);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $this->payload($result)]);
    }

    public function update(UpdateUgcPreferenceRequest $request): JsonResponse
    {
        $result = $this->getAuthenticatedFace($request);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $face = $result;

        if (! $this->entitlement->capabilities($face)->ugcAccess) {
            return response()->json([
                'error' => [
                    'code' => 'UGC_PREFERENCE_UNAVAILABLE',
                    'message' => 'Votre palier ne donne pas accès aux UGC.',
                ],
            ], 403);
        }

        $face->update(['ugc_paid_only' => $request->boolean('ugc_paid_only')]);

        return response()->json([
            'data' => $this->payload($face),
            'message' => 'Préférence mise à jour avec succès',
        ]);
    }

    /**
     * @return array{ugc_paid_only: bool, min_amount: int, available: bool}
     */
    private function payload(Face $face): array
    {
        return [
            'ugc_paid_only' => (bool) $face->ugc_paid_only,
            'min_amount' => (int) config('ugc.paid_only_min_amount'),
            'available' => $this->entitlement->capabilities($face)->ugcAccess,
        ];
    }

    private function getAuthenticatedFace(Request $request): Face|JsonResponse
    {
        $user = $request->user();

        if ($user->userable_type !== Face::class) {
            return response()->json([
                'error' => [
                    'code' => 'FORBIDDEN',
                    'message' => 'Accès réservé aux Faces',
                ],
            ], 403);
        }

        return Face::findOrFail($user->userable_id);
    }
}
