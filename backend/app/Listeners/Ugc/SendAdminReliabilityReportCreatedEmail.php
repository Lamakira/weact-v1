<?php

declare(strict_types=1);

namespace App\Listeners\Ugc;

use App\Enums\PriceValueAnswer;
use App\Events\PrestationVisitConfirmed;
use App\Events\ProductReceived;
use App\Listeners\Ugc\Concerns\ResolvesUgcOwnerRecipients;
use App\Mail\AdminReliabilityReportCreatedMail;
use App\Models\ReliabilityReport;
use App\Support\Money;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * E-mail aux adresses d'alerte admin (ADMIN_ALERT_EMAILS) pour un signalement de fiabilité à classer, en
 * file d'attente. Un signalement ne naît que d'un « Non » à la réception ou au passage : ces deux
 * événements partent une seule fois, après le commit qui l'a créé. Un échec est journalisé en warning,
 * adresse par adresse, et n'annule rien.
 */
#[AsEventListener(event: ProductReceived::class)]
#[AsEventListener(event: PrestationVisitConfirmed::class)]
final class SendAdminReliabilityReportCreatedEmail
{
    use ResolvesUgcOwnerRecipients;

    public function handle(ProductReceived|PrestationVisitConfirmed $event): void
    {
        /** @var list<string> $recipients */
        $recipients = config('alerts.critical.recipients', []);

        if ($recipients === [] || $event->shipment->value_answer !== PriceValueAnswer::No) {
            return;
        }

        foreach ($recipients as $recipient) {
            try {
                $report = ReliabilityReport::query()->open()->where('shipment_id', $event->shipment->id)->first();

                if ($report === null) {
                    return;
                }

                Mail::to($recipient)->queue($this->mailFor($report));
            } catch (\Throwable $e) {
                Log::warning('AdminReliabilityReportCreatedMail queue failed', [
                    'shipment_id' => $event->shipment->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function mailFor(ReliabilityReport $report): AdminReliabilityReportCreatedMail
    {
        $deal = $report->owner;

        return new AdminReliabilityReportCreatedMail(
            productName: $this->productNameFor($deal),
            faceName: $this->faceSubjectFor($deal),
            producerName: $this->producerSubjectFor($deal),
            declaredValue: Money::format((int) $report->declared_value),
            reportUrl: rtrim((string) config('app.frontend_url'), '/').'/admin/ugc/reliability-reports?signalement='.$report->uuid,
        );
    }
}
