<?php

declare(strict_types=1);

namespace App\Http\Requests\Ugc;

use App\Models\Face;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Filtre « est une Face » ; l'appartenance du deal est vérifiée par UgcDisputePolicy::report
 * dans le contrôleur.
 */
class ReportNotReceivedRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->userable_type === Face::class;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return ['message' => ['required', 'string', 'max:1000']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'message.required' => 'Écrivez un message pour l\'administrateur.',
            'message.string' => 'Écrivez un message pour l\'administrateur.',
            'message.max' => 'Le message ne peut pas dépasser 1 000 caractères.',
        ];
    }
}
