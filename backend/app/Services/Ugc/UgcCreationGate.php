<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\ErrorCodes;
use App\Enums\ReliabilityReportStatus;
use App\Exceptions\CodedValidationException;
use App\Models\CommissionSupplement;
use App\Models\Producer;
use App\Models\ReliabilityReport;
use App\Models\User;
use App\Support\FrenchText;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Sanctions de fiabilité (#318, contrat C10) : seule garde de création d'un nouvel UGC, booking ou
 * mission. Refuse à partir de BLOCKING_GAPS écarts prouvés sur les WINDOW_MONTHS derniers mois, ou
 * tant qu'un complément de commission reste impayé. Calcul à la lecture, sans compteur stocké : un
 * écart plus ancien que la fenêtre cesse de compter sans tâche planifiée. Les deals en cours ne
 * passent jamais par ici.
 */
final class UgcCreationGate
{
    public const WINDOW_MONTHS = 12;

    public const BLOCKING_GAPS = 2;

    /**
     * @throws CodedValidationException
     */
    public function assertCanCreate(User|Producer $producer): void
    {
        $refusal = $this->refusal($this->producerUserId($producer));

        if ($refusal !== null) {
            throw CodedValidationException::withCode(ErrorCodes::UgcCreationBlocked, ['ugc' => [$refusal]]);
        }
    }

    /** Phrase du refus, ou null si le Producteur peut créer un UGC. */
    public function refusal(?int $producerUserId): ?string
    {
        if ($producerUserId === null) {
            return null;
        }

        $blockedUntil = $this->blockedUntil($producerUserId);
        if ($blockedUntil !== null) {
            $count = $this->countedGaps($producerUserId)->count();

            return "Vous ne pouvez plus proposer d'UGC\u{00A0}: {$count}\u{00A0}écarts de valeur ont été prouvés en ".self::WINDOW_MONTHS."\u{00A0}mois. "
                ."Vous pourrez de nouveau en proposer le {$this->day($blockedUntil)}. Vos deals en cours continuent normalement.";
        }

        $due = (int) CommissionSupplement::query()->pending()->where('producer_user_id', $producerUserId)->sum('amount');
        if ($due > 0) {
            return "Vous ne pouvez plus proposer d'UGC tant que le complément de commission de ".Money::format($due)
                .' n\'est pas payé. Vos deals en cours continuent normalement.';
        }

        return null;
    }

    /**
     * Écarts prouvés qui comptent encore : décidés il y a moins de WINDOW_MONTHS mois. Seule borne de
     * la fenêtre, lue aussi par les écrans admin.
     *
     * @return Builder<ReliabilityReport>
     */
    public static function countedGapsQuery(): Builder
    {
        return ReliabilityReport::query()
            ->where('status', ReliabilityReportStatus::Proven)
            ->where('decided_at', '>', now()->subMonths(self::WINDOW_MONTHS));
    }

    /**
     * Dates des écarts prouvés qui comptent encore, de la plus récente à la plus ancienne.
     *
     * @return Collection<int, CarbonImmutable>
     */
    public function countedGaps(int $producerUserId): Collection
    {
        return self::countedGapsQuery()
            ->where('producer_user_id', $producerUserId)
            ->orderByDesc('decided_at')
            ->pluck('decided_at')
            ->map(fn ($decidedAt): CarbonImmutable => CarbonImmutable::parse($decidedAt))
            ->values();
    }

    /**
     * Fin du blocage dû au nombre d'écarts : quand le deuxième écart le plus récent sort de la
     * fenêtre. Null : pas bloqué par le nombre d'écarts.
     */
    public function blockedUntil(int $producerUserId): ?CarbonImmutable
    {
        $gaps = $this->countedGaps($producerUserId);

        if ($gaps->count() < self::BLOCKING_GAPS) {
            return null;
        }

        return $gaps[self::BLOCKING_GAPS - 1]->addMonths(self::WINDOW_MONTHS);
    }

    /** « 1er mars 2027 », à l'heure du Bénin. */
    public function day(CarbonImmutable $date): string
    {
        return FrenchText::dayWithYear($date->setTimezone((string) config('app.business_timezone')));
    }

    private function producerUserId(User|Producer $producer): ?int
    {
        if ($producer instanceof User) {
            return $producer->id;
        }

        $id = User::query()
            ->where('userable_type', Producer::class)
            ->where('userable_id', $producer->id)
            ->value('id');

        return $id === null ? null : (int) $id;
    }
}
