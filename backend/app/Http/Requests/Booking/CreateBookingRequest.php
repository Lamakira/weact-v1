<?php

declare(strict_types=1);

namespace App\Http\Requests\Booking;

use App\Enums\CompensationType;
use App\Enums\PrestationLocation;
use App\Enums\UgcNature;
use App\Http\Requests\ImageContract\ImageTermsRules;
use App\Http\Requests\Ugc\PriceProofRules;
use App\Models\Booking;
use App\Models\Face;
use App\Models\Mission;
use App\Models\Producer;
use App\Models\User;
use App\Rules\NoContactDetails;
use App\Services\FaceEntitlementService;
use App\Support\Money;
use App\Support\UploadedMedia;
use App\ValueObjects\BookingPricing;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\Validator;

class CreateBookingRequest extends FormRequest
{
    use ImageTermsRules;
    use PriceProofRules;

    private const MAX_UNSIGNED_INTEGER = 4294967295;

    /** Période de validité d'une prestation, en jours, bornes comprises (#319). */
    public const PRESTATION_MIN_DAYS = 7;

    public const PRESTATION_MAX_DAYS = 60;

    private ?Face $targetFace = null;

    private bool $targetFaceResolved = false;

    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->userable_type === Producer::class;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = [
            'face_id' => [
                'required',
                'string',
                'uuid',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $face = Face::where('uuid', $value)->first();
                    if (! $face) {
                        $fail('La Face sélectionnée n\'existe pas.');

                        return;
                    }
                    $user = User::where('userable_type', Face::class)
                        ->where('userable_id', $face->id)
                        ->first();
                    if (! $user) {
                        $fail('L\'utilisateur associé à cette Face est introuvable.');
                    }
                },
            ],
            // « Aujourd'hui » = jour calendaire du fuseau métier : une demande de dernière minute
            // (jour même) est permise, les échéances ont un plancher de 2 h (Booking::SHORT_NOTICE_MIN_HOURS).
            'date_debut' => ['required', 'date', 'after_or_equal:'.Mission::businessToday()],
            'date_fin' => ['required', 'date', 'after_or_equal:date_debut'],
            'duree_heures' => ['required', 'integer', 'min:4', 'max:720'],
            'type_contenu' => ['required', 'string', 'max:100'],
            'lieu' => ['required', 'string', 'max:100'],
            // Lot B12 : brief facultatif, sans coordonnées (le chat n'ouvre qu'après paiement).
            'message' => ['nullable', 'string', 'max:1000', new NoContactDetails],
        ];

        // UGC : compensation produit seul ou hybride.
        if ($this->input('type_contenu') === 'UGC') {
            // Une dotation UGC n'a ni lieu, ni dates, ni durée de tournage (la Face filme
            // chez elle, à son rythme) → on relâche ces champs cash en nullable pour l'UGC.
            $rules['date_debut'] = ['nullable', 'date', 'after_or_equal:'.Mission::businessToday()];
            $rules['date_fin'] = ['nullable', 'date', 'after_or_equal:date_debut'];
            $rules['duree_heures'] = ['nullable', 'integer', 'min:4', 'max:720'];
            $rules['lieu'] = ['nullable', 'string', 'max:100'];

            $rules['type_compensation'] = ['required', Rule::in(CompensationType::values())];
            // Nature (#319) : absente = produit (clients et bookings d'avant la prestation).
            $rules['ugc_nature'] = ['sometimes', 'string', Rule::enum(UgcNature::class)];
            // Nom et valeur d'une prestation réutilisent nom_produit et valeur_produit (contrat C6).
            $rules['nom_produit'] = ['required', 'string', 'max:255'];
            $rules['valeur_produit'] = ['required', 'integer', 'min:1', 'max:'.self::MAX_UNSIGNED_INTEGER];

            if ($this->isPrestation()) {
                // Lue par la Face avant le paiement : sans coordonnées, comme le brief (lot B12).
                $rules['prestation_description'] = ['required', 'string', 'max:1000', new NoContactDetails];
                $rules['prestation_location'] = ['required', 'string', Rule::enum(PrestationLocation::class)];
                $rules['prestation_address'] = ['required', 'string', 'max:255'];
                // « Aujourd'hui » = jour calendaire du fuseau métier. La durée (7 à 60 jours) est
                // contrôlée dans validatePrestationPeriod().
                $rules['validity_starts_on'] = ['required', 'date_format:Y-m-d', 'after_or_equal:'.Mission::businessToday()];
                $rules['validity_ends_on'] = ['required', 'date_format:Y-m-d', 'after_or_equal:validity_starts_on'];
            } else {
                // Photos produit (spec photos produit) : 1 à 2, obligatoires (décision PO
                // 2026-07-07, symétrie avec les photos de réception Face), calque album
                // (File::image jpg/png 8 Mo). Règles posées ICI (jamais dans le trait
                // partagé MissionValidationRules — leçon ugc-1-3). Une prestation n'en a pas.
                $rules['product_photos'] = ['required', 'array', 'min:1', 'max:2'];
                $rules['product_photos.*'] = [
                    File::image()
                        ->types(['jpg', 'jpeg', 'png'])
                        ->max(8 * 1024)
                        ->rules([UploadedMedia::maxDimensions()]), // 8 Mo en Ko
                ];
            }

            // Preuve de prix (#315) : facultative, fichiers et liens (règles partagées avec la mission).
            $rules = array_merge($rules, $this->priceProofRules());

            if ($this->input('type_compensation') === CompensationType::Hybrid->value) {
                $rules['nombre_videos'] = ['required', 'integer', 'min:2', 'max:20']; // était min:1 (ugc-4-0, option B)
                $rules['montant_remuneration'] = ['required', 'integer', 'min:1', 'max:'.self::MAX_UNSIGNED_INTEGER];
            }
            // Produit seul : nombre_videos forcé serveur à 2 (BookingService), montant_remuneration ignoré.
        }

        // Autorisation d'utilisation de l'image : conditions + signature du Producteur (code reçu
        // par e-mail). Le code lui-même est vérifié dans la transaction de création.
        if (config('image_contracts.enabled')) {
            $rules = array_merge($rules, $this->imageTermsRules());
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->imageTermsMessages() + $this->priceProofMessages() + $this->prestationMessages() + [
            'face_id.required' => 'La Face est obligatoire.',
            'face_id.exists' => 'La Face selectionnee n\'existe pas.',
            'date_debut.required' => 'La date de debut est obligatoire.',
            'date_debut.after_or_equal' => 'La date de début ne peut pas être dans le passé.',
            'date_fin.required' => 'La date de fin est obligatoire.',
            'date_fin.after_or_equal' => 'La date de fin doit etre le jour meme ou apres la date de debut.',
            'duree_heures.required' => 'La duree est obligatoire.',
            'duree_heures.min' => 'La duree minimale est de 4 heures.',
            'duree_heures.max' => 'La duree ne peut pas depasser :max heures.',
            'type_contenu.required' => 'Le type de contenu est obligatoire.',
            'type_contenu.max' => 'Le type de contenu ne peut pas depasser :max caracteres.',
            'lieu.required' => 'Le lieu de tournage est obligatoire.',
            'lieu.max' => 'Le lieu ne peut pas depasser :max caracteres.',
            'message.max' => 'Le message ne peut pas depasser :max caracteres.',
            'type_compensation.required' => 'Le type de compensation est obligatoire.',
            'type_compensation.in' => 'Le type de compensation est invalide.',
            'nom_produit.required' => 'Le nom du produit est obligatoire.',
            'nom_produit.max' => 'Le nom du produit ne peut pas dépasser :max caractères.',
            'valeur_produit.required' => 'La valeur du produit est obligatoire.',
            'valeur_produit.integer' => 'La valeur du produit doit être un nombre entier.',
            'valeur_produit.min' => 'La valeur du produit doit être supérieure ou égale à :min.',
            'valeur_produit.max' => 'La valeur du produit est trop élevée.',
            'nombre_videos.required' => 'Le nombre de vidéos est obligatoire.',
            'nombre_videos.integer' => 'Le nombre de vidéos doit être un nombre entier.',
            'nombre_videos.min' => 'Le nombre de vidéos doit être au moins de :min.',
            'nombre_videos.max' => 'Le nombre de vidéos ne peut pas dépasser :max.',
            'montant_remuneration.required' => 'Le montant de la rémunération est obligatoire.',
            'montant_remuneration.integer' => 'Le montant de la rémunération doit être un nombre entier.',
            'montant_remuneration.min' => 'Le montant de la rémunération doit être supérieur ou égal à :min.',
            'montant_remuneration.max' => 'Le montant de la rémunération est trop élevé.',
            'product_photos.required' => 'Au moins une photo du produit est requise.',
            'product_photos.array' => 'Les photos du produit doivent être une liste de fichiers.',
            'product_photos.min' => 'Au moins une photo du produit est requise.',
            'product_photos.max' => 'Vous ne pouvez joindre que :max photos du produit.',
            'product_photos.*.image' => 'Chaque photo du produit doit être une image.',
            'product_photos.*.mimes' => 'Chaque photo du produit doit être au format JPG ou PNG.',
            'product_photos.*.max' => 'Chaque photo du produit ne doit pas dépasser 8 Mo.',
        ];
    }

    /**
     * Textes d'un booking prestation (#319) : « prestation » et « valeur déclarée » à la place du produit.
     * Prioritaires sur les messages du produit (union de tableaux : la première clé gagne).
     *
     * @return array<string, string>
     */
    private function prestationMessages(): array
    {
        if (! $this->isPrestation()) {
            return [];
        }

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

    /** Booking UGC prestation (#319) : la nature est lue telle que reçue, la règle `ugc_nature` la valide. */
    private function isPrestation(): bool
    {
        return $this->input('type_contenu') === 'UGC'
            && $this->input('ugc_nature') === UgcNature::Prestation->value;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->validateFaceCanReceiveUgc($validator);
            $this->validateFacePaidOnlyPreference($validator);
            if ($this->input('type_contenu') === 'UGC') {
                $this->validatePriceProofCount($validator);
            }
            $this->validatePrestationPeriod($validator);

            $faceUuid = $this->input('face_id');
            $dateDebut = $this->input('date_debut');
            $dateFin = $this->input('date_fin');
            $dureeHeures = $this->integer('duree_heures');

            if (! is_string($faceUuid) || ! is_string($dateDebut) || ! is_string($dateFin) || $dureeHeures <= 0) {
                return;
            }

            $face = Face::where('uuid', $faceUuid)->first();
            $faceUser = $face ? User::where('userable_type', Face::class)->where('userable_id', $face->id)->first() : null;
            if (! $faceUser) {
                return;
            }
            $faceId = $faceUser->id;

            try {
                $start = CarbonImmutable::parse($dateDebut)->startOfDay();
                $end = CarbonImmutable::parse($dateFin)->endOfDay();
            } catch (\Throwable) {
                return;
            }

            $inclusiveDays = $start->startOfDay()->diffInDays($end->startOfDay()) + 1;
            $maxHoursForRange = $inclusiveDays * 8;

            if ($dureeHeures > $maxHoursForRange) {
                $validator->errors()->add(
                    'duree_heures',
                    "La duree selectionnee depasse le maximum de {$maxHoursForRange} heures pour cette plage de dates."
                );
            }

            $overlapExists = Booking::query()
                ->overlappingActiveForFace($faceId, $start, $end)
                ->exists();

            if ($overlapExists) {
                $validator->errors()->add(
                    'date_debut',
                    'Cette Face a deja un booking actif sur cette plage de dates.'
                );
            }

            $this->validateUgcTotalFitsStorage($validator);
        });
    }

    /**
     * Refuse la création d'un booking UGC pour une Face qui ne pourrait pas l'accepter
     * (non abonnée Pro+ ou suspendue) : sinon la commission serait encaissée pour rien.
     * Message volontairement neutre (ne révèle ni l'abonnement ni la suspension) et code
     * 422 standard — jamais UGC_SUBSCRIPTION_REQUIRED (le frontend y lit « vous devez vous abonner »).
     */
    private function validateFaceCanReceiveUgc(Validator $validator): void
    {
        if ($this->input('type_contenu') !== 'UGC') {
            return;
        }

        $face = $this->targetFace();
        if ($face && ! app(FaceEntitlementService::class)->canAccessUgc($face)) {
            $validator->errors()->add('type_contenu', "Cette Face n'est pas disponible pour les contenus UGC.");
        }
    }

    /**
     * Face en « UGC payants uniquement » : un booking UGC direct doit être « Produit + argent »
     * avec une rémunération brute d'au moins le minimum de config. Ne vaut qu'à la création
     * (les bookings existants, missions et candidatures ne passent pas ici). N'ajoute rien si
     * le champ porte déjà une erreur. Ne s'applique qu'à une Face qui a accès aux UGC : pour une
     * Face redescendue ou suspendue, seul le refus neutre sur type_contenu doit sortir (sinon une
     * erreur sur la compensation révélerait sa préférence).
     */
    private function validateFacePaidOnlyPreference(Validator $validator): void
    {
        $errors = $validator->errors();
        if ($this->input('type_contenu') !== 'UGC' || $errors->has('type_contenu')) {
            return;
        }

        $face = $this->targetFace();
        if (! $face || ! $face->ugc_paid_only || ! app(FaceEntitlementService::class)->canAccessUgc($face)) {
            return;
        }

        $min = (int) config('ugc.paid_only_min_amount');

        if ($this->input('type_compensation') !== CompensationType::Hybrid->value) {
            if (! $errors->has('type_compensation')) {
                // Même formule, nom propre à la nature : « UGC payant » pour une prestation.
                $formula = $this->isPrestation() ? 'UGC payant' : CompensationType::Hybrid->label();
                $errors->add('type_compensation', "Cette Face accepte uniquement les UGC payants\u{00A0}: choisissez «\u{00A0}{$formula}\u{00A0}».");
            }

            return;
        }

        if (! $errors->has('montant_remuneration') && $this->integer('montant_remuneration') < $min) {
            $errors->add('montant_remuneration', 'Le montant minimum pour cette Face est de '.Money::format($min).'.');
        }
    }

    /**
     * Période de validité d'une prestation : de 7 à 60 jours, bornes comprises (du 22/12 au 28/12 =
     * 7 jours). Le message donne la date de fin la plus proche qui serait acceptée.
     */
    private function validatePrestationPeriod(Validator $validator): void
    {
        $errors = $validator->errors();
        if (! $this->isPrestation() || $errors->has('validity_starts_on') || $errors->has('validity_ends_on')) {
            return;
        }

        $start = CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->input('validity_starts_on'));
        $end = CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->input('validity_ends_on'));
        if ($start === null || $end === null) {
            return;
        }

        $days = (int) $start->diffInDays($end) + 1;

        if ($days < self::PRESTATION_MIN_DAYS) {
            $earliest = $start->addDays(self::PRESTATION_MIN_DAYS - 1)->format('d/m/Y');
            $errors->add('validity_ends_on', 'Choisissez une période d’au moins '.self::PRESTATION_MIN_DAYS."\u{00A0}jours\u{00A0}: le {$earliest} au plus tôt.");
        } elseif ($days > self::PRESTATION_MAX_DAYS) {
            $latest = $start->addDays(self::PRESTATION_MAX_DAYS - 1)->format('d/m/Y');
            $errors->add('validity_ends_on', 'Choisissez une période de '.self::PRESTATION_MAX_DAYS."\u{00A0}jours au plus\u{00A0}: le {$latest} au plus tard.");
        }
    }

    /** Face visée par le booking, chargée une seule fois pour les contrôles UGC. */
    private function targetFace(): ?Face
    {
        if (! $this->targetFaceResolved) {
            $faceUuid = $this->input('face_id');
            $this->targetFace = is_string($faceUuid) ? Face::where('uuid', $faceUuid)->first() : null;
            $this->targetFaceResolved = true;
        }

        return $this->targetFace;
    }

    private function validateUgcTotalFitsStorage(Validator $validator): void
    {
        if ($this->input('type_contenu') !== 'UGC') {
            return;
        }

        if (
            $validator->errors()->has('type_compensation')
            || $validator->errors()->has('valeur_produit')
            || $validator->errors()->has('montant_remuneration')
        ) {
            return;
        }

        $valeurProduit = $this->integer('valeur_produit');
        if ($valeurProduit <= 0) {
            return;
        }

        $isHybrid = $this->input('type_compensation') === CompensationType::Hybrid->value;
        $montantRemuneration = $isHybrid ? $this->integer('montant_remuneration') : 0;

        // RH.2 : doit refléter le montant_total_producteur RÉELLEMENT persisté par
        // BookingService::createUgcBooking, sinon la colonne unsignedInteger peut déborder :
        //  - produit seul → commission sur la valeur produit (plancher inclus) = montant_total_producteur ;
        //  - hybride      → total = cash + frais service Producteur 10 % flat (BookingPricing). Le palier
        //    Face n'entre pas dans totalProducerPays (il ne réduit que le net Face) → faceCommissionRate=0.0
        //    donne le total EXACT sans coupler ce FormRequest à FaceEntitlementService.
        if ($isHybrid) {
            $total = (new BookingPricing($montantRemuneration, 0.0))->totalProducerPays;
        } else {
            $rate = (float) config('ugc.commission_rate');
            $floor = (int) config('ugc.commission_floor');
            $total = max($floor, (int) round($valeurProduit * $rate));
        }

        if ($total > self::MAX_UNSIGNED_INTEGER) {
            $validator->errors()->add(
                'montant_remuneration',
                'Le montant total du booking UGC est trop élevé.'
            );
        }
    }
}
