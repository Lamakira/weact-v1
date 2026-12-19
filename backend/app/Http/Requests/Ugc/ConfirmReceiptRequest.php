<?php

declare(strict_types=1);

namespace App\Http\Requests\Ugc;

use App\Enums\PriceValueAnswer;
use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Shipment;
use App\Services\Ugc\ReliabilityReportService;
use App\Support\UploadedMedia;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

/**
 * Validation des photos de réception UGC (calque AddAlbumPhotoRequest +
 * UploadDeliverableRequest). 1 à 2 photos JPG/PNG obligatoires — le cœur de la
 * preuve « produit reçu » (spec réception).
 *
 * authorize() vérifie « est une Face » ET la propriété du deal (policy
 * confirmReceipt) : le 403 d'autorisation doit précéder le 422 de validation,
 * pour qu'une Face non-propriétaire n'apprenne pas le contrat photos via un
 * message de validation. Le contrôleur conserve son Gate::authorize en
 * défense-en-profondeur.
 */
class ConfirmReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null
            || $user->userable_type !== Face::class
            || $user->userable_id === null) {
            return false;
        }

        $shipment = $this->route('shipment');

        return $shipment instanceof Shipment
            && Gate::forUser($user)->allows('confirmReceipt', $shipment);
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'reception_photos' => ['required', 'array', 'min:1', 'max:2'],
            'reception_photos.*' => [
                File::image()
                    ->types(['jpg', 'jpeg', 'png'])
                    ->max(8 * 1024)
                    ->rules([UploadedMedia::maxDimensions()]), // 8 Mo en Ko
            ],
            // Question de valeur (#317) : obligatoire sur un deal du nouveau régime, sans effet sinon.
            'value_answer' => [
                Rule::requiredIf(fn (): bool => $this->requiresValueAnswer()),
                'nullable',
                Rule::enum(PriceValueAnswer::class),
            ],
        ];
    }

    /**
     * Seulement quand la réception est encore à confirmer : un deal déjà reçu, ou une prestation
     * en attente de passage, garde son propre refus (ALREADY_RECEIVED, INVALID_STATUS).
     */
    private function requiresValueAnswer(): bool
    {
        $shipment = $this->route('shipment');

        if (! $shipment instanceof Shipment
            || $shipment->recu_le !== null
            || $shipment->tunnel_status !== UgcTunnelStatus::Shipped) {
            return false;
        }

        $deal = $shipment->owner;

        return ($deal instanceof Booking || $deal instanceof Candidature)
            && app(ReliabilityReportService::class)->requiresAnswer($deal);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reception_photos.required' => 'Au moins une photo du produit reçu est requise.',
            'reception_photos.array' => 'Les photos de réception doivent être une liste de fichiers.',
            'reception_photos.min' => 'Au moins une photo du produit reçu est requise.',
            'reception_photos.max' => 'Vous ne pouvez joindre que :max photos de réception.',
            'reception_photos.*.image' => 'Chaque photo de réception doit être une image.',
            'reception_photos.*.mimes' => 'Chaque photo de réception doit être au format JPG ou PNG.',
            'reception_photos.*.max' => 'Chaque photo de réception ne doit pas dépasser 8 Mo.',
            'value_answer.required' => 'Dites si la valeur annoncée correspond au produit reçu.',
            'value_answer.enum' => 'Choisissez « Oui », « Non » ou « Je ne sais pas ».',
        ];
    }
}
