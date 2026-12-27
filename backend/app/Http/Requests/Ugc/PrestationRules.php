<?php

declare(strict_types=1);

namespace App\Http\Requests\Ugc;

use App\Enums\PrestationLocation;
use App\Models\Booking;
use App\Models\Mission;
use App\Rules\NoContactDetails;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Description, lieu et période de validité d'une prestation : mêmes règles et mêmes messages à la création
 * d'un booking (#319) et d'une mission (#333). Le nom et la valeur restent `nom_produit` et
 * `valeur_produit` ; l'adresse n'a pas la même règle des deux côtés, elle reste dans chaque requête.
 *
 * Jamais dans MissionValidationRules, que la modification d'une mission lit aussi.
 */
trait PrestationRules
{
    /**
     * @return array<string, array<int, mixed>>
     */
    protected function prestationRules(): array
    {
        return [
            // Lue par la Face avant l'ouverture de la conversation : sans coordonnées, comme le brief (lot B12).
            'prestation_description' => ['required', 'string', 'max:1000', new NoContactDetails],
            'prestation_location' => ['required', 'string', Rule::enum(PrestationLocation::class)],
            // « Aujourd'hui » = jour calendaire du fuseau métier. La durée (7 à 60 jours) est
            // contrôlée dans validatePrestationPeriod().
            'validity_starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.Mission::businessToday()],
            'validity_ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:validity_starts_on'],
        ];
    }

    /**
     * « Prestation » et « valeur déclarée » à la place du produit.
     *
     * @return array<string, string>
     */
    protected function prestationMessages(): array
    {
        return [
            'nom_produit.required' => 'Le nom de la prestation est obligatoire.',
            'nom_produit.max' => 'Le nom de la prestation ne peut pas dépasser :max caractères.',
            'valeur_produit.required' => 'La valeur déclarée est obligatoire.',
            'valeur_produit.integer' => 'La valeur déclarée doit être un nombre entier.',
            'valeur_produit.min' => 'La valeur déclarée doit être supérieure ou égale à :min.',
            'valeur_produit.max' => 'La valeur déclarée est trop élevée.',
            'prestation_description.required' => 'La description de la prestation est obligatoire.',
            'prestation_description.max' => 'La description ne peut pas dépasser :max caractères.',
            'prestation_location.required' => 'Indiquez où se passe la prestation.',
            'prestation_location.enum' => 'Choisissez « Sur place » ou « À domicile ».',
            'prestation_address.required' => 'L\'adresse de la prestation est obligatoire.',
            'prestation_address.max' => 'L\'adresse ne peut pas dépasser :max caractères.',
            'validity_starts_on.required' => 'La date de début de la période de validité est obligatoire.',
            'validity_starts_on.date_format' => 'La date de début de la période de validité est invalide.',
            'validity_starts_on.after_or_equal' => 'La période de validité ne peut pas commencer avant aujourd’hui.',
            'validity_ends_on.required' => 'La date de fin de la période de validité est obligatoire.',
            'validity_ends_on.date_format' => 'La date de fin de la période de validité est invalide.',
            'validity_ends_on.after_or_equal' => 'La fin de la période de validité doit venir après son début.',
        ];
    }

    /**
     * Période de validité d'une prestation : de 7 à 60 jours, bornes comprises (du 22/12 au 28/12 =
     * 7 jours). Le message donne la date de fin la plus proche qui serait acceptée.
     */
    protected function validatePrestationPeriod(Validator $validator): void
    {
        $errors = $validator->errors();
        if ($errors->has('validity_starts_on') || $errors->has('validity_ends_on')) {
            return;
        }

        $error = Booking::prestationPeriodLengthError(
            (string) $this->input('validity_starts_on'),
            (string) $this->input('validity_ends_on'),
        );
        if ($error !== null) {
            $errors->add('validity_ends_on', $error);
        }
    }
}
