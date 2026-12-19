<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasRouteUuid;
use App\Enums\DeliverableValidationStatus;
use App\Enums\PriceValueAnswer;
use App\Enums\UgcTunnelStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Expédition d'un deal UGC (tunnel étape 3) — owner polymorphe :
 * Booking (deal direct) | Candidature (Face engagée sur mission UGC).
 * Porte le micro-tunnel post-expédition via tunnel_status (D-3.1.a).
 * Snapshot destinataire figé à la confirmation (D-3.1.f).
 * Booking prestation (#319) : ligne créée à l'acceptation en `awaiting_visit`, sans transporteur,
 * numéro de suivi, date d'envoi ni destinataire (colonnes nulles, toujours remplies pour un produit).
 *
 * @property int $id
 * @property string $uuid
 * @property string $owner_type
 * @property int $owner_id
 * @property string|null $transporteur
 * @property string|null $numero_suivi
 * @property string|null $note_envoi
 * @property \App\Enums\UgcTunnelStatus $tunnel_status
 * @property \Illuminate\Support\Carbon|null $shipped_at
 * @property \Illuminate\Support\Carbon|null $recu_le
 * @property \Illuminate\Support\Carbon|null $deadlines_paused_at
 * @property int $deadline_extension_seconds
 * @property int $avis_extension_base_seconds
 * @property int $last_notified_threshold
 * @property string|null $destinataire_nom
 * @property string|null $destinataire_ville
 * @property string|null $destinataire_pays
 * @property \App\Enums\PriceValueAnswer|null $value_answer
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Booking|Candidature|null $owner
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ProductPhoto> $receptionPhotos
 */
class Shipment extends Model
{
    use HasRouteUuid;

    /**
     * Clés morph volontairement HORS fillable : posées par la relation
     * $owner->shipment()->create(), jamais mass-assignées depuis l'input.
     *
     * @var list<string>
     */
    protected $fillable = [
        'transporteur',
        'numero_suivi',
        'note_envoi',
        'tunnel_status',
        'shipped_at',
        'recu_le',
        'deadlines_paused_at',
        'deadline_extension_seconds',
        'avis_extension_base_seconds',
        'last_notified_threshold',
        'destinataire_nom',
        'destinataire_ville',
        'destinataire_pays',
        'value_answer',
    ];

    /**
     * Réponse de la Face à la question de valeur (#317) : réservée à l'admin, jamais sérialisée
     * vers le Producteur, même par un toArray() brut.
     *
     * @var list<string>
     */
    protected $hidden = [
        'value_answer',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tunnel_status' => UgcTunnelStatus::class,
            'value_answer' => PriceValueAnswer::class,
            'shipped_at' => 'datetime',
            'recu_le' => 'datetime',
            'deadlines_paused_at' => 'datetime',
            'deadline_extension_seconds' => 'integer',
            'avis_extension_base_seconds' => 'integer',
            'last_notified_threshold' => 'integer',
        ];
    }

    /**
     * Réception du produit, confirmée par la Face ou enregistrée sur décision de l'admin : `recu_le`
     * ancre le délai de l'Unboxing. L'appelant tient le verrou de l'envoi.
     */
    public function markReceivedAt(CarbonInterface $at): void
    {
        $this->update(['tunnel_status' => UgcTunnelStatus::Received, 'recu_le' => $at]);
    }

    /**
     * Délais de la Face arrêtés : un signalement « produit abîmé » est ouvert (#314). Aucun rappel,
     * retard ni suspension tant que c'est vrai. L'appelant tient le verrou de l'envoi.
     */
    public function pauseDeadlines(): void
    {
        if ($this->deadlines_paused_at === null) {
            $this->update(['deadlines_paused_at' => now()]);
        }
    }

    /**
     * Les délais repartent du temps qui restait au signalement : le temps passé en pause s'ajoute à
     * chaque échéance. Sans pause en cours, rien. L'appelant tient le verrou de l'envoi.
     */
    public function resumeDeadlines(): void
    {
        if ($this->deadlines_paused_at === null) {
            return;
        }

        $paused = max(0, now()->getTimestamp() - $this->deadlines_paused_at->getTimestamp());
        $this->update([
            'deadline_extension_seconds' => (int) $this->deadline_extension_seconds + $paused,
            'deadlines_paused_at' => null,
        ]);

        // La vidéo qui attendait le Producteur n'a pas pu être traitée : son échéance de revue recule.
        Deliverable::query()
            ->where('owner_type', $this->owner_type)
            ->where('owner_id', $this->owner_id)
            ->where('validation_status', DeliverableValidationStatus::InReview->value)
            ->increment('review_paused_seconds', $paused);
    }

    public function deadlinesArePaused(): bool
    {
        return $this->deadlines_paused_at !== null;
    }

    /** La décision de l'admin sur un litige a clos le deal : état final, plus rien n'est attendu. */
    public function isClosedByDispute(): bool
    {
        return $this->tunnel_status === UgcTunnelStatus::ClosedByDispute;
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Toutes les photos produit portées par ce Shipment — relation générique
     * utilisée par ProductPhotoService::attach() ($owner->productPhotos()->create()).
     * Un Shipment ne porte que des photos de réception (kind='reception').
     */
    public function productPhotos(): MorphMany
    {
        return $this->morphMany(ProductPhoto::class, 'owner')->orderBy('position');
    }

    /**
     * Photos de réception (preuve « produit reçu » uploadée par la Face à la
     * confirmation) — morphMany filtrée kind='reception', exposée aux deux
     * parties via ShipmentResource (whenLoaded).
     */
    public function receptionPhotos(): MorphMany
    {
        return $this->morphMany(ProductPhoto::class, 'owner')
            ->where('kind', 'reception')
            ->orderBy('position');
    }

    /**
     * Envois dont la Face doit déposer une vidéo maintenant (Unboxing après réception, Avis attendu). Pendant un
     * signalement « produit abîmé » (#314), ses délais sont arrêtés : rien n'est attendu d'elle.
     *
     * Statique : s'emploie dans les `whereHas('shipment')` des bookings et des candidatures.
     *
     * @param  Builder<covariant Model>  $query
     */
    public static function whereFaceVideoExpected(Builder $query): void
    {
        $query->whereIn('tunnel_status', [UgcTunnelStatus::Received->value, UgcTunnelStatus::AvisPending->value])
            ->whereNull('deadlines_paused_at');
    }
}
