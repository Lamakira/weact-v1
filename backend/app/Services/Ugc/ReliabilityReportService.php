<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\CommissionSupplementStatus;
use App\Enums\CompensationType;
use App\Enums\PriceValueAnswer;
use App\Enums\ReliabilityReportStatus;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\CommissionSupplement;
use App\Models\Producer;
use App\Models\ReliabilityReport;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Question de valeur et signalement de fiabilité (#317, contrat C7).
 *
 * La réponse se pose à la confirmation de réception d'un produit (UgcShipmentService::markReceived)
 * et à la confirmation de passage d'une prestation (#320), par la même fonction `record()`. Un
 * « Non » crée un signalement que l'admin classe. Rien ici ne touche à l'argent du deal ni à son
 * tunnel.
 */
class ReliabilityReportService
{
    public function __construct(
        private readonly UgcCommissionService $commissions,
        private readonly ReliabilitySanctionNotices $sanctionNotices,
    ) {}

    /**
     * Deal du nouveau régime (contrat C1) : la question y est obligatoire. Pour une place de mission,
     * c'est la mission qui porte le drapeau.
     */
    public function requiresAnswer(Booking|Candidature $deal): bool
    {
        return $deal instanceof Booking
            ? $deal->price_proof_required
            : (bool) $deal->mission?->price_proof_required;
    }

    /**
     * Enregistre la réponse de la Face et, sur un « Non », crée le signalement de fiabilité.
     *
     * À appeler dans la transaction de l'appelant, sous le verrou de l'envoi. Sans effet sur un
     * ancien deal (rien n'est enregistré). Idempotent : une réponse déjà posée n'est jamais
     * remplacée, et un envoi porte au plus un signalement. Ne dépend d'aucune donnée d'expédition.
     *
     * @return ReliabilityReport|null le signalement créé par ce « Non », sinon null
     */
    public function record(Shipment $locked, PriceValueAnswer $answer): ?ReliabilityReport
    {
        $deal = $locked->owner;

        if (! $deal instanceof Booking && ! $deal instanceof Candidature) {
            return null;
        }

        if (! $this->requiresAnswer($deal) || $locked->value_answer !== null) {
            return null;
        }

        $locked->update(['value_answer' => $answer]);

        if ($answer !== PriceValueAnswer::No) {
            return null;
        }

        $producerUserId = $this->producerUserId($deal);

        if ($producerUserId === null) {
            Log::warning('Signalement de fiabilité : Producteur introuvable, rien n\'est créé', [
                'shipment_id' => $locked->id,
            ]);

            return null;
        }

        $report = new ReliabilityReport([
            'shipment_id' => $locked->id,
            'producer_user_id' => $producerUserId,
            'declared_value' => $deal instanceof Booking ? $deal->valeur_produit : $deal->mission?->valeur_produit,
            'status' => ReliabilityReportStatus::Open,
        ]);
        $report->owner()->associate($deal);
        $report->save();

        return $report;
    }

    /**
     * L'admin classe un signalement ouvert : écart prouvé ou non prouvé. Définitif : un signalement
     * déjà classé reste tel quel (`already_decided`), sans complément ni avis.
     *
     * Écart prouvé (#318, contrat C10) : la valeur réelle est enregistrée. Sur une sous-déclaration,
     * le complément de commission dû est créé dans la même transaction (supplementAmount()), le booking lu
     * sous verrou : un remboursement simultané de la commission passe avant ou après, jamais pendant. Après
     * le commit, le Producteur reçoit l'avertissement (premier écart des 12 mois), l'avis de blocage
     * (deuxième et suivants) et, s'il y en a un, l'avis du complément à payer. Rien ne touche à
     * l'argent du deal.
     *
     * @return array{outcome: 'decided'|'already_decided', report: ReliabilityReport}
     */
    public function decide(ReliabilityReport $report, ReliabilityReportStatus $status, Admin $admin, ?string $note, ?int $actualValue = null): array
    {
        if ($status === ReliabilityReportStatus::Open) {
            throw new \InvalidArgumentException('Un signalement se classe en écart prouvé ou non prouvé.');
        }

        if ($status === ReliabilityReportStatus::Proven && ($actualValue === null || $actualValue < 1)) {
            throw new \InvalidArgumentException('Un écart prouvé exige la valeur réelle constatée.');
        }

        $result = DB::transaction(function () use ($report, $status, $admin, $note, $actualValue): array {
            /** @var ReliabilityReport $locked */
            $locked = ReliabilityReport::query()->lockForUpdate()->findOrFail($report->id);

            if ($locked->status !== ReliabilityReportStatus::Open) {
                return ['outcome' => 'already_decided', 'report' => $locked];
            }

            $proven = $status === ReliabilityReportStatus::Proven;
            if ($proven && $locked->owner_type === Booking::class) {
                $locked->setRelation('owner', Booking::query()->lockForUpdate()->find($locked->owner_id));
            }
            $locked->update([
                'status' => $status,
                'actual_value' => $proven ? $actualValue : null,
                'decided_at' => now(),
                'decided_by' => $admin->id,
                'admin_note' => $note === null || trim($note) === '' ? null : trim($note),
            ]);

            $amount = $proven ? $this->supplementAmount($locked, (int) $actualValue) : 0;
            if ($amount > 0) {
                $locked->commissionSupplement()->create([
                    'producer_user_id' => $locked->producer_user_id,
                    'amount' => $amount,
                    'status' => CommissionSupplementStatus::Pending,
                ]);
            }

            return ['outcome' => 'decided', 'report' => $locked];
        });

        if ($result['outcome'] === 'decided' && $status === ReliabilityReportStatus::Proven) {
            $this->sanctionNotices->send($result['report']->fresh() ?? $result['report']);
        }

        return $result;
    }

    /**
     * Commission que le deal aurait dû payer sur la valeur réelle, par la même fonction que la
     * commission UGC, moins celle déjà payée. Zéro sur une sur-déclaration, quand l'écart ne
     * change rien à la commission (plancher), ou sous le minimum réclamé (ugc.commission_supplement_min).
     *
     * Seul un booking UGC produit seul a une commission propre au deal et assise sur la valeur
     * déclarée. Un UGC payant paie une commission sur le cash, et une place de mission produit seul
     * partage la commission de publication de sa mission : pas de complément, l'écart compte quand
     * même pour les sanctions (règle à trancher par le PO).
     */
    public function supplementAmount(ReliabilityReport $report, int $actualValue): int
    {
        $deal = $report->owner;

        if (! $this->supplementApplies($report) || ! $deal instanceof Booking || $actualValue <= (int) $deal->valeur_produit) {
            return 0;
        }

        $amount = $this->commissions->compute($actualValue) - (int) $deal->commission_ugc;

        return $amount < max(1, (int) config('ugc.commission_supplement_min')) ? 0 : $amount;
    }

    /**
     * L'admin annule un complément encore dû : plus rien à payer, et le Producteur peut proposer un UGC si
     * rien d'autre ne le bloque. L'écart prouvé reste compté. Sous le même verrou que le règlement du
     * paiement (CommissionSupplementPaymentService) : un paiement reçu ensuite est noté à rembourser.
     *
     * `unavailable` (pas de complément, déjà payé ou déjà annulé) : rien n'est enregistré.
     *
     * @return array{outcome: 'cancelled'|'unavailable', report: ReliabilityReport}
     */
    public function cancelSupplement(ReliabilityReport $report, Admin $admin, string $note): array
    {
        $cancelled = DB::transaction(function () use ($report, $admin, $note): bool {
            /** @var CommissionSupplement|null $locked */
            $locked = $report->commissionSupplement()->lockForUpdate()->first();

            if ($locked === null || ! $locked->canBeCancelled()) {
                return false;
            }

            return $locked->update([
                'status' => CommissionSupplementStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $admin->id,
                'cancel_note' => trim($note),
            ]);
        });

        $fresh = $report->fresh() ?? $report;
        if ($cancelled) {
            $this->sanctionNotices->supplementCancelled($fresh);
        }

        return ['outcome' => $cancelled ? 'cancelled' : 'unavailable', 'report' => $fresh];
    }

    /**
     * Le deal peut-il devoir un complément : booking UGC produit seul dont la commission est payée et
     * pas rendue. Une commission rendue (deal clos) ne laisse rien à compléter ; l'écart compte quand
     * même pour les sanctions.
     */
    public function supplementApplies(ReliabilityReport $report): bool
    {
        $deal = $report->owner;

        return $deal instanceof Booking
            && $deal->type_compensation === CompensationType::Product
            && $deal->commission_paid_at !== null
            && $deal->commission_refunded_at === null;
    }

    /**
     * Commission déjà payée sur le deal, lue par le complément : celle d'un booking ; zéro pour une place
     * de mission. Null quand elle a été rendue depuis (deal clos) : jamais présentée comme payée.
     */
    public static function paidCommission(ReliabilityReport $report): ?int
    {
        $deal = $report->owner;

        if ($deal instanceof Booking && $deal->commission_refunded_at !== null) {
            return null;
        }

        return $deal instanceof Booking ? (int) $deal->commission_ugc : 0;
    }

    /** Commission due sur la valeur réelle : celle déjà payée plus le complément. Null si elle a été rendue. */
    public static function dueCommission(ReliabilityReport $report, CommissionSupplement $supplement): ?int
    {
        $paid = self::paidCommission($report);

        return $paid === null ? null : $paid + $supplement->amount;
    }

    /** Nom du produit du deal : celui du booking, ou celui de la mission pour une place. */
    public static function productName(ReliabilityReport $report): ?string
    {
        $deal = $report->owner;

        return $deal instanceof Candidature ? $deal->mission?->nom_produit : ($deal instanceof Booking ? $deal->nom_produit : null);
    }

    /** Le Producteur visé, en users.id : la clé d'un booking, résolue depuis la mission pour une place. */
    private function producerUserId(Booking|Candidature $deal): ?int
    {
        if ($deal instanceof Booking) {
            return $deal->producer_id;
        }

        $producerId = $deal->mission?->producer_id;

        return $producerId === null ? null : User::query()
            ->where('userable_type', Producer::class)
            ->where('userable_id', $producerId)
            ->value('id');
    }
}
