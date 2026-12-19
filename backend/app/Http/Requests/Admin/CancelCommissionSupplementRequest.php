<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Annulation d'un complément de commission par l'admin : note obligatoire, réservée au back-office.
 * Un complément déjà payé ou annulé est refusé par ReliabilityReportService (409).
 */
class CancelCommissionSupplementRequest extends FormRequest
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
            'note' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $tooShort = 'Écrivez une note d\'au moins 5 caractères.';

        return [
            'note.required' => $tooShort,
            'note.string' => $tooShort,
            'note.min' => $tooShort,
            'note.max' => 'La note ne peut pas dépasser 1 000 caractères.',
        ];
    }
}
