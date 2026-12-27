<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\UgcTunnelStatus;
use App\Models\Deliverable;
use App\Models\Shipment;
use App\Support\UgcPrestation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Moteur de deadlines UGC (AR3 — fondation posée en 3.3) : deadlines absolues
 * dérivées de timestamps serveur (NFR3) — le front ne calcule jamais le temps.
 * Périmètre 3.3 : deadline Unboxing dérivée de recu_le, exposée par
 * ShipmentResource (D-3.3.a). 4.1 persiste Deliverable.deadline_at à l'upload ;
 * 4.3 ajoute avisDeadlineFor (chrono Avis = validation Unboxing + 14 j). Le
 * progress/les seuils d'escalade (4.5/5.1) étendront ce service.
 *
 * Gel des délais (#314, C8) : chaque échéance n'est décalée que du temps passé en litige « produit
 * abîmé » pendant qu'elle courait : l'Unboxing ajoute tout `shipments.deadline_extension_seconds`, l'Avis
 * seulement ce qui s'est cumulé après la validation de l'Unboxing. Tant que `deadlines_paused_at` est posé, aucun
 * chrono ne court (progressFor() renvoie null : ni rappel, ni retard, ni suspension).
 */
class UgcDeadlineService
{
    /**
     * Échéance du livrable Unboxing : recu_le + ugc.deliverable_days.unboxing
     * jours (vidéo sur place d'une prestation : prestation_on_site, #320). Null tant que la
     * réception, ou le passage, n'est pas confirmé.
     */
    public function unboxingDeadlineFor(Shipment $shipment): ?Carbon
    {
        if ($shipment->recu_le === null) {
            return null;
        }

        return $shipment->recu_le->copy()
            ->addDays($this->deliverableDays($shipment, DeliverableKind::Unboxing))
            ->addSeconds($this->extensionOf($shipment));
    }

    /**
     * Échéance du livrable Avis : validation de l'Unboxing + ugc.deliverable_days.avis
     * jours (D-4.3.e ; architecture-ugc.md:177). Null tant que l'Unboxing n'est pas validé.
     * Dérivable sans ligne Avis (moteur de deadlines 4.5, état avis_pending).
     */
    public function avisDeadlineFor(Shipment $shipment): ?Carbon
    {
        $unboxing = $this->validatedUnboxingFor($shipment);

        if ($unboxing === null || $unboxing->validated_at === null) {
            return null;
        }

        return $unboxing->validated_at->copy()
            ->addDays($this->deliverableDays($shipment, DeliverableKind::Avis))
            ->addSeconds($this->avisExtensionOf($shipment));
    }

    /**
     * Durée du délai d'un livrable, en jours, selon la nature du deal : une prestation (#320) a ses
     * propres réglages (vidéo sur place, avis), un produit garde ceux de l'Unboxing et de l'Avis.
     */
    public function deliverableDays(Shipment $shipment, DeliverableKind $kind): int
    {
        if (UgcPrestation::is($shipment)) {
            return $kind === DeliverableKind::Unboxing
                ? (int) config('ugc.deliverable_days.prestation_on_site', 3)
                : (int) config('ugc.deliverable_days.prestation_avis', 7);
        }

        return $kind === DeliverableKind::Unboxing
            ? (int) config('ugc.deliverable_days.unboxing', 7)
            : (int) config('ugc.deliverable_days.avis', 14);
    }

    /**
     * Temps qui restait à la Face au moment où ses délais se sont arrêtés, en secondes. Null hors
     * pause ou sans chrono actif.
     */
    public function pausedRemainingSecondsFor(Shipment $shipment): ?int
    {
        if ($shipment->deadlines_paused_at === null) {
            return null;
        }
        $window = $this->chronoWindowFor($shipment);

        return $window === null
            ? null
            : max(0, $window['deadline']->getTimestamp() - $shipment->deadlines_paused_at->getTimestamp());
    }

    /** Temps déjà passé en litige « produit abîmé », ajouté à chaque échéance. */
    private function extensionOf(Shipment $shipment): int
    {
        return (int) $shipment->deadline_extension_seconds;
    }

    /**
     * Pause survenue pendant l'Avis seulement : la base retient le cumul au moment où l'Unboxing est
     * validé, temps déjà rendu à l'Unboxing (C8, user story 67).
     */
    public function avisExtensionOf(Shipment $shipment): int
    {
        return max(0, $this->extensionOf($shipment) - (int) $shipment->avis_extension_base_seconds);
    }

    /** Livrables déjà chargés avec le deal (listes) : aucune requête par ligne. Sinon, lecture en base. */
    private function validatedUnboxingFor(Shipment $shipment): ?Deliverable
    {
        $owner = $shipment->relationLoaded('owner') ? $shipment->getRelation('owner') : null;
        if ($owner instanceof Model && $owner->relationLoaded('deliverables')) {
            return $owner->getRelation('deliverables')->first(
                fn (Deliverable $deliverable): bool => $deliverable->kind === DeliverableKind::Unboxing
                    && $deliverable->validation_status === DeliverableValidationStatus::Validated,
            );
        }

        return Deliverable::query()
            ->where('owner_type', $shipment->owner_type)
            ->where('owner_id', $shipment->owner_id)
            ->where('kind', DeliverableKind::Unboxing)
            ->where('validation_status', DeliverableValidationStatus::Validated)
            ->first();
    }

    /**
     * Fenêtre du chrono ACTIF (upload dû par la Face), dérivée du tunnel_status.
     * Null hors des états où la Face doit uploader (received / avis_pending). 4.5.
     *
     * @return array{kind: DeliverableKind, start: Carbon, deadline: Carbon}|null
     */
    public function chronoWindowFor(Shipment $shipment): ?array
    {
        if ($shipment->tunnel_status === UgcTunnelStatus::Received) {
            $deadline = $this->unboxingDeadlineFor($shipment);
            if ($deadline === null || $shipment->recu_le === null) {
                return null;
            }

            // Le début glisse avec l'échéance : la progression reprend où elle s'était arrêtée.
            $start = $shipment->recu_le->copy()->addSeconds($this->extensionOf($shipment));

            return ['kind' => DeliverableKind::Unboxing, 'start' => $start, 'deadline' => $deadline];
        }

        if ($shipment->tunnel_status === UgcTunnelStatus::AvisPending) {
            $deadline = $this->avisDeadlineFor($shipment);
            if ($deadline === null) {
                return null;
            }
            // start = validated_at = deadline - avis days (réutilise avisDeadlineFor, pas de re-query).
            $start = $deadline->copy()->subDays($this->deliverableDays($shipment, DeliverableKind::Avis));

            return ['kind' => DeliverableKind::Avis, 'start' => $start, 'deadline' => $deadline];
        }

        return null;
    }

    /**
     * progress ∈ [0,1] du chrono actif (NFR3, serveur autoritatif). Null si pas de chrono actif, ou
     * délais arrêtés par un signalement « produit abîmé ». 4.5.
     */
    public function progressFor(Shipment $shipment, ?Carbon $now = null): ?float
    {
        if ($shipment->deadlines_paused_at !== null) {
            return null;
        }
        $window = $this->chronoWindowFor($shipment);
        if ($window === null) {
            return null;
        }
        $now ??= now();
        $span = $window['deadline']->getTimestamp() - $window['start']->getTimestamp();
        if ($span <= 0) {
            return 1.0;
        }

        return max(0.0, min(1.0, ($now->getTimestamp() - $window['start']->getTimestamp()) / $span));
    }

    /** Nb de paliers d'escalade franchis (0..N) selon ugc.deadline_escalation_thresholds. 4.5 / D-4.5.c. */
    public function escalationLevelFor(float $progress): int
    {
        $level = 0;
        foreach ((array) config('ugc.deadline_escalation_thresholds', [0.4, 0.6, 0.85]) as $threshold) {
            if ($progress >= (float) $threshold) {
                $level++;
            }
        }

        return $level;
    }
}
