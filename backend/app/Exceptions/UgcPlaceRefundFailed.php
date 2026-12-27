<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\ErrorCodes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Une place UGC payante allait se fermer sans que l'argent dû au Producteur lui soit rendu. Levée dans la
 * transaction de la clôture, pour tout annuler : ni place close, ni Face suspendue. Une tâche planifiée la
 * journalise et reprend la place au passage suivant ; une requête répond par un refus lisible.
 */
class UgcPlaceRefundFailed extends \RuntimeException
{
    public function __construct(public readonly int $candidatureId, public readonly string $reason)
    {
        parent::__construct("Place UGC {$candidatureId} non close ({$reason}) : l'argent dû au Producteur n'a pas pu être rendu.");
    }

    public function report(): void
    {
        Log::critical('UGC place: remboursement impossible, rien n\'a changé', [
            'candidature_id' => $this->candidatureId,
            'reason' => $this->reason,
        ]);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(ErrorCodes::InvalidStatus->envelope(
            "Cette place n'a pas pu être fermée\u{00A0}: le remboursement n'a pas abouti. Rien n'a changé. Notre équipe est prévenue, réessayez plus tard.",
        ), 422);
    }
}
