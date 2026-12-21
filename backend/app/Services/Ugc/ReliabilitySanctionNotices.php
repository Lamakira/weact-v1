<?php

declare(strict_types=1);

namespace App\Services\Ugc;

use App\Enums\CommissionSupplementStatus;
use App\Mail\UgcReliabilityMail;
use App\Models\CommissionSupplement;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\ReliabilityReport;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Avis au Producteur quand l'admin classe un écart prouvé (#318) : dans l'app (et push, par
 * NotificationObserver) et par e-mail. Premier écart des 12 mois : avertissement ; deuxième et
 * suivants : blocage des nouveaux UGC (l'avertissement ne repart pas). En plus, s'il y a un
 * complément de commission, l'avis du montant à payer ; si l'admin l'annule, l'avis qu'il n'y a plus rien à
 * payer ; payé puis rendu avec la commission du deal, l'avis du crédit. Après le commit ; un échec est journalisé et
 * ne remet jamais en cause le classement.
 */
final class ReliabilitySanctionNotices
{
    public const URL = '/producer/dashboard';

    public function __construct(private readonly UgcCreationGate $gate) {}

    public function send(ReliabilityReport $report): void
    {
        $this->attempt($report, fn () => $this->sendNow($report));
    }

    /** Complément annulé par l'admin. Sa note n'est jamais reprise : elle est réservée au back-office. */
    public function supplementCancelled(ReliabilityReport $report): void
    {
        $this->attempt($report, function () use ($report): void {
            $producer = User::query()->find($report->producer_user_id);
            $supplement = $report->commissionSupplement;
            if (! $producer instanceof User || ! $supplement instanceof CommissionSupplement) {
                return;
            }

            $text = 'Le complément de commission de '.Money::format($supplement->amount)." pour votre {$this->dealName($report)} a été annulé par un administrateur. "
                .'Vous n\'avez rien à payer. L\'écart de valeur constaté reste compté.';
            Notification::create([
                'user_id' => $producer->id,
                'type' => 'ugc_commission_supplement_cancelled',
                'data' => ['message' => $text, 'url' => self::URL, 'commission_supplement_id' => $supplement->uuid],
            ]);
            $this->mail($producer, 'Complément de commission annulé', $text, 'Voir mon tableau de bord');
        });
    }

    /** Complément payé, rendu sur le portefeuille avec la commission du deal (UgcRefundService). */
    public function supplementRefunded(CommissionSupplement $supplement): void
    {
        $report = $supplement->reliabilityReport;
        $this->attempt($report, function () use ($report, $supplement): void {
            $producer = User::query()->find($supplement->producer_user_id);
            if (! $producer instanceof User) {
                return;
            }

            $text = 'Le complément de commission de '.Money::format($supplement->amount)." pour votre {$this->dealName($report)} vous est rendu sur votre portefeuille"
                ."\u{00A0}: la commission de ce deal vous a été rendue.";
            Notification::create([
                'user_id' => $producer->id,
                'type' => 'ugc_commission_supplement_refunded',
                'data' => ['message' => $text, 'url' => self::URL, 'commission_supplement_id' => $supplement->uuid],
            ]);
            $this->mail($producer, 'Complément de commission rendu', $text, 'Voir mon tableau de bord');
        });
    }

    /**
     * @param  \Closure(): void  $send
     */
    private function attempt(ReliabilityReport $report, \Closure $send): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            Log::warning('Reliability sanction notice failed', [
                'reliability_report_id' => $report->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function sendNow(ReliabilityReport $report): void
    {
        $producer = User::query()->find($report->producer_user_id);
        if (! $producer instanceof User) {
            return;
        }

        $gap = $this->gapSentence($report);
        $blockedUntil = $this->gate->blockedUntil($producer->id);

        if ($blockedUntil === null) {
            $until = $this->gate->day(($report->decided_at ?? now())->toImmutable()->addMonths(UgcCreationGate::WINDOW_MONTHS));
            $text = "{$gap} Au prochain écart prouvé d'ici le {$until}, vous ne pourrez plus proposer d'UGC.";
            Notification::create([
                'user_id' => $producer->id,
                'type' => 'ugc_reliability_warning',
                'data' => ['message' => $text, 'url' => self::URL],
            ]);
            $this->mail($producer, "Avertissement\u{00A0}: écart de valeur constaté", $text, 'Voir mon tableau de bord');
        } else {
            $count = $this->gate->countedGaps($producer->id)->count();
            $text = "{$gap} {$count}\u{00A0}écarts de valeur ont été prouvés en ".UgcCreationGate::WINDOW_MONTHS."\u{00A0}mois\u{00A0}: vous ne pouvez plus proposer d'UGC. "
                ."Vous pourrez de nouveau en proposer le {$this->gate->day($blockedUntil)}. Vos deals en cours continuent normalement.";
            Notification::create([
                'user_id' => $producer->id,
                'type' => 'ugc_creation_blocked',
                'data' => ['message' => $text, 'url' => self::URL],
            ]);
            $this->mail($producer, 'Vous ne pouvez plus proposer d\'UGC', $text, 'Voir mon tableau de bord');
        }

        $supplement = $report->commissionSupplement;
        // Annulé entre la décision et cet avis (commission rendue) : rien à payer.
        if ($supplement instanceof CommissionSupplement && $supplement->status === CommissionSupplementStatus::Pending) {
            $text = $this->supplementSentence($report, $supplement);
            Notification::create([
                'user_id' => $producer->id,
                'type' => 'ugc_commission_supplement_due',
                'data' => ['message' => $text, 'url' => self::URL, 'commission_supplement_id' => $supplement->uuid],
            ]);
            $this->mail($producer, 'Complément de commission à payer', $text, 'Payer '.Money::format($supplement->amount));
        }
    }

    /** « Un administrateur a constaté un écart … (déclaré 50 000 F CFA, valeur réelle 120 000 F CFA). » */
    private function gapSentence(ReliabilityReport $report): string
    {
        $values = $report->declared_value !== null && $report->actual_value !== null
            ? ' (déclaré '.Money::format($report->declared_value).', valeur réelle '.Money::format($report->actual_value).')'
            : '';

        return "Un administrateur a constaté un écart entre la valeur déclarée et la valeur réelle de votre {$this->dealName($report)}{$values}.";
    }

    private function supplementSentence(ReliabilityReport $report, CommissionSupplement $supplement): string
    {
        // Un complément n'existe que sur une commission payée et pas rendue : les deux montants sont connus.
        $paid = (int) ReliabilityReportService::paidCommission($report);

        return 'La commission aurait dû être de '.Money::format((int) ReliabilityReportService::dueCommission($report, $supplement)).' sur la valeur réelle'
            ."\u{00A0}; vous avez payé ".Money::format($paid).". Complément à payer\u{00A0}: ".Money::format($supplement->amount)
            .'. Tant qu\'il n\'est pas payé, vous ne pouvez proposer aucun nouvel UGC. Vos deals en cours continuent.';
    }

    private function dealName(ReliabilityReport $report): string
    {
        $name = ReliabilityReportService::productName($report);

        return $name === null || trim($name) === '' ? 'produit' : "«\u{00A0}{$name}\u{00A0}»";
    }

    private function mail(User $producer, string $subject, string $text, string $action): void
    {
        if ($producer->email === '') {
            return;
        }

        $name = $producer->userable instanceof Producer ? $producer->userable->display_name : '';
        Mail::to($producer->email)->queue(new UgcReliabilityMail($subject, $name, $text, $action, self::URL));
    }
}
