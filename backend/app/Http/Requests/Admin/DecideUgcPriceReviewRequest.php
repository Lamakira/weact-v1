<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validation d'une demande UGC sans preuve de prix (#316) : l'admin renvoie la valeur déclarée qu'il a
 * lue. Une demande renvoyée entre-temps avec une autre valeur est refusée (PRICE_REVIEW_STALE).
 */
class DecideUgcPriceReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'declared_value' => ['required', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $missing = "La valeur déclarée affichée manque\u{00A0}: rechargez la demande.";

        return [
            'declared_value.required' => $missing,
            'declared_value.integer' => $missing,
            'declared_value.min' => $missing,
        ];
    }
}
