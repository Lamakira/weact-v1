<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Refus d'une demande UGC sans preuve de prix (#316) : le motif est obligatoire, il part au Producteur.
 */
class RefuseUgcPriceReviewRequest extends FormRequest
{
    public const NOTE_MAX = 1000;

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
            'note' => ['required', 'string', 'min:5', 'max:'.self::NOTE_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $tooShort = 'Écrivez le motif du refus, au moins 5 caractères : il est envoyé au Producteur.';

        return [
            'note.required' => $tooShort,
            'note.string' => $tooShort,
            'note.min' => $tooShort,
            'note.max' => 'Le motif ne peut pas dépasser 1 000 caractères.',
        ];
    }
}
