<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Producer;
use App\Models\UgcDispute;
use App\Models\User;
use App\Services\FaceEntitlementService;
use App\Services\Ugc\UgcDisputeAmounts;
use App\Services\Ugc\UgcDisputeEligibility;
use App\Services\Ugc\UgcRefundService;
use App\Support\UgcPrestation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/**
 * Bloc `ugc_dispute` d'un deal UGC expédié ou d'une prestation confirmée, pour l'une de ses deux
 * parties : le droit de contester (Producteur) ou de signaler un produit non reçu ou abîmé (Face),
 * sur une prestation (#321) celui de signaler une fausse confirmation de passage (Producteur) ou une
 * prestation non assurée (Face), la suspension de la Face (pour elle seule) et les litiges du deal,
 * du plus récent au plus ancien.
 *
 * Confidentialité : `message` n'est présent que pour l'auteur du litige. L'autre partie ne
 * reçoit pas la clé, même vide.
 *
 * @property Booking|Candidature $resource
 */
class UgcDisputeContextResource extends JsonResource
{
    private const PRODUCER = 'producer';

    private const FACE = 'face';

    private function __construct(
        Booking|Candidature $deal,
        private readonly User $viewer,
        private readonly string $side,
    ) {
        parent::__construct($deal);
    }

    /** Ce que `forViewer` lit : l'envoi, les litiges, et la mission d'une place (son Producteur, sa nature). */
    public static function loadDeal(Booking|Candidature $deal): Booking|Candidature
    {
        return $deal->load($deal instanceof Candidature ? ['shipment', 'ugcDisputes', 'mission'] : ['shipment', 'ugcDisputes']);
    }

