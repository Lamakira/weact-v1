<?php

declare(strict_types=1);

namespace App\Http\Requests\Mission;

use App\Enums\CompensationType;
use App\Enums\MissionType;
use App\Enums\PrestationLocation;
use App\Enums\UgcNature;
use App\Http\Requests\ImageContract\ImageTermsRules;
use App\Http\Requests\Ugc\PrestationRules;
use App\Http\Requests\Ugc\PriceProofRules;
use App\Models\Mission;
use App\Models\Producer;
use App\Rules\NoContactDetails;
use App\Support\UploadedMedia;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\Validator;

class StoreMissionRequest extends FormRequest
{
    use ImageTermsRules;
    use MissionValidationRules;
    use PrestationRules;
    use PriceProofRules;

    /**
     * Determine if the user is authorized to make this request.
     * Only Producers can create missions.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && $user->userable_type === Producer::class;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * For UGC missions the cash `budget` is dropped (derived server-side per
     * D-1.3.b) and the dotation rules are layered on top of the standard mission
     * rules. The shared MissionValidationRules trait is intentionally left
     * untouched (it also serves UpdateMissionRequest).
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = $this->missionRules();

        if ($this->input('type_mission') === MissionType::Ugc->value) {
            unset($rules['budget']); // dérivé serveur (montant_remuneration / 0) — D-1.3.b

            // Une mission UGC (dotation) n'a ni date, ni durée, ni lieu de tournage → on relâche
            // ces champs en nullable POUR L'UGC (le trait partagé MissionValidationRules reste strict).
            $rules['date_tournage'] = ['nullable', 'date', 'after:date_limite_candidature'];
            $rules['lieu'] = ['nullable', 'string', 'max:150'];
            $rules['duree'] = ['nullable', 'string', 'max:100'];

            $rules['type_compensation'] = ['required', Rule::in(CompensationType::values())];
            $rules['nom_produit'] = ['required', 'string', 'max:255'];
            $rules['valeur_produit'] = ['required', 'integer', 'min:1', 'max:4294967295'];

            // Nature (#333) : absente = produit, et les champs d'une prestation envoyés avec un produit sont
            // ignorés, comme pour un booking.
            $rules['ugc_nature'] = ['sometimes', 'string', Rule::enum(UgcNature::class)];

            if ($this->isPrestation()) {
                $rules = array_merge($rules, $this->prestationRules());
                // Ville et quartier (à domicile : ville où le Producteur se déplace), lus par tout le monde.
                $rules['lieu'] = ['required', 'string', 'max:150', new NoContactDetails];
                // Lus par toutes les Faces avant l'ouverture de la conversation. Une mission produit n'a pas cette
                // règle ; aucun de ces champs ne se modifie ensuite, sauf la description (ResubmitPriceReviewRequest).
                foreach (['titre', 'description', 'profil_recherche', 'nom_produit'] as $publicText) {
                    $rules[$publicText][] = new NoContactDetails;
                }
                // Adresse exacte : sur place seulement, jamais publique (Mission::$hidden).
                $rules['prestation_address'] = ['exclude_unless:prestation_location,'.PrestationLocation::OnSite->value, 'required', 'string', 'max:255'];
            } else {
                // Photos produit (spec photos produit) : 1 à 2, obligatoires (décision PO
                // 2026-07-07, symétrie avec les photos de réception Face), calque album
                // (File::image jpg/png 8 Mo). Règles posées ICI (jamais dans le trait
                // partagé MissionValidationRules — leçon ugc-1-3, UpdateMissionRequest
                // resterait sinon silencieusement ouvert à l'upload).
                $rules['product_photos'] = ['required', 'array', 'min:1', 'max:2'];
                $rules['product_photos.*'] = [
                    File::image()
                        ->types(['jpg', 'jpeg', 'png'])
                        ->max(8 * 1024)
                        ->rules([UploadedMedia::maxDimensions()]), // 8 Mo en Ko
                ];
            }

            // Preuve de prix (#315) : facultative, fichiers et liens (règles ici, jamais dans le trait partagé).
            $rules = array_merge($rules, $this->priceProofRules());

            if ($this->input('type_compensation') === CompensationType::Hybrid->value) {
                $rules['nombre_videos'] = ['required', 'integer', 'min:2', 'max:20']; // était min:1 (ugc-4-0, option B)
                $rules['montant_remuneration'] = ['required', 'integer', 'min:1', 'max:4294967295'];
            }
            // produit seul : nombre_videos forcé serveur à 2 (MissionService), montant_remuneration ignoré.
        }

        // Autorisation d'image : le Producteur signe UNE fois, à la publication (conditions + code reçu
        // par e-mail). Règles posées ICI sous le drapeau, jamais dans MissionValidationRules (ugc-1-3) :
        // UpdateMissionRequest n'accepte ni conditions ni signature. Le code est vérifié dans la
        // transaction de création (MissionService::createMission).
        if (config('image_contracts.enabled')) {
            $rules = array_merge($rules, $this->imageTermsRules());
        }

        return $rules;
    }

    /**
     * Get custom messages for validator errors in French.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return array_merge($this->missionMessages(), $this->imageTermsMessages(), [
            'type_compensation.required' => 'Le type de compensation est obligatoire.',
            'type_compensation.in' => 'Le type de compensation sélectionné est invalide.',
            'nom_produit.required' => 'Le nom du produit est obligatoire.',
            'nom_produit.max' => 'Le nom du produit ne peut pas dépasser :max caractères.',
            'valeur_produit.required' => 'La valeur du produit est obligatoire.',
            'valeur_produit.integer' => 'La valeur du produit doit être un nombre entier.',
            'valeur_produit.min' => 'La valeur du produit doit être un nombre positif.',
            'valeur_produit.max' => 'La valeur du produit dépasse le maximum autorisé.',
            'nombre_videos.required' => 'Le nombre de vidéos est obligatoire.',
            'nombre_videos.integer' => 'Le nombre de vidéos doit être un nombre entier.',
            'nombre_videos.min' => 'Le nombre de vidéos doit être au moins de :min.',
            'nombre_videos.max' => 'Le nombre de vidéos ne peut pas dépasser :max.',
            'montant_remuneration.required' => 'Le montant de la rémunération est obligatoire.',
            'montant_remuneration.integer' => 'Le montant de la rémunération doit être un nombre entier.',
            'montant_remuneration.min' => 'Le montant de la rémunération doit être un nombre positif.',
            'montant_remuneration.max' => 'Le montant de la rémunération dépasse le maximum autorisé.',
            'product_photos.required' => 'Au moins une photo du produit est requise.',
            'product_photos.array' => 'Les photos du produit doivent être une liste de fichiers.',
            'product_photos.min' => 'Au moins une photo du produit est requise.',
            'product_photos.max' => 'Vous ne pouvez joindre que :max photos du produit.',
            'product_photos.*.image' => 'Chaque photo du produit doit être une image.',
            'product_photos.*.mimes' => 'Chaque photo du produit doit être au format JPG ou PNG.',
            'product_photos.*.max' => 'Chaque photo du produit ne doit pas dépasser 8 Mo.',
        ], $this->priceProofMessages(), $this->isPrestation() ? $this->missionPrestationMessages() : []);
    }

    /**
     * Textes du booking prestation, sauf la ville et l'adresse, séparées sur une mission.
     *
     * @return array<string, string>
     */
    private function missionPrestationMessages(): array
    {
        return [
            ...$this->prestationMessages(),
            'lieu.required' => $this->input('prestation_location') === PrestationLocation::AtFaceHome->value
                ? 'La ville où vous vous déplacez est obligatoire.'
                : 'La ville et le quartier sont obligatoires.',
            'prestation_address.required' => 'L\'adresse exacte est obligatoire.',
        ];
    }

