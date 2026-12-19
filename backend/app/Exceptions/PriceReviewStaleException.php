<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\ErrorCodes;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * La demande UGC a changé (valeur, description) depuis que l'admin l'a lue (#316) : sa décision
 * porterait sur ce qu'il n'a jamais vu. Rien n'est décidé.
 */
final class PriceReviewStaleException extends HttpException
{
    public const MESSAGE = "La demande a changé\u{00A0}: rechargez-la avant de décider.";

    public function __construct()
    {
        parent::__construct(statusCode: 409, message: self::MESSAGE);
    }

    public function render(): JsonResponse
    {
        return response()->json(ErrorCodes::PriceReviewStale->envelope(self::MESSAGE), 409);
    }
}
