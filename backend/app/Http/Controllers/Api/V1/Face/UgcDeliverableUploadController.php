<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Face;

use App\Enums\DeliverableKind;
use App\Enums\ErrorCodes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ugc\UploadDeliverableRequest;
use App\Http\Resources\DeliverableResource;
use App\Models\Shipment;
use App\Services\Ugc\UgcDeliverableService;
use App\Support\UgcPrestation;
use Illuminate\Http\JsonResponse;

class UgcDeliverableUploadController extends Controller
{
    public function __construct(
        private readonly UgcDeliverableService $service,
    ) {}

    /**
     * Upload d'un livrable Unboxing OU Avis (FR6 étape 5, UGC 4.1 + 4.3) : la
     * Face destinataire dépose sa vidéo pendant que le chrono court (+ re-upload
     * après reject/retouche). Le kind ciblé et la fenêtre sont dérivés serveur du
     * tunnel_status (received → unboxing ; avis_pending → avis). Crée/maj le
     * Deliverable en in_review, fait avancer le tunnel à *_in_review, notifie le
     * Producteur (post-commit). Autorisation (propriété du deal) : UploadDeliverableRequest::authorize().
     * Pas de gate canAccessUgc : une Face engagée
     * poursuit son tunnel même si son abonnement a changé (D-3.3.e reconduite).
     */
    public function store(UploadDeliverableRequest $request, Shipment $shipment): JsonResponse
    {
        $result = $this->service->upload($shipment, $request->file('video'));

        return match ($result['outcome']) {
            'uploaded' => response()->json([
                'data' => new DeliverableResource($result['deliverable']),
                // Message kind-aware : « Unboxing » (4.1) ou « Avis » (4.3). Le
                // libellé exact « Vidéo Unboxing déposée … » reste pinné par le
                // test 4.1 via kind->label().
                // Prestation (#320) : « Vidéo sur place déposée ».
                'message' => UgcPrestation::is($result['deliverable']) && $result['deliverable']->kind === DeliverableKind::Unboxing
                    ? "Vidéo sur place déposée\u{00A0}: en attente de validation du Producteur"
                    : "Vidéo {$result['deliverable']->kind->label()} déposée\u{00A0}: en attente de validation du Producteur",
            ], 201),
            'already_uploaded' => response()->json(
                // Générique : sur ce chemin le kind n'est pas toujours connu
                // (idempotence lue sur le tunnel avant résolution du kind).
                ErrorCodes::AlreadyUploaded->envelope('Cette vidéo a déjà été déposée pour ce deal.'),
                422
            ),
            'deadlines_paused' => response()->json(
                ErrorCodes::UgcDeadlinesPaused->envelope(
                    "Un signalement est en cours\u{00A0}: l'envoi de votre vidéo attend la décision de l'administrateur.",
                ),
                422
            ),
            'refund_in_progress' => response()->json(
                ErrorCodes::InvalidStatus->envelope('La commission de ce deal est en cours de remboursement — action impossible.'),
                422
            ),
            default => response()->json(
                ErrorCodes::InvalidStatus->envelope("La vidéo ne peut pas être déposée dans l'état actuel de ce deal."),
                422
            ),
        };
    }
}
