<?php

declare(strict_types=1);

namespace App\Http\Requests\Producer;

use App\Enums\CandidatureStatus;
use App\Models\Producer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Form Request for listing candidatures of a Producer's mission.
 *
 * Validates optional status filter, page and designated candidature parameters.
 */
class IndexMissionCandidaturesRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        // Authorization is handled in controller (mission ownership check)
        // Here we just verify the user is a Producer
        $user = $this->user();

        return $user && $user->userable_type === Producer::class;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'status' => [
                'nullable',
                'string',
                Rule::in([...CandidatureStatus::values(), 'active']),
            ],
            'page' => ['nullable', 'integer', 'min:1'],
            // Sans `page` : la page qui contient cette candidature (lien d'un litige).
            'candidature' => ['nullable', 'uuid'],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.in' => 'Le statut sélectionné est invalide.',
        ];
    }

    /**
     * Statuts demandés ; liste vide sans filtre. `active` regroupe les candidatures « En cours »,
     * comme dans la liste de la Face.
     *
     * @return list<CandidatureStatus>
     */
    public function getStatusFilter(): array
    {
        $status = $this->validated('status');

        if ($status === 'active') {
            return CandidatureStatus::active();
        }

        $single = $status ? CandidatureStatus::tryFrom($status) : null;

        return $single === null ? [] : [$single];
    }
}
