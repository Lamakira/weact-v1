<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;

/**
 * Suppression de compte refusée, avant ou sous verrou : levée dans la transaction d'AccountErasure,
 * elle l'annule. Rendue telle quelle à la personne ou à l'admin.
 */
final class AccountDeletionRefusedException extends \RuntimeException implements ShouldntReport
{
    public function __construct(
        string $message,
        private readonly string $errorCode = 'ACCOUNT_DELETION_BLOCKED',
        private readonly int $status = 409,
        /** @var array<string, mixed>|null */
        private readonly ?array $details = null,
    ) {
        parent::__construct($message);
    }

    /**
     * @param  list<string>  $blockers  phrases d'AccountDeletionGuard ; vide = rien à refuser
     */
    public static function throwIfBlocked(array $blockers): void
    {
        if ($blockers !== []) {
            throw new self(implode(' ', $blockers));
        }
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => $this->errorCode,
                'message' => $this->getMessage(),
                ...($this->details === null ? [] : ['details' => $this->details]),
            ],
        ], $this->status);
    }
}
