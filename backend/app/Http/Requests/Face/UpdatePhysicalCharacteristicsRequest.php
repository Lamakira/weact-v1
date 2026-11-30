<?php

declare(strict_types=1);

namespace App\Http\Requests\Face;

use App\Models\Face;
use App\Support\ClothingSizes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePhysicalCharacteristicsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && $user->userable_type === Face::class;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'taille' => [
                'bail',
                'nullable',
                'integer',
                function ($attribute, $value, $fail) {
                    if ($value !== null && $value < 0) {
                        $fail('La valeur doit être positive');
                    }
                },
                'min:50',
                'max:300',
            ],
            'poids' => [
                'bail',
                'nullable',
                'integer',
                function ($attribute, $value, $fail) {
                    if ($value !== null && $value < 0) {
                        $fail('La valeur doit être positive');
                    }
                },
                'min:20',
                'max:500',
            ],
            'taille_tshirt' => ['nullable', 'string', Rule::in(ClothingSizes::TOPS)],
            'taille_veste' => ['nullable', 'string', Rule::in(ClothingSizes::TOPS)],
            'taille_pantalon' => ['nullable', 'integer', Rule::in(ClothingSizes::pants())],
            'pointure' => ['nullable', 'integer', Rule::in(ClothingSizes::shoes())],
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
            'taille.integer' => 'La stature doit être un nombre entier',
            'taille.min' => 'La stature doit être entre 50 et 300 cm',
            'taille.max' => 'La stature doit être entre 50 et 300 cm',
            'poids.integer' => 'Le poids doit être un nombre entier',
            'poids.min' => 'Le poids doit être entre 20 et 500 kg',
            'poids.max' => 'Le poids doit être entre 20 et 500 kg',
            'taille_tshirt.in' => 'Choisissez une taille de T-shirt dans la liste.',
            'taille_tshirt.string' => 'Choisissez une taille de T-shirt dans la liste.',
            'taille_veste.in' => 'Choisissez une taille de veste dans la liste.',
            'taille_veste.string' => 'Choisissez une taille de veste dans la liste.',
            'taille_pantalon.in' => 'Choisissez une taille de pantalon dans la liste.',
            'taille_pantalon.integer' => 'Choisissez une taille de pantalon dans la liste.',
            'pointure.in' => 'Choisissez une pointure dans la liste.',
            'pointure.integer' => 'Choisissez une pointure dans la liste.',
        ];
    }
}
