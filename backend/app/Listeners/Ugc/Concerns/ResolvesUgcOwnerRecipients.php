<?php

declare(strict_types=1);

namespace App\Listeners\Ugc\Concerns;

use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\Face;
use App\Models\Producer;
use App\Models\Shipment;
use App\Models\User;

/**
 * Résolution owner → destinataire des messages d'un deal UGC, dans l'app et par e-mail.
 *
 * Source unique : un compte supprimé (anonymisé, la ligne `users` reste) n'a pas de destinataire,
 * donc ne reçoit plus rien au sujet d'un deal (#282).
 *
 * Les events du tunnel portent un Shipment/Deliverable dont l'`owner()` est polymorphe. La jointure
 * vers le User diffère selon son type (« piège FK n°1 / 2.4 ») :
 *   - Booking     : face_id / producer_id = users.id
 *   - Candidature : candidature.face_id = faces.id, mission.producer_id = producers.id
 *
 * Candidature à `mission` null : `faceEmailFor` et `producerEmailFor` renvoient '', le listener
 * saute. Les helpers d'affichage ne s'exécutent donc qu'avec une mission.
 */
trait ResolvesUgcOwnerRecipients
{
    /**
     * Charge et NARROW l'owner polymorphe d'un Shipment/Deliverable vers le type
     * exact attendu par les helpers ci-dessous. Un owner d'un autre type (jamais
     * en pratique) ⇒ null ⇒ le listener saute via la garde email-vide.
     */
    protected function ugcOwnerFrom(Shipment|Deliverable $carrier): Booking|Candidature|null
    {
        $carrier->loadMissing('owner');
        $owner = $carrier->owner;

        return $owner instanceof Booking || $owner instanceof Candidature ? $owner : null;
    }

    /** Compte de la Face du deal ; null s'il a été supprimé : plus personne ne lit ses messages. */
    protected function faceUserFor(Booking|Candidature|null $owner): ?User
    {
        return match (true) {
            $owner instanceof Booking => $this->reachable($owner->loadMissing('face')->face), // face_id = users.id
            $owner instanceof Candidature => $this->userOfProfile(Face::class, $owner->face_id), // face_id = faces.id
            default => null,
        };
    }

    /** Compte du Producteur du deal ; null s'il a été supprimé. */
    protected function producerUserFor(Booking|Candidature|null $owner): ?User
    {
        return match (true) {
            $owner instanceof Booking => $this->reachable($owner->loadMissing('producer')->producer), // producer_id = users.id
            $owner instanceof Candidature => $this->userOfProfile(
                Producer::class,
                $owner->loadMissing('mission')->mission?->producer_id, // mission.producer_id = producers.id
            ),
            default => null,
        };
    }

    /**
     * Compte d'un profil Face ou Producer ; null s'il a été supprimé.
     *
     * @param  class-string<Face|Producer>  $type
     */
    protected function userOfProfile(string $type, ?int $profileId): ?User
    {
        return $this->reachable(
            User::query()->where('userable_type', $type)->where('userable_id', $profileId)->first(),
        );
    }

    private function reachable(?User $user): ?User
    {
        return $user === null || User::isAnonymizedEmail((string) $user->email) ? null : $user;
    }

    protected function faceEmailFor(Booking|Candidature|null $owner): string
    {
        return $this->lacksMission($owner) ? '' : trim((string) $this->faceUserFor($owner)?->email);
    }

    protected function producerEmailFor(Booking|Candidature|null $owner): string
    {
        return $this->lacksMission($owner) ? '' : trim((string) $this->producerUserFor($owner)?->email);
    }

    /** Candidature sans mission : le contenu de l'e-mail n'est pas constructible. */
    private function lacksMission(Booking|Candidature|null $owner): bool
    {
        return $owner instanceof Candidature && $owner->loadMissing('mission')->mission === null;
    }

    /**
     * Nom du produit. Appelé post-garde email-vide ⇒ pour une candidature, `mission`
     * est déjà non-null (faceEmailFor/producerEmailFor ont renvoyé '' sinon).
     */
    protected function productNameFor(Booking|Candidature|null $owner): string
    {
        if ($owner instanceof Booking) {
            return (string) $owner->nom_produit;
        }

        if ($owner instanceof Candidature) {
            $owner->loadMissing('mission');
            $mission = $owner->mission;

            return $mission !== null ? (string) $mission->nom_produit : '';
        }

        return '';
    }

    protected function producerNameFor(Booking|Candidature|null $owner): string
    {
        if ($owner instanceof Booking) {
            $owner->loadMissing('producer.userable');

            return (string) data_get($owner, 'producer.userable.display_name', ''); // User→userable→Producer
        }

        if ($owner instanceof Candidature) {
            $owner->loadMissing('mission.producer');

            return (string) data_get($owner, 'mission.producer.display_name', ''); // Mission→producer (belongsTo Producer)
        }

        return '';
    }

    protected function faceNameFor(Booking|Candidature|null $owner): string
    {
        if ($owner instanceof Booking) {
            $owner->loadMissing('face.userable');

            return (string) data_get($owner, 'face.userable.display_name', ''); // User→userable→Face
        }

        if ($owner instanceof Candidature) {
            $owner->loadMissing('face');

            return (string) data_get($owner, 'face.display_name', ''); // candidature.face = belongsTo(Face)
        }

        return '';
    }

    /**
     * URL CTA = deep-link du deal, qui dépend du RÔLE destinataire (pas dérivable
     * de $owner seul) ⇒ 2 helpers. Mapping repris des `$url` in-app jumeaux, préfixé
     * par frontend_url (le in-app stocke des URL relatives ; l'email a besoin de l'absolu).
     */
    protected function faceDealUrlFor(Booking|Candidature|null $owner): string
    {
        $base = rtrim((string) config('app.frontend_url'), '/');

        if ($owner instanceof Booking) {
            return $base.'/face/bookings/'.$owner->uuid;
        }

        if ($owner instanceof Candidature) {
            $owner->loadMissing('mission');
            $mission = $owner->mission;

            return $base.'/face/missions/'.($mission !== null ? $mission->uuid : '');
        }

        return $base;
    }

    protected function producerDealUrlFor(Booking|Candidature|null $owner): string
    {
        $base = rtrim((string) config('app.frontend_url'), '/');

        if ($owner instanceof Booking) {
            return $base.'/producer/bookings/'.$owner->uuid;
        }

        if ($owner instanceof Candidature) {
            $owner->loadMissing('mission');
            $mission = $owner->mission;

            return $base.'/producer/missions/'.($mission !== null ? $mission->uuid : '').'?tab=candidatures';
        }

        return $base;
    }

    /** En tête de phrase : le nom du Producteur, ou son rôle s'il n'a pas de nom affichable. */
    protected function producerSubjectFor(Booking|Candidature|null $owner): string
    {
        return $this->producerNameFor($owner) ?: 'Le Producteur';
    }

    /** En tête de phrase : le nom de la Face, ou son rôle si elle n'a pas de nom affichable. */
    protected function faceSubjectFor(Booking|Candidature|null $owner): string
    {
        return $this->faceNameFor($owner) ?: 'La Face';
    }
}
