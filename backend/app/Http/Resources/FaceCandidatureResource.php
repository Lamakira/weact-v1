<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\MissionType;
use App\Services\Ugc\UgcFacePay;
use App\Support\PrestationPlaceClosure;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * Resource for Face's candidature list view.
 *
 * Returns candidature with nested mission and producer summary data.
 * Motivation message is truncated for list display.
 *
 * @mixin \App\Models\Candidature
 */
class FaceCandidatureResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $mission = $this->mission;
        $producer = $mission?->producer;

        return [
            'id' => $this->uuid,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            // Statut effectif d'affichage (pending + mission plus publiée => mission_closed).
            'display_status' => $this->displayStatus(),
            'display_status_label' => $this->displayStatusLabel(),
            'message_motivation' => $this->message_motivation
                ? Str::limit($this->message_motivation, 100)
                : null,
            'created_at' => $this->created_at?->toIso8601String(),
            // Date-limite de reconfirmation (9-2, D-9.2.a) : source unique = config
            // ugc.reconfirm_window_hours (jamais dupliquée côté front). Non-null
            // seulement pour une candidature UGC acceptée non encore reconfirmée.
            'reconfirm_deadline' => $this->reconfirmDeadline()?->toIso8601String(),
            // Échéance de confirmation (lot B3) : non-null seulement pour une candidature cash `accepted`
            // non encore confirmée ; null si la mission n'est pas chargée (pas de lazy-load en liste).
            'confirmation_deadline' => $this->relationLoaded('mission') ? $this->confirmationDeadline()?->toIso8601String() : null,
            // Adresse exacte d'une prestation (#335) : clé absente tant que la place n'est pas confirmée, et une fois
            // close. Jamais dans MissionResource pour une Face. Null à domicile.
            'prestation_address' => $this->when(
                $this->relationLoaded('mission') && $this->revealsPrestationAddress(),
                fn () => $this->mission?->prestation_address,
            ),
            // Place prestation close (#341) : pourquoi, dans les mots de la Face. Clé absente sinon, jamais la raison brute.
            'place_closed' => $this->when(
                $this->relationLoaded('mission') && PrestationPlaceClosure::forFace($this->resource) !== null,
                fn () => PrestationPlaceClosure::forFace($this->resource),
            ),
            // Absence mission contestable (fenêtre 72 h) — clé omise si paymentEntry non chargée.
            'attendance_dispute' => $this->when(
                $this->relationLoaded('paymentEntry'),
                fn () => $this->attendanceDispute(),
            ),
            // Deal UGC : part de la Face rendue au Producteur, finir les vidéos ne paie plus rien.
            'face_pay_returned' => $this->when(
                UgcFacePay::isLoaded($this->resource),
                fn () => UgcFacePay::wasReturned($this->resource),
            ),
            // Notation côté Face (lot C8) : clés présentes seulement si `ratings` est préchargée.
            'can_rate' => $this->when(
                $this->relationLoaded('ratings'),
                fn () => $this->raterRatingPayload($request->user()?->id)['can_rate'],
            ),
            'my_rating' => $this->when(
                $this->relationLoaded('ratings'),
                fn () => $this->raterRatingPayload($request->user()?->id)['my_rating'],
            ),
            // Autorisation d'image : la Face doit signer pour confirmer (clé omise sans les relations chargées).
            'must_sign_image_contract' => $this->when(
                $this->mustSignImageContract() !== null,
                fn () => $this->mustSignImageContract(),
            ),
            'mission' => $this->whenLoaded('mission', fn () => [
                'id' => $mission?->uuid,
                'titre' => $mission?->titre,
                'date_tournage' => $mission?->date_tournage?->format('Y-m-d'),
                'lieu' => $mission?->lieu,
                'budget' => $mission?->budget,
                'type_compensation' => $mission?->type_compensation?->value,
                // « Vous recevez » : un produit ou une prestation (#334), null hors UGC.
                'ugc_nature' => $mission?->type_mission === MissionType::Ugc ? $mission->ugc_nature->value : null,
                // Lot F4 : carte UGC sans champ vide (« UGC · 2 vidéos », « Vous recevez »).
                'nom_produit' => $mission?->nom_produit,
                'nombre_videos' => $mission?->nombre_videos,
                'montant_remuneration' => $mission?->montant_remuneration,
            ]),
            'producer' => $this->when(
                $mission !== null && $mission->relationLoaded('producer') && $producer !== null,
                fn () => [
                    'id' => $producer?->uuid,
                    'display_name' => $producer?->display_name,
                    'type' => $producer?->currentType()?->value,
                    'profile_photo_url' => $producer?->profile_photo_url,
                    'profile_photo_thumbnail_url' => $producer?->thumbnail_url,
                ]
            ),
            'conversation_id' => $this->whenLoaded('conversation', fn () => $this->conversation?->uuid),
            'shipment' => new ShipmentResource($this->whenLoaded('shipment')),
            // Litige UGC : clé absente hors deal expédié, pour un tiers ou sans les relations préchargées.
            'ugc_dispute' => UgcDisputeContextResource::forViewer($this->resource, $request->user()),
            'deliverables' => DeliverableResource::collection($this->whenLoaded('deliverables')),
        ];
    }
}
