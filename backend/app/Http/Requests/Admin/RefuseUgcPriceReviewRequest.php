<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

/**
 * Refus d'une demande UGC sans preuve de prix (#316) : le motif est obligatoire, il part au Producteur.
 * Comme la validation, il porte la valeur déclarée lue par l'admin.
 */
class RefuseUgcPriceReviewRequest extends DecideUgcPriceReviewRequest
{
    public const NOTE_MAX = 1000;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'note' => ['required', 'string', 'min:5', 'max:'.self::NOTE_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $tooShort = "Écrivez le motif du refus, au moins 5\u{00A0}caractères\u{00A0}: il est envoyé au Producteur.";

        return [
            ...parent::messages(),
            'note.required' => $tooShort,
            'note.string' => $tooShort,
            'note.min' => $tooShort,
            'note.max' => 'Le motif ne peut pas dépasser 1 000 caractères.',
        ];
    }
}
