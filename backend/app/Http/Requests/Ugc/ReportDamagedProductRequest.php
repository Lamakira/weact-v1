<?php

declare(strict_types=1);

namespace App\Http\Requests\Ugc;

use App\Enums\UgcDisputeReason;
use App\Enums\UgcDisputeType;
use App\Models\Face;
use App\Support\UploadedMedia;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

/**
 * Signalement d'un produit abîmé ou différent (#314) : un motif, 1 ou 2 photos (même règle que
 * les photos de réception) et un message. Filtre « est une Face » ; l'appartenance du deal est
 * vérifiée par UgcDisputePolicy::report dans le contrôleur.
 */
class ReportDamagedProductRequest extends FormRequest
{
    public const MAX_PHOTOS = 2;

    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->userable_type === Face::class;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', Rule::enum(UgcDisputeReason::class)->only(UgcDisputeReason::forType(UgcDisputeType::ProductDamaged))],
            'message' => ['required', 'string', 'max:1000'],
            'damage_photos' => ['required', 'array', 'min:1', 'max:'.self::MAX_PHOTOS],
            'damage_photos.*' => [
                File::image()
                    ->types(['jpg', 'jpeg', 'png'])
                    ->max(8 * 1024) // 8 Mo en Ko
                    ->rules([UploadedMedia::maxDimensions()]),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $chooseReason = 'Choisissez un motif dans la liste.';
        $addPhoto = 'Ajoutez une photo qui montre le problème.';

        return [
            'reason.required' => $chooseReason,
            'reason.string' => $chooseReason,
            'reason.enum' => $chooseReason,
            'message.required' => 'Écrivez un message pour l\'administrateur.',
            'message.string' => 'Écrivez un message pour l\'administrateur.',
            'message.max' => 'Le message ne peut pas dépasser 1 000 caractères.',
            'damage_photos.required' => $addPhoto,
            'damage_photos.array' => $addPhoto,
            'damage_photos.min' => $addPhoto,
            'damage_photos.max' => 'Vous ne pouvez joindre que :max photos.',
            'damage_photos.*.image' => 'Chaque photo doit être une image.',
            'damage_photos.*.mimes' => 'Chaque photo doit être au format JPG ou PNG.',
            'damage_photos.*.max' => 'Chaque photo ne doit pas dépasser 8 Mo.',
        ];
    }
}
