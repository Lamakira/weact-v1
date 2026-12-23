<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\BookingStatus;
use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Models\Booking;
use App\Models\Mission;
use App\Services\Ugc\UgcRefundService;
use Illuminate\Console\Command;

class ExpireUnacceptedUgcDealsCommand extends Command
{
    protected $signature = 'ugc:expire-unaccepted-deals';

    protected $description = 'Expire UGC deals (paid bookings past the acceptance window, paid missions, open or closed, past deadline with no engagement) and request the producer commission refund';

    public function __construct(
        private readonly UgcRefundService $refundService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        // --- Bookings : commission payée, fenêtre d'acceptation dépassée (D-2.5.c) ---
        // BINARY : aligne SQL (collation _ci) sur le PHP `=== 'UGC'` (leçon 2.4) —
        // ici en match POSITIF : seul un vrai 'UGC' entre dans le chemin refund.
        // Fallback 7 j en dur : un cache config stale (clé absente) donnerait
        // subDays(0) → cutoff = now() → expiration massive de tout l'encours.
        $cutoff = now()->subDays((int) config('ugc.acceptance_window_days', 7));

        $bookings = Booking::where('status', BookingStatus::CommissionPaid->value)
            ->whereRaw("BINARY type_contenu = 'UGC'")
            ->whereNotNull('commission_paid_at')
            ->where('commission_paid_at', '<=', $cutoff)
            ->whereNull('commission_refunded_at') // refund hors-procédure : deal mort, rien à expirer (D-2.5.h)
            ->get();

        $this->info("Found {$bookings->count()} UGC booking(s) past the acceptance window.");

        $expired = 0;

        foreach ($bookings as $booking) {
            if ($this->refundService->expireBookingPastAcceptanceWindow($booking)) {
                $this->info("Expired UGC booking #{$booking->id} — refund requested.");
                $expired++;
            }
        }

        // --- Missions : publiées ou clôturées, payées, deadline passée, zéro engagement (D-2.5.d), ou prestation
        // sans place vivante où aucune Face n'est venue (#339) : Candidature::scopeConsumingUgcCommission ---
        $missions = Mission::query()
            ->where(fn ($status) => $status
                ->where('status', MissionStatus::Published->value)
                // Une mission clôturée reste à ce statut : sans commission ou sans Producteur à créditer,
                // elle reviendrait en alerte à chaque passage.
                ->orWhere(fn ($closed) => $closed
                    ->where('status', MissionStatus::Closed->value)
                    ->where('commission_ugc', '>', 0)
                    ->whereHas('producer.user')))
            ->where('type_mission', MissionType::Ugc->value)
            ->whereNotNull('commission_paid_at')
            ->whereNull('commission_refund_requested_at') // notée à rembourser à la main (Producteur au compte supprimé)
            ->whereNull('commission_refunded_at') // déjà réglée → ne pas re-clôturer ni re-créditer (symétrie booking ligne 41)
            ->whereDate('date_limite_candidature', '<', Mission::businessToday()) // même date métier que Mission::isAcceptingCandidatures()
            ->whereNot(fn ($answerable) => $answerable->scopes('prestationAwaitingProducerAnswer')) // 72 h pour répondre
            ->whereDoesntHave('candidatures', fn ($q) => $q->scopes('consumingUgcCommission'))
            ->get();

        $this->info("Found {$missions->count()} UGC mission(s) past deadline with no engagement.");

        $closed = 0;

        foreach ($missions as $mission) {
            if ($this->refundService->closeMissionPastDeadlineWithoutEngagement($mission)) {
                $this->info("Closed UGC mission #{$mission->id} — refund requested.");
                $closed++;
            }
        }

        $this->info("Done. Bookings expired: {$expired}, missions closed: {$closed}.");

        return self::SUCCESS;
    }
}
