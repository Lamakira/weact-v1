<?php

declare(strict_types=1);

namespace App\Http\Requests\Ugc;

use App\Enums\UgcDisputeReason;
use App\Enums\UgcDisputeType;
use App\Models\Producer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Signalement d'une fausse confirmation de passage (#321) : un motif et un message, sans photo.
 * Filtre « est un Producteur » ; la propriété du deal est vérifiée par UgcDisputePolicy::contest
 * dans le contrôleur.
 */
class ReportFalseVisitRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->userable_type === Producer::class;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', Rule::enum(UgcDisputeReason::class)->only(UgcDisputeReason::forType(UgcDisputeType::FalseVisitConfirmation))],
            'message' => ['required', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $chooseReason = 'Choisissez un motif dans la liste.';

        return [
            'reason.required' => $chooseReason,
            'reason.string' => $chooseReason,
            'reason.enum' => $chooseReason,
            'message.required' => 'Écrivez un message pour l\'administrateur.',
            'message.string' => 'Écrivez un message pour l\'administrateur.',
            'message.max' => 'Le message ne peut pas dépasser 1 000 caractères.',
        ];
    }
}