    /** Mission UGC prestation : la nature est lue telle que reçue, la règle `ugc_nature` la valide. */
    private function isPrestation(): bool
    {
        return $this->input('type_mission') === MissionType::Ugc->value
            && $this->input('ugc_nature') === UgcNature::Prestation->value;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('type_mission') === MissionType::Ugc->value) {
                $this->validatePriceProofCount($validator);
            }
            if ($this->isPrestation()) {
                $this->validatePrestationPeriod($validator);
                $this->validatePrestationDeadline($validator);
            }
        });
    }

    /**
     * Clôture des candidatures au plus tard N jours avant le dernier jour de la période, même si la période
     * est elle-même refusée : le Producteur corrige les deux d'un coup.
     */
    private function validatePrestationDeadline(Validator $validator): void
    {
        $errors = $validator->errors();
        $endsOn = $this->input('validity_ends_on');
        if (! is_string($endsOn) || ! CarbonImmutable::canBeCreatedFromFormat($endsOn, 'Y-m-d')) {
            return;
        }

        // Aucune date possible : la dernière est déjà passée (la clôture vient après aujourd'hui, au Bénin). La période
        // se corrige, pas la clôture.
        if (Mission::latestPrestationDeadline($endsOn)->toDateString() <= Mission::businessToday()) {
            if (! $errors->has('validity_ends_on')) {
                $margin = Mission::prestationApplicationMarginDays();
                $earliest = CarbonImmutable::parse(Mission::businessToday())->addDays(1 + $margin)->format('d/m/Y');
                $errors->add('validity_ends_on', "Choisissez une fin au plus tôt le {$earliest}\u{00A0}: les candidatures se clôturent au moins {$margin}\u{00A0}jours avant.");
            }

            return;
        }

        if ($errors->has('date_limite_candidature')) {
            return;
        }

        $error = Mission::prestationDeadlineError((string) $this->input('date_limite_candidature'), $endsOn);
        if ($error !== null) {
            $errors->add('date_limite_candidature', $error);
        }
    }
}
