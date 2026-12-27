<?php

declare(strict_types=1);

namespace App\Http\Requests\Ugc;

use App\Models\Booking;
use App\Models\Mission;
use App\Models\Producer;
use App\Rules\NoContactDetails;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Le Producteur corrige une demande UGC retenue par la vérification de prix (#316) : nouvelle valeur
 * déclarée, nouvelle description (pour une mission prestation, l'appel et la prestation), preuves de prix. Tout est facultatif ; l'état (en attente ou refusée)
 * se vérifie sous verrou dans PriceReviewService::resubmit.
 *
 * Route `bookings/{booking}/price-review/resubmit` ou `producer/missions/{mission}/price-review/resubmit`.
 */
class ResubmitPriceReviewRequest extends FormRequest
{
    use PriceProofRules;

    private const MAX_UNSIGNED_INTEGER = 4294967295;

    public function authorize(): bool
    {
        $user = $this->user();
        $owner = $this->owner();

        if ($user === null || ! $user->userable instanceof Producer) {
            return false;
        }

        return $owner instanceof Booking
            ? $owner->producer_id === $user->id
            : $owner instanceof Mission && $owner->producer_id === $user->userable_id;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $owner = $this->owner();

        return [
            'valeur_produit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_UNSIGNED_INTEGER],
            // Description d'une prestation (1 000 caractères, sans coordonnées) ou d'une mission : absente,
            // elle ne change pas ; vidée, elle est refusée comme à la création. Un booking produit n'en a pas.
            'description' => match (true) {
                // Celle d'une mission prestation refuse les coordonnées, comme à la création (#333).
                $owner instanceof Mission && $owner->isPrestation() => ['sometimes', 'required', 'string', 'max:10000', new NoContactDetails],
                $owner instanceof Mission => ['sometimes', 'required', 'string', 'max:10000'],
                $owner?->isPrestation() === true => ['sometimes', 'required', 'string', 'max:1000', new NoContactDetails],
                default => ['nullable', 'string', 'max:1000', new NoContactDetails],
            },
            ...($owner instanceof Mission && $owner->isPrestation()
                ? ['prestation_description' => ['sometimes', 'required', 'string', 'max:1000', new NoContactDetails]]
                : []),
            ...$this->priceProofRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'valeur_produit.integer' => 'La valeur déclarée doit être un nombre entier.',
            'valeur_produit.min' => 'La valeur déclarée doit être supérieure ou égale à :min.',
            'valeur_produit.max' => 'La valeur déclarée est trop élevée.',
            'description.required' => $this->owner() instanceof Mission
                ? 'La description est obligatoire.'
                : 'La description de la prestation est obligatoire.',
            'description.max' => 'La description ne doit pas dépasser :max caractères.',
            'prestation_description.required' => 'La description de la prestation est obligatoire.',
            'prestation_description.max' => 'La description ne peut pas dépasser :max caractères.',
            ...$this->priceProofMessages(),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(fn (Validator $validator) => $this->validatePriceProofCount($validator));
    }

    public function owner(): Booking|Mission|null
    {
        $owner = $this->route('booking') ?? $this->route('mission');

        return $owner instanceof Booking || $owner instanceof Mission ? $owner : null;
    }
}
