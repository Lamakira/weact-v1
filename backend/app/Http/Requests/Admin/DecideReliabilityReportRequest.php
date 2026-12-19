<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\ReliabilityReportStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Classement d'un signalement de fiabilité (#317) : écart prouvé ou non prouvé, note facultative.
 * Un écart prouvé exige la valeur réelle constatée (#318) : elle fixe le complément de commission.
 * Un signalement déjà classé est refusé par ReliabilityReportService (409).
 */
class DecideReliabilityReportRequest extends FormRequest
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
            'status' => ['required', 'string', Rule::in(ReliabilityReportStatus::decisions())],
            'note' => ['nullable', 'string', 'max:1000'],
            'actual_value' => ['nullable', 'required_if:status,'.ReliabilityReportStatus::Proven->value, 'integer', 'min:1', 'max:100000000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $choose = 'Choisissez « Écart prouvé » ou « Écart non prouvé ».';

        return [
            'status.required' => $choose,
            'status.string' => $choose,
            'status.in' => $choose,
            'note.string' => 'La note doit être un texte.',
            'note.max' => 'La note ne peut pas dépasser 1 000 caractères.',
            'actual_value.required_if' => 'Indiquez la valeur réelle constatée, en F CFA.',
            'actual_value.integer' => 'La valeur réelle doit être un nombre entier de F CFA.',
            'actual_value.min' => 'La valeur réelle doit être d\'au moins 1 F CFA.',
            'actual_value.max' => 'La valeur réelle ne peut pas dépasser 100 000 000 F CFA.',
        ];
    }
}
