<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AttendanceStatus;
use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\CompensationType;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionPaymentStatus;
use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Enums\PriceReviewStatus;
use App\Enums\UgcNature;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\Face;
use App\Models\Mission;
use App\Models\MissionPayment;
use App\Models\Producer;
use App\Models\User;
use App\Support\FrenchText;
use App\Support\Whatsapp;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * File « À faire » du dashboard Producteur : ce que le Producteur doit traiter maintenant,
 * triée par urgence. Données du Producteur uniquement (ses missions, ses bookings).
 *
 * Ordre : d'abord les items urgents (échéance < 48 h), par échéance croissante ;
 * puis les autres par type (RANK_*), à échéance égale par échéance croissante.
 *
 * Pas d'entrée « répondre à une contestation » : la contestation d'une absence ou d'une
 * annulation tardive est réservée à la Face (BookingPolicy::contest), le Producteur n'a
 * aucun endpoint de réponse (l'arbitrage est administratif).
 */
class ProducerDashboardTodoService
{
    public const MAX_ITEMS = 8;

    /** Seuil d'urgence d'une échéance, en heures. */
    private const URGENT_HOURS = 48;

    private const RANK_URGENT = 0;

    private const RANK_PAYMENT = 1;

    private const RANK_CANDIDATURES = 2;

    private const RANK_VALIDATION = 3;

    private const RANK_SHIPMENT = 4;

    /** Notation facultative et sans relance : en dernier. */
    private const RANK_RATE = 5;

    /** Rappel de coordonnées : jamais bloquant, tout en bas. */
    private const RANK_PROFILE = 6;

    /** Durée (jours) pendant laquelle une mission/un booking terminé reste proposé à la notation. */
    private const RATE_WINDOW_DAYS = 7;

    /**
     * File « À faire » plafonnée à MAX_ITEMS, sans `category`.
     *
     * @return list<array{type: string, title: string, meta: string|null, urgent_meta: string|null, action_label: string, url: string}>
     */
    public function forProducer(User $user, Producer $producer): array
    {
        $items = array_map(
            function (array $item): array {
                unset($item['category']);

                return $item;
            },
            $this->allForProducer($user, $producer),
        );

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    /**
     * Toutes les entrées, non tronquées et dans le même ordre que `forProducer()`, avec leur
     * `category` (missions | candidatures | bookings | livrables | other) pour les compteurs.
     *
     * @return list<array{type: string, title: string, meta: string|null, urgent_meta: string|null, action_label: string, url: string, category: string}>
     */
    public function allForProducer(User $user, Producer $producer): array
    {
        return collect([
            ...$this->candidatureEntries($producer),
            ...$this->missionPaymentEntries($producer),
            ...$this->bookingPaymentEntries($user),
            ...$this->attendanceEntries($producer),
            ...$this->deliverableEntries($user, $producer),
            ...$this->shipmentEntries($user, $producer),
            ...$this->bookingCompletionEntries($user),
            ...$this->rateEntries($user, $producer),
            ...$this->missingWhatsappEntries($producer),
        ])
            ->sortBy([['rank', 'asc'], ['at', 'asc']])
            ->map(fn (array $entry): array => $entry['item'])
            ->values()
            ->all();
    }

    /**
     * Une entrée par mission publiée qui a des candidatures en attente de réponse
     * (même périmètre que CandidatureResponseDeadlineService::unansweredCandidatures).
     * Échéance = Mission::producerResponseDeadline() quand elle existe.
     *
     * @return list<array{rank: int, at: int, item: array<string, mixed>}>
     */
    private function candidatureEntries(Producer $producer): array
    {
        $counts = Candidature::query()
            ->where('status', CandidatureStatus::Pending->value)
            ->whereDoesntHave('paymentEntry', fn (Builder $q) => $q->where('escrow_status', EscrowStatus::Pending->value))
            ->whereHas('mission', fn (Builder $q) => $q
                ->where('producer_id', $producer->id)
                ->where('status', MissionStatus::Published->value))
            ->toBase()
            ->selectRaw('mission_id, COUNT(*) as total')
            ->groupBy('mission_id')
            ->pluck('total', 'mission_id');

        if ($counts->isEmpty()) {
            return [];
        }

        $entries = [];

        foreach (Mission::query()->whereIn('id', $counts->keys())->get() as $mission) {
            $count = (int) $counts[$mission->id];
            $deadline = $mission->producerResponseDeadline();

            // Échéance passée : les candidatures sont expirées par le cron horaire.
            if ($deadline !== null && $deadline->lte(now())) {
                continue;
            }

            if ($mission->isPrestation()) {
                $entries[] = $this->entry(
                    category: 'candidatures',
                    type: 'candidatures_to_process',
                    title: 'Répondre à '.($count === 1 ? '1 candidature' : "{$count} candidatures"),
                    baseMeta: [$mission->titre],
                    deadline: $deadline,
                    urgentWording: 'reste',
                    actionLabel: 'Répondre',
                    url: "/producer/missions/{$mission->uuid}?tab=candidatures",
                    rank: self::RANK_CANDIDATURES,
                    overdueWording: 'échéance dépassée',
                    // L'échéance finit un jour entier : ce jour est le dernier pour répondre.
                    before: $deadline === null ? null : 'Avant le '.FrenchText::businessDay($deadline->copy()->subSecond()),
                );

                continue;
            }

            $entries[] = $this->entry(
                category: 'candidatures',
                type: 'candidatures_to_process',
                title: $count === 1 ? '1 candidature à traiter' : "{$count} candidatures à traiter",
                baseMeta: [$this->missionMeta($mission)],
                deadline: $deadline,
                urgentWording: 'reste',
                actionLabel: 'Traiter',
                url: "/producer/missions/{$mission->uuid}?tab=candidatures",
                rank: self::RANK_CANDIDATURES,
                overdueWording: 'échéance dépassée',
            );
        }

        return $entries;
    }

    /**
     * Missions `pending_payment` : sélection cash à payer (24 h après sa création) ou
     * commission de publication d'une mission UGC (sans échéance).
     *
     * @return list<array{rank: int, at: int, item: array<string, mixed>}>
     */
    private function missionPaymentEntries(Producer $producer): array
    {
        $missions = Mission::query()
            ->where('producer_id', $producer->id)
            ->where(fn (Builder $q) => $q
                ->where('status', MissionStatus::PendingPayment->value)
                // Mission payante refusée par la vérification de prix (#316) : elle attend en brouillon.
                ->orWhere(fn (Builder $b) => $b
                    ->where('status', MissionStatus::Draft->value)
                    ->where('price_review_status', PriceReviewStatus::Refused->value)))
            ->with(['payment' => fn ($q) => $q->where('status', MissionPaymentStatus::Pending->value)])
            ->get();

        $entries = [];

        foreach ($missions as $mission) {
            $url = "/producer/missions/{$mission->uuid}";

            // Retenue par la vérification de prix (#316) : la commission ne se paie pas encore.
            if ($mission->isHeldForPriceReview()) {
                if ($mission->price_review_status === PriceReviewStatus::Refused) {
                    $entries[] = $this->correctionEntry('missions', 'ugc_mission_correction', 'Corriger la mission refusée', $this->missionMeta($mission), $url);
                }

                continue;
            }

            if ($mission->type_mission === MissionType::Ugc) {
                $entries[] = $this->entry(
                    category: 'missions',
                    type: 'ugc_mission_commission',
                    title: 'Régler la commission de la mission',
                    baseMeta: [$this->missionMeta($mission)],
                    deadline: null,
                    urgentWording: 'reste',
                    actionLabel: 'Payer',
                    url: $url,
                    rank: self::RANK_PAYMENT,
                );

                continue;
            }

            $payment = $mission->payment;

            if (! $payment instanceof MissionPayment || $payment->created_at === null) {
                continue;
            }

            $paymentDeadline = $payment->created_at->copy()->addHours(MissionPaymentService::SELECTION_PAYMENT_WINDOW_HOURS);

            // Fenêtre close : la sélection est annulée par le cron horaire.
            if ($paymentDeadline->lte(now())) {
                continue;
            }

            $entries[] = $this->entry(
                category: 'missions',
                type: 'selection_payment',
                title: 'Payer la sélection de Faces',
                baseMeta: [$this->missionMeta($mission)],
                deadline: $paymentDeadline,
                urgentWording: 'reste',
                actionLabel: 'Payer',
                url: $url,
                rank: self::RANK_PAYMENT,
                overdueWording: 'échéance dépassée',
            );
        }

        return $entries;
    }

    /**
     * Bookings à payer : cash accepté dont la fenêtre de paiement est ouverte
     * (BookingPolicy::pay) ; commission d'une demande UGC encore `pending`
     * (BookingPolicy::payCommission).
     *
     * @return list<array{rank: int, at: int, item: array<string, mixed>}>
     */
    private function bookingPaymentEntries(User $user): array
    {
        $bookings = Booking::query()
            ->where('producer_id', $user->id)
            ->where(function (Builder $q): void {
                $q->where(fn (Builder $b) => $b
                    ->where('status', BookingStatus::Accepted->value)
                    ->whereRaw("NOT (BINARY type_contenu <=> 'UGC')")
                    ->whereNotNull('accepted_at'))
                    ->orWhere(fn (Builder $b) => $b
                        ->where('status', BookingStatus::Pending->value)
                        ->whereRaw("BINARY type_contenu = 'UGC'"));
            })
            ->with('face.userable')
            ->get();

        $entries = [];

        foreach ($bookings as $booking) {
            $faceName = $this->faceName($booking->face?->userable);
            $url = "/producer/bookings/{$booking->uuid}";

            // Retenue par la vérification de prix (#316) : la commission ne se paie pas encore.
            if ($booking->isHeldForPriceReview()) {
                if ($booking->price_review_status === PriceReviewStatus::Refused) {
                    $entries[] = $this->correctionEntry('bookings', 'ugc_booking_correction', "Corriger la demande UGC refusée pour {$faceName}", $booking->nom_produit, $url);
                }

                continue;
            }

            if ($booking->status === BookingStatus::Pending) {
                $commissionDeadline = $booking->ugcCommissionPaymentDeadline();

                // Fenêtre close : la demande est expirée par le cron horaire.
                if ($commissionDeadline === null || $commissionDeadline->lte(now())) {
                    continue;
                }

                $entries[] = $this->entry(
                    category: 'bookings',
                    type: 'ugc_booking_commission',
                    title: "Régler {$booking->ugcDueLabel()} de la demande UGC pour {$faceName}",
                    baseMeta: [$booking->nom_produit],
                    deadline: $commissionDeadline,
                    urgentWording: 'reste',
                    actionLabel: 'Payer',
                    url: $url,
                    rank: self::RANK_PAYMENT,
                    overdueWording: 'échéance dépassée',
                );

                continue;
            }

            // Fenêtre fermée : le paiement n'est plus possible (le cron expire le booking).
            if (! $booking->isPaymentWindowOpen()) {
                continue;
            }

            $entries[] = $this->entry(
                category: 'bookings',
                type: 'booking_payment',
                title: "Payer le booking de {$faceName}",
                baseMeta: [$booking->type_contenu, $this->formatAmount((int) $booking->montant_total_producteur)],
                deadline: $booking->paymentDeadline(),
                urgentWording: 'reste',
                actionLabel: 'Payer',
                url: $url,
                rank: self::RANK_PAYMENT,
            );
        }

        return $entries;
    }

    /**
     * Demande UGC refusée par la vérification de prix (#316) : à corriger et renvoyer depuis sa fiche, sans échéance.
     *
     * @return array{rank: int, at: int, item: array<string, mixed>}
     */
    private function correctionEntry(string $category, string $type, string $title, ?string $meta, string $url): array
    {
        return $this->entry(
            category: $category,
            type: $type,
            title: $title,
            baseMeta: [$meta],
            deadline: null,
            urgentWording: 'reste',
            actionLabel: 'Corriger',
            url: $url,
            rank: self::RANK_PAYMENT,
        );
    }

    /**
     * Missions cash dont le tournage a eu lieu et dont des présences ne sont pas validées
     * (mêmes gardes que MissionAttendanceController : mission clôturée ou en validation de
     * présences, paiement confirmé, jour de tournage atteint).
     *
     * @return list<array{rank: int, at: int, item: array<string, mixed>}>
     */
    private function attendanceEntries(Producer $producer): array
    {
        $pendingEntries = fn (Builder $q) => $q
            ->where('escrow_status', EscrowStatus::Locked->value)
            ->where('attendance_status', AttendanceStatus::Pending->value)
            ->whereDoesntHave('candidature', fn (Builder $c) => $c->where('status', CandidatureStatus::Expired->value));

        $missions = Mission::query()
            ->where('producer_id', $producer->id)
            ->where('type_mission', '!=', MissionType::Ugc->value)
            ->whereIn('status', [MissionStatus::Closed->value, MissionStatus::PendingAttendanceValidation->value])
            ->whereNotNull('date_tournage')
            ->whereHas('payment', fn (Builder $q) => $q
                ->where('status', MissionPaymentStatus::Paid->value)
                ->whereHas('entries', $pendingEntries))
            ->with(['payment' => fn ($q) => $q->withCount(['entries as pending_entries_count' => $pendingEntries])])
            ->get();

        $entries = [];

        foreach ($missions as $mission) {
            if (! $mission->isAttendanceOpen()) {
                continue;
            }

            $count = (int) ($mission->payment?->getAttribute('pending_entries_count') ?? 0);

            if ($count === 0) {
                continue;
            }

            $shootingStart = $mission->shootingDayStartsAt();

            $entries[] = [
                'rank' => self::RANK_VALIDATION,
                'at' => $shootingStart?->getTimestamp() ?? 0,
                'item' => [
                    'type' => 'attendance_validation',
                    'category' => 'missions',
                    'title' => $count === 1 ? '1 présence à valider' : "{$count} présences à valider",
                    'meta' => $this->missionMeta($mission),
                    'urgent_meta' => null,
                    'action_label' => 'Valider',
                    'url' => "/producer/missions/{$mission->uuid}?tab=presences",
                ],
            ];
        }

        return $entries;
    }

    /**
     * Livrables UGC `in_review`, une entrée par mission ou par booking. Échéance indicative = la plus
     * proche des échéances de revue (Deliverable::reviewDueAt). Rien pendant un signalement « produit
     * abîmé » ouvert (#314) : aucune décision n'est possible.
     *
     * @return list<array{rank: int, at: int, item: array<string, mixed>}>
     */
    private function deliverableEntries(User $user, Producer $producer): array
    {
        $deliverables = Deliverable::query()
            ->where('validation_status', DeliverableValidationStatus::InReview->value)
            ->notClosedByDispute()
            ->notPausedByDispute()
            ->where(function (Builder $q) use ($user, $producer): void {
                $q->whereHasMorph('owner', [Booking::class], fn (Builder $b) => $b->where('producer_id', $user->id))
                    ->orWhereHasMorph('owner', [Candidature::class], fn (Builder $c) => $c
                        ->whereHas('mission', fn (Builder $m) => $m->where('producer_id', $producer->id)));
            })
            ->with(['owner' => function ($morphTo): void {
                $morphTo->morphWith([
                    Booking::class => ['face.userable'],
                    Candidature::class => ['mission', 'face'],
                ]);
            }])
            ->get();

        /** @var array<string, array{count: int, oldest: CarbonInterface|null, label: string, url: string, title: string|null}> $groups */
        $groups = [];

        foreach ($deliverables as $deliverable) {
            $owner = $deliverable->owner;

            if ($owner instanceof Booking) {
                $key = "booking:{$owner->id}";
                $label = $this->faceName($owner->face?->userable);
                $url = "/producer/bookings/{$owner->uuid}";
            } elseif ($owner instanceof Candidature && $owner->mission !== null) {
                $key = "mission:{$owner->mission_id}";
                $label = $this->missionMeta($owner->mission);
                $url = "/producer/missions/{$owner->mission->uuid}?tab=livrables";
            } else {
                continue;
            }

            $groups[$key] ??= ['count' => 0, 'oldest' => null, 'label' => $label, 'url' => $url, 'title' => null];
            $groups[$key]['count']++;

            if ($owner instanceof Candidature && $owner->mission->isPrestation() === true) {
                [$groups[$key]['title'], $groups[$key]['label']] = $this->prestationReviewWords($deliverable, $owner, $owner->mission, $groups[$key]['count']);
            }

            // Échéance la plus proche, décalée du temps d'une pause passée (#314).
            $dueAt = $deliverable->reviewDueAt();
            if ($dueAt !== null && ($groups[$key]['oldest'] === null || $dueAt->lt($groups[$key]['oldest']))) {
                $groups[$key]['oldest'] = $dueAt;
            }
        }

        $entries = [];

        foreach ($groups as $group) {
            $entries[] = $this->entry(
                category: 'livrables',
                type: 'ugc_deliverable_review',
                title: $group['title'] ?? ($group['count'] === 1 ? '1 livrable à valider' : "{$group['count']} livrables à valider"),
                baseMeta: [$group['label']],
                deadline: $group['oldest'],
                urgentWording: 'reste',
                actionLabel: 'Valider',
                url: $group['url'],
                rank: self::RANK_VALIDATION,
                overdueWording: 'délai de revue dépassé',
            );
        }

        return $entries;
    }

    /**
     * Vidéos d'une mission prestation (#341) : une seule est nommée et datée de sa réception, plusieurs
     * sont comptées.
     *
     * @return array{0: string, 1: string} titre, ligne méta
     */
    private function prestationReviewWords(Deliverable $deliverable, Candidature $place, Mission $mission, int $count): array
    {
        if ($count > 1) {
            return ["Valider {$count} vidéos", $mission->titre];
        }

        $video = $deliverable->kind === DeliverableKind::Unboxing ? 'sur place' : $deliverable->kind->label();
        $received = $deliverable->submitted_at === null ? '' : ' · Reçue le '.FrenchText::businessDay($deliverable->submitted_at);

        return ["Valider la vidéo {$video} ".FrenchText::of($this->faceName($place->face)), $mission->titre.$received];
    }

    /**
     * Envoi du produit à confirmer : UGC accepté (booking) ou Face confirmée sur une mission
     * UGC, pas encore expédié. Mêmes gardes que UgcShipmentService::confirm (statut, pas de
     * remboursement de commission, paiement réglé). Une entrée par booking ; une par mission.
     *
     * @return list<array{rank: int, at: int, item: array<string, mixed>}>
     */
    private function shipmentEntries(User $user, Producer $producer): array
    {
        $bookings = Booking::query()
            ->where('producer_id', $user->id)
            ->where('status', BookingStatus::Accepted->value)
            ->whereRaw("BINARY type_contenu = 'UGC'")
            ->whereNull('commission_refund_requested_at')
            ->whereNull('commission_refunded_at')
            ->whereDoesntHave('shipment')
            ->with('face.userable')
            ->get();

        $candidatures = Candidature::query()
            ->where('status', CandidatureStatus::Confirmed->value)
            ->whereDoesntHave('shipment')
            ->whereHas('mission', fn (Builder $q) => $q
                ->where('producer_id', $producer->id)
                ->where('type_mission', MissionType::Ugc->value)
                // Une prestation n'est jamais expédiée (#335).
                ->where('ugc_nature', '!=', UgcNature::Prestation->value)
                ->whereNull('commission_refund_requested_at')
                ->whereNull('commission_refunded_at'))
            ->with(['mission', 'paymentEntry'])
            ->get();

        $entries = [];

        foreach ($bookings as $booking) {
            $entries[] = $this->shipmentEntry(
                'bookings',
                'Confirmer l\'envoi du produit',
                [$this->faceName($booking->face?->userable), $booking->nom_produit],
                "/producer/bookings/{$booking->uuid}",
                $booking->accepted_at?->getTimestamp() ?? 0,
            );
        }

        /** @var array<int, array{mission: Mission, count: int}> $perMission */
        $perMission = [];

        foreach ($candidatures as $candidature) {
            $mission = $candidature->mission;

            // Paiement réglé : hybride = escrow Locked, produit-seul = commission payée.
            $paymentSettled = $mission->type_compensation === CompensationType::Hybrid
                ? $candidature->paymentEntry?->escrow_status === EscrowStatus::Locked
                : $mission->commission_paid_at !== null;

            if (! $paymentSettled) {
                continue;
            }

            $perMission[$mission->id] ??= ['mission' => $mission, 'count' => 0];
            $perMission[$mission->id]['count']++;
        }

        foreach ($perMission as $group) {
            $count = $group['count'];

            $entries[] = $this->shipmentEntry(
                'livrables',
                $count === 1 ? '1 envoi de produit à confirmer' : "{$count} envois de produit à confirmer",
                [$this->missionMeta($group['mission'])],
                "/producer/missions/{$group['mission']->uuid}?tab=candidatures",
                0,
            );
        }

        return $entries;
    }

    /**
     * @param  array<int, string|null>  $meta
     * @return array{rank: int, at: int, item: array<string, mixed>}
     */
    private function shipmentEntry(string $category, string $title, array $meta, string $url, int $at): array
    {
        $meta = array_filter($meta, fn (?string $part): bool => $part !== null && $part !== '');

        return [
            'rank' => self::RANK_SHIPMENT,
            'at' => $at,
            'item' => [
                'type' => 'ugc_shipment',
                'category' => $category,
                'title' => $title,
                'meta' => $meta === [] ? null : implode(' · ', $meta),
                'urgent_meta' => null,
                'action_label' => 'Confirmer',
                'url' => $url,
            ],
        ];
    }

    /**
     * Fin de booking cash à confirmer : jour de tournage passé, payé ou confirmé par la Face
     * seulement (BookingPolicy::confirm côté Producteur). Même règle de date que la to-do Face.
     *
     * @return list<array{rank: int, at: int, item: array<string, mixed>}>
     */
    private function bookingCompletionEntries(User $user): array
    {
        $todayBusiness = Carbon::now((string) config('app.business_timezone'))->toDateString();

        $bookings = Booking::query()
            ->where('producer_id', $user->id)
            ->whereIn('status', [BookingStatus::Paid->value, BookingStatus::ConfirmedByFace->value])
            ->whereRaw("NOT (BINARY type_contenu <=> 'UGC')")
            ->whereNotNull('date_fin')
            ->whereDate('date_fin', '<', $todayBusiness)
            ->with('face.userable')
            ->get();

        $entries = [];

        foreach ($bookings as $booking) {
            $meta = array_filter([$booking->type_contenu, $this->shortDate($booking->date_fin)]);

            $entries[] = [
                'rank' => self::RANK_VALIDATION,
                'at' => $booking->date_fin->getTimestamp(),
                'item' => [
                    'type' => 'booking_completion',
                    'category' => 'bookings',
                    'title' => 'Confirmer la prestation de '.$this->faceName($booking->face?->userable),
                    'meta' => implode(' · ', $meta),
                    'urgent_meta' => null,
                    'action_label' => 'Confirmer',
                    'url' => "/producer/bookings/{$booking->uuid}",
                ],
            ];
        }

        return $entries;
    }

    /**
     * Faces à noter : candidatures terminées (une entrée par mission) et bookings terminés
     * depuis 7 jours au plus, sans note du Producteur. Notation facultative et sans relance.
     * Le modèle ne porte pas de date de fin : `updated_at` (posé à la clôture) en tient lieu.
     *
     * @return list<array{rank: int, at: int, item: array<string, mixed>}>
     */
    private function rateEntries(User $user, Producer $producer): array
    {
        $since = now()->subDays(self::RATE_WINDOW_DAYS);

        $candidatures = Candidature::query()
            ->where('status', CandidatureStatus::Completed->value)
            ->where('updated_at', '>=', $since)
            ->whereHas('mission', fn (Builder $q) => $q->where('producer_id', $producer->id))
            ->whereDoesntHave('ratings', fn (Builder $q) => $q->where('rater_id', $user->id))
            ->with('mission')
            ->get();

        $bookings = Booking::query()
            ->where('producer_id', $user->id)
            ->where('status', BookingStatus::Completed->value)
            ->where('updated_at', '>=', $since)
            ->whereDoesntHave('bookingRatings', fn (Builder $q) => $q->where('rater_id', $user->id))
            ->with('face.userable')
            ->get();

        /** @var array<int, array{mission: Mission, count: int, at: int}> $perMission */
        $perMission = [];

        foreach ($candidatures as $candidature) {
            $mission = $candidature->mission;

            if ($mission === null) {
                continue;
            }

            $perMission[$mission->id] ??= ['mission' => $mission, 'count' => 0, 'at' => PHP_INT_MAX];
            $perMission[$mission->id]['count']++;
            $perMission[$mission->id]['at'] = min($perMission[$mission->id]['at'], $candidature->updated_at?->getTimestamp() ?? 0);
        }

        $entries = [];

        foreach ($perMission as $group) {
            $count = $group['count'];

            $entries[] = $this->rateEntry(
                $count === 1 ? 'Noter 1 Face' : "Noter {$count} Faces",
                $this->missionMeta($group['mission']),
                "/producer/missions/{$group['mission']->uuid}?tab=candidatures",
                $group['at'],
            );
        }

        foreach ($bookings as $booking) {
            $entries[] = $this->rateEntry(
                'Noter '.$this->faceName($booking->face?->userable),
                $booking->type_contenu === 'UGC' ? (string) ($booking->nom_produit ?? 'UGC') : $booking->type_contenu,
                "/producer/bookings/{$booking->uuid}",
                $booking->updated_at?->getTimestamp() ?? 0,
            );
        }

        return $entries;
    }

    /**
     * Rappel « WhatsApp manquant » (ex-bandeau du layout) : même règle que l'admin, le numéro
     * doit comporter au moins un chiffre (Whatsapp::isDialable).
     *
     * @return list<array{rank: int, at: int, item: array<string, mixed>}>
     */
    private function missingWhatsappEntries(Producer $producer): array
    {
        if (Whatsapp::isDialable($producer->whatsapp_number)) {
            return [];
        }

        return [[
            'rank' => self::RANK_PROFILE,
            'at' => 0,
            'item' => [
                'type' => 'missing_whatsapp',
                'category' => 'other',
                'title' => 'Renseigner votre numéro WhatsApp',
                'meta' => 'Ajoutez votre numéro WhatsApp pour que l\'équipe WeAct puisse vous joindre rapidement.',
                'urgent_meta' => null,
                'action_label' => 'Renseigner',
                'url' => '/producer/profile?focus=whatsapp',
            ],
        ]];
    }

    /**
     * @return array{rank: int, at: int, item: array<string, mixed>}
     */
    private function rateEntry(string $title, ?string $meta, string $url, int $at): array
    {
        return [
            'rank' => self::RANK_RATE,
            'at' => $at,
            'item' => [
                'type' => 'rate',
                'category' => 'other',
                'title' => $title,
                'meta' => $meta === '' ? null : $meta,
                'urgent_meta' => null,
                'action_label' => 'Noter',
                'url' => $url,
            ],
        ];
    }

    /**
     * Entrée avec échéance optionnelle : urgente (< 48 h) => rang 0 et compte à rebours en
     * `urgent_meta` ; sinon rang du type et compte à rebours dans `meta`. Sans échéance :
     * rang du type, échéance de tri à 0 (en tête de son rang). `before` remplace le compte à rebours par
     * une date (« Avant le 7 janvier ») tant que l'échéance n'est pas passée.
     *
     * @param  array<int, string|null>  $baseMeta
     * @return array{rank: int, at: int, item: array<string, mixed>}
     */
    private function entry(
        string $category,
        string $type,
        string $title,
        array $baseMeta,
        ?CarbonInterface $deadline,
        string $urgentWording,
        string $actionLabel,
        string $url,
        int $rank,
        string $overdueWording = 'expire bientôt',
        ?string $before = null,
    ): array {
        $meta = array_filter($baseMeta, fn (?string $part): bool => $part !== null && $part !== '');
        $urgentMeta = null;
        $urgent = false;

        if ($deadline !== null) {
            $seconds = $deadline->getTimestamp() - now()->getTimestamp();
            $urgent = $seconds < self::URGENT_HOURS * 3600;
            $countdown = $seconds <= 0 ? $overdueWording : ($before ?? "{$urgentWording} ".$this->humanizeRemaining($seconds));

            if ($urgent) {
                $urgentMeta = $countdown;
            } else {
                $meta[] = $countdown;
            }
        }

        return [
            'rank' => $urgent ? self::RANK_URGENT : $rank,
            'at' => $deadline?->getTimestamp() ?? 0,
            'item' => [
                'type' => $type,
                'category' => $category,
                'title' => $title,
                'meta' => $meta === [] ? null : implode(' · ', $meta),
                'urgent_meta' => $urgentMeta,
                'action_label' => $actionLabel,
                'url' => $url,
            ],
        ];
    }

    private function humanizeRemaining(int $seconds): string
    {
        if ($seconds < 3600) {
            return 'moins d\'1 h';
        }

        $hours = intdiv($seconds, 3600);

        return $hours < self::URGENT_HOURS ? "{$hours} h" : intdiv($hours, 24).' j';
    }

    /**
     * Ligne méta d'une entrée liée à une mission : distingue deux missions de même titre par
     * la date de tournage, ou à défaut (UGC sans tournage) par la date de création.
     */
    private function missionMeta(Mission $mission): string
    {
        if ($mission->date_tournage !== null) {
            return "{$mission->titre} · tournage le ".$this->shortDate($mission->date_tournage);
        }

        $created = $mission->created_at?->copy()
            ->setTimezone((string) config('app.business_timezone'))
            ->locale('fr')
            ->translatedFormat('j M');

        return $created === null ? $mission->titre : "{$mission->titre} · créée le {$created}";
    }

    private function faceName(mixed $face): string
    {
        return $face instanceof Face ? $face->display_name : 'une Face';
    }

    /** « 14 oct. » — jour de calendrier, sans conversion de fuseau (date stockée à 00:00 UTC). */
    private function shortDate(CarbonInterface $date): string
    {
        return $date->copy()->locale('fr')->translatedFormat('j M');
    }

    private function formatAmount(int $amount): string
    {
        return \App\Support\Money::format($amount);
    }
}