    /**
     * Le bloc, ou une clé absente : lecteur hors du deal, produit pas encore expédié, deal sans suivi, ou
     * relations `shipment` et `ugcDisputes` non préchargées (jamais de chargement à la demande, une
     * liste ne coûte aucune requête par ligne). Une place demande aussi `mission`, qui dit si c'est une
     * prestation (#340).
     */
    public static function forViewer(Booking|Candidature $deal, mixed $viewer): self|MissingValue
    {
        if (! $viewer instanceof User
            || ! $deal->relationLoaded('shipment')
            || ! $deal->relationLoaded('ugcDisputes')
            || $deal->shipment === null
            // Une prestation n'est jamais expédiée : son suivi existe dès le paiement (#319, #321).
            || ($deal->shipment->shipped_at === null && ! self::isKnownPrestation($deal))) {
            return new MissingValue;
        }

        $side = self::sideOf($deal, $viewer);

        return $side === null ? new MissingValue : new self($deal, $viewer, $side);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'contest' => $this->side === self::PRODUCER ? $this->contest() : null,
            'report' => $this->side === self::FACE ? $this->report() : null,
            'damage' => $this->side === self::FACE ? $this->damage() : null,
            // Prestation (#321, #340) ; null sur un produit.
            'false_visit' => $this->side === self::PRODUCER && UgcPrestation::is($this->resource)
                ? $this->window(app(UgcDisputeEligibility::class)->falseVisit($this->resource))
                : null,
            'not_provided' => $this->side === self::FACE && UgcPrestation::is($this->resource)
                ? $this->window(app(UgcDisputeEligibility::class)->notProvided($this->resource))
                : null,
            'disputes' => $this->resource->ugcDisputes
                ->map(fn (UgcDispute $dispute): array => $this->dispute($dispute))
                ->values()
                ->all(),
            // Par ce deal ou un autre. Clé absente pour le Producteur : la suspension ne le regarde pas.
            ...($this->side === self::FACE ? ['is_suspended' => $this->isViewerSuspended()] : []),
        ];
    }

    /** Lu une seule fois par réponse : une liste ne coûte aucune requête par ligne. */
    private function isViewerSuspended(): bool
    {
        $deal = $this->resource;
        // La liste des bookings a déjà chargé cette Face et sa suspension (Booking::partiesEagerLoad).
        $party = $deal instanceof Booking && $deal->relationLoaded('face') && $deal->face?->relationLoaded('userable')
            ? $deal->face->userable
            : null;
        $face = $party instanceof Face && $party->relationLoaded('activeUgcSuspension') ? $party : $this->viewer->userable;

        return $face instanceof Face
            && app(FaceEntitlementService::class)->isUgcSuspended($face->loadMissing('activeUgcSuspension'));
    }

    /**
     * @return array{allowed: bool, deadline_at: string|null, blocked_reason: string|null}
     */
    private function contest(): array
    {
        $check = app(UgcDisputeEligibility::class)->contest($this->resource);

        return [
            'allowed' => $check['allowed'],
            'deadline_at' => $check['deadline_at']?->toIso8601String(),
            'blocked_reason' => $check['blocked_reason'],
        ];
    }

    /**
     * @return array{allowed: bool, available_at: string|null, blocked_reason: string|null}
     */
    private function report(): array
    {
        $check = app(UgcDisputeEligibility::class)->report($this->resource);

        return [
            'allowed' => $check['allowed'],
            'available_at' => $check['available_at']?->toIso8601String(),
            'blocked_reason' => $check['blocked_reason'],
        ];
    }

    /**
     * Droit de signaler un produit abîmé ou différent (#314), et jusqu'à quand.
     *
     * @return array{allowed: bool, deadline_at: string|null, blocked_reason: string|null}
     */
    private function damage(): array
    {
        $check = app(UgcDisputeEligibility::class)->damage($this->resource);

        return [
            'allowed' => $check['allowed'],
            'deadline_at' => $check['deadline_at']?->toIso8601String(),
            'blocked_reason' => $check['blocked_reason'],
        ];
    }

    /**
     * @param  array{allowed: bool, deadline_at: \Carbon\CarbonInterface|null, blocked_reason: string|null}  $check
     * @return array{allowed: bool, deadline_at: string|null, blocked_reason: string|null}
     */
    private function window(array $check): array
    {
        return [
            'allowed' => $check['allowed'],
            'deadline_at' => $check['deadline_at']?->toIso8601String(),
            'blocked_reason' => $check['blocked_reason'],
        ];
    }

    /** Sans la mission d'une place déjà chargée, on n'en sait rien : jamais de requête par ligne. */
    private static function isKnownPrestation(Booking|Candidature $deal): bool
    {
        return ($deal instanceof Booking || $deal->relationLoaded('mission')) && UgcPrestation::is($deal);
    }

    /**
     * @return array<string, mixed>
     */
    private function dispute(UgcDispute $dispute): array
    {
        $isAuthor = $dispute->opened_by_user_id === $this->viewer->id;

        return [
            'id' => $dispute->uuid,
            'type' => $dispute->type->value,
            'type_label' => $dispute->type->label(),
            'status' => $dispute->status->value,
            'status_label' => $dispute->status->label(),
            'opened_by' => $dispute->type->openedBy(),
            'is_author' => $isAuthor,
            'reason' => $dispute->reason?->value,
            'reason_label' => $dispute->reasonLabel($this->resource),
            ...($isAuthor ? ['message' => $dispute->message] : []),
            'opened_at' => $dispute->opened_at->toIso8601String(),
            'withdrawn_at' => $dispute->withdrawn_at?->toIso8601String(),
            'resolved_at' => $dispute->resolved_at?->toIso8601String(),
            'outcome' => $dispute->outcome?->value,
            'admin_note' => $dispute->admin_note,
            // L'argent rendu et gardé ne regarde que le Producteur.
            'amounts' => $this->side === self::PRODUCER
                ? app(UgcDisputeAmounts::class)->closingBalance($this->resource, $dispute)
                : null,
            'place' => $this->place($dispute),
            // Booking clos parce que la Face a supprimé son compte : ce que le Producteur a reçu, ou ce que son
            // retrait rendrait. Clés absentes pour la Face.
            ...($this->side === self::PRODUCER ? [
                'face_gone_refund' => $dispute->goneFaceRefund($this->resource),
                'withdrawal_refund' => $this->withdrawalRefund($dispute),
            ] : $this->withdrawalEffect($dispute)),
        ];
    }

    /**
     * Sur une prestation non assurée encore ouverte, pour la Face : la période finie, elle ne peut plus confirmer
     * son passage, et retirer son signalement laisse le booking ou la place se clore à `no_show_closes_at`.
     *
     * @return array{withdrawal_closes_booking?: bool}
     */
    private function withdrawalEffect(UgcDispute $dispute): array
    {
        $deal = $this->resource;
        if ($dispute->type !== UgcDisputeType::PrestationNotProvided || $dispute->status !== UgcDisputeStatus::Open) {
            return [];
        }

        return ['withdrawal_closes_booking' => UgcPrestation::terms($deal)?->prestationPeriodIsOver() === true
            && ! app(UgcDisputeEligibility::class)->dealEnded($deal)];
    }

    /**
     * Montant que le retrait rendrait au Producteur : la Face a supprimé son compte, retirer clôt le booking
     * (UgcDisputeService::withdraw). Null quand le retrait ne clôt rien ou n'est pas possible.
     */
    private function withdrawalRefund(UgcDispute $dispute): ?int
    {
        $deal = $this->resource;
        if (! $deal instanceof Booking
            || $dispute->status !== UgcDisputeStatus::Open
            || ! $dispute->canBeWithdrawnBy($this->viewer)) {
            return null;
        }
        // Une liste a déjà chargé la Face (Booking::partiesEagerLoad) : aucune requête par ligne.
        $faceGone = $deal->relationLoaded('face')
            ? $deal->face?->hasAnonymizedEmail() === true
            : User::isDeletedAccount((int) $deal->face_id);
        if (! $faceGone) {
            return null;
        }
        $deal->loadMissing('escrowTransaction');

        return app(UgcRefundService::class)->goneFaceRefundAmount($deal) ?: null;
    }

    /**
     * Ce que la clôture a fait de la place de mission, pour le Producteur : rouverte, et jusqu'à
     * quel jour les Faces pouvaient postuler. Null pour un booking ou un deal non clos. Lu sur la
     * décision : la date limite et le statut de la mission changent ensuite.
     *
     * @return array{reopened: bool, apply_until: string|null}|null
     */
    private function place(UgcDispute $dispute): ?array
    {
        $deal = $this->resource;
        if ($this->side !== self::PRODUCER || ! $deal instanceof Candidature || ! $dispute->hasClosed($deal)) {
            return null;
        }

        return [
            'reopened' => $dispute->place_reopened_until !== null,
            'apply_until' => $dispute->place_reopened_until?->toDateString(),
        ];
    }

    /**
     * Rappel FK : bookings.face_id / producer_id = users.id ; candidatures.face_id = faces.id ;
     * missions.producer_id = producers.id.
     */
    private static function sideOf(Booking|Candidature $deal, User $viewer): ?string
    {
        if ($deal instanceof Booking) {
            return match ($viewer->id) {
                $deal->producer_id => self::PRODUCER,
                $deal->face_id => self::FACE,
                default => null,
            };
        }

        if ($viewer->userable_type === Face::class) {
            return $viewer->userable_id === $deal->face_id ? self::FACE : null;
        }

        return $viewer->userable_type === Producer::class
            && $deal->relationLoaded('mission')
            && $viewer->userable_id === $deal->mission?->producer_id
                ? self::PRODUCER
                : null;
    }
}
