<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;

/**
 * Écriture refusée sur un compte supprimé. Levée sous verrou par AdminAccountWrite (admin) et par le
 * changement d'adresse (EmailChangeController).
 */
final class AccountDeletedException extends \RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('Ce compte a été supprimé. Il ne peut plus être modifié.');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => 'account_deleted',
                'message' => $this->getMessage(),
            ],
        ], 422);
    }
}
