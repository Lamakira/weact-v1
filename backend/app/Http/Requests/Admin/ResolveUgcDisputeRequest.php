<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\DisputeResolutionOutcome;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Accepte toute issue connue : c'est UgcDisputeService qui dit si elle est offerte pour CE
 * litige, après avoir vérifié qu'il n'est pas déjà tranché.
 */
class ResolveUgcDisputeRequest extends FormRequest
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
            'outcome' => ['required', 'string', Rule::enum(DisputeResolutionOutcome::class)],
            'notes' => ['required', 'string', 'min:5', 'max:1000'],
            // Montant à rendre lu par l'admin. Absent = aucun argent annoncé : une décision qui
            // en rendrait est alors refusée (409).
            'expected_refund' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $tooShort = 'Écrivez un motif d\'au moins 5 caractères.';

        return [
            'outcome.required' => 'Choisissez une décision.',
            'outcome.enum' => 'Choisissez une décision dans la liste.',
            'notes.required' => $tooShort,
            'notes.string' => $tooShort,
            'notes.min' => $tooShort,
            'notes.max' => 'Le motif ne peut pas dépasser 1 000 caractères.',
        ];
    }
}
