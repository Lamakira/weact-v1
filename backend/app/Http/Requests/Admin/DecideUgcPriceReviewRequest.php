<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validation d'une demande UGC sans preuve de prix (#316) : l'admin renvoie la `version` de ce qu'il a
 * lu (PriceReviewService::versionOf). Une demande changée entre-temps est refusée (PRICE_REVIEW_STALE).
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
            'version' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $missing = "La version affichée manque\u{00A0}: rechargez la demande.";

        return [
            'version.required' => $missing,
            'version.string' => $missing,
            'version.max' => $missing,
        ];
    }
}
