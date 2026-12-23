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
 * Confirmation de passage d'une prestation, booking (#320) ou place de mission (#336) : 1 ou 2 photos
 * prises sur place, même règle que les photos de réception (ConfirmReceiptRequest), et la question de
 * valeur sur un deal du nouveau régime.
 *
 * authorize() vérifie « est une Face » ET la propriété du deal avant la validation : une Face
 * étrangère reçoit 403, jamais le contrat photos.
 */
class ConfirmVisitRequest extends FormRequest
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
            'visit_photos' => ['required', 'array', 'min:1', 'max:2'],
            'visit_photos.*' => [
                File::image()
                    ->types(['jpg', 'jpeg', 'png'])
                    ->max(8 * 1024)
                    ->rules([UploadedMedia::maxDimensions()]), // 8 Mo en Ko
            ],
            'value_answer' => [
                Rule::requiredIf(fn (): bool => $this->requiresValueAnswer()),
                'nullable',
                Rule::enum(PriceValueAnswer::class),
            ],
        ];
    }

    /**
     * Seulement tant que le passage reste à confirmer : un passage déjà confirmé, ou un deal qui
     * n'attend pas de passage, garde son propre refus (ALREADY_VISITED, INVALID_STATUS).
     */
    private function requiresValueAnswer(): bool
    {
        $shipment = $this->route('shipment');

        if (! $shipment instanceof Shipment
            || $shipment->recu_le !== null
            || $shipment->tunnel_status !== UgcTunnelStatus::AwaitingVisit) {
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
            'visit_photos.required' => 'Ajoutez au moins une photo de votre passage.',
            'visit_photos.array' => 'Les photos de votre passage doivent être une liste de fichiers.',
            'visit_photos.min' => 'Ajoutez au moins une photo de votre passage.',
            'visit_photos.max' => 'Vous ne pouvez joindre que :max photos de votre passage.',
            'visit_photos.*.image' => 'Chaque photo de votre passage doit être une image.',
            'visit_photos.*.mimes' => 'Chaque photo de votre passage doit être au format JPG ou PNG.',
            'visit_photos.*.max' => 'Chaque photo de votre passage ne doit pas dépasser 8 Mo.',
            'value_answer.required' => 'Dites si la valeur annoncée correspond à la prestation reçue.',
            'value_answer.enum' => 'Choisissez « Oui », « Non » ou « Je ne sais pas ».',
        ];
    }
}
