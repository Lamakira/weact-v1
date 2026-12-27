<?php

declare(strict_types=1);

namespace App\Http\Requests\Mission;

use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Models\Mission;
use App\Models\Producer;
use Illuminate\Foundation\Http\FormRequest;

class UpdateMissionRequest extends FormRequest
{
    use MissionValidationRules;

    /**
     * Determine if the user is authorized to make this request.
     * User must be Producer and own the mission.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user || $user->userable_type !== Producer::class) {
            return false;
        }

        /** @var Mission $mission */
        $mission = $this->route('mission');

        // Check ownership
        return $user->userable_id === $mission->producer_id;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = $this->missionRules();

        // Clôture inchangée : plus de borne « après aujourd'hui », pour pouvoir déplacer le tournage une fois la clôture passée.
        // Une clôture modifiée garde cette borne ; `date_tournage` reste `after:date_limite_candidature`.
        /** @var Mission $mission */
        $mission = $this->route('mission');
        $submitted = $this->input('date_limite_candidature');

        if (is_string($submitted)
            && $mission->date_limite_candidature !== null
            && substr($submitted, 0, 10) === $mission->date_limite_candidature->toDateString()) {
            $rules['date_limite_candidature'] = ['required', 'date'];
            // Sans cette borne sur la clôture, le tournage ne doit pas pouvoir passer dans le passé.
            $rules['date_tournage'] = ['required', 'date', 'after:date_limite_candidature', 'after:'.Mission::businessToday()];
        }

        return $rules;
    }

    /**
     * Configure the validator instance.
     * Add custom validation for mission status check.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            /** @var Mission $mission */
            $mission = $this->route('mission');

            if ($this->input('type_mission') === MissionType::Ugc->value) {
                $validator->errors()->add(
                    'type_mission',
                    'Le type UGC ne peut pas être utilisé pour modifier une mission existante.'
                );
            }

            // Une mission UGC déjà persistée n'est JAMAIS modifiable (miroir backend du
            // dead-end front EditMissionPage). On teste la mission PERSISTÉE, pas l'input :
            // un PUT forgé `type_mission='standard'` ne doit pas pouvoir muter ni convertir
            // une mission UGC (classe de bug ugc-1-3). Court-circuit dès qu'on sait UGC.
            if ($mission->type_mission === MissionType::Ugc) {
                $validator->errors()->add(
                    'mission',
                    'Une mission UGC ne peut pas être modifiée.'
                );

                return;
            }

            if ($mission->status === MissionStatus::PendingPayment) {
                $validator->errors()->add(
                    'mission',
                    'Une mission en attente de paiement ne peut pas être modifiée'
                );

                return;
            }

            // Check if mission is editable (not closed or completed)
            if (in_array($mission->status, [MissionStatus::Closed, MissionStatus::Completed], true)) {
                $validator->errors()->add(
                    'mission',
                    'Une mission clôturée ou terminée ne peut pas être modifiée'
                );

                return;
            }

            // Un date_tournage repoussé dans le futur gèlerait l'auto-validation des présences.
            if ($mission->status === MissionStatus::PendingAttendanceValidation) {
                $validator->errors()->add(
                    'mission',
                    'Une mission en attente de validation des présences ne peut pas être modifiée'
                );
            }
        });
    }

    /**
     * Get custom messages for validator errors in French.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->missionMessages();
    }
}
