<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\BookingStatus;
use App\Enums\MissionStatus;
use App\Enums\PriceReviewStatus;
use App\Models\Booking;
use App\Models\Mission;
use App\Services\Ugc\PriceReviewService;
use Illuminate\Console\Command;

/**
 * Expire les demandes UGC retenues par la vérification de prix (#316) : période de la prestation finie,
 * date limite de la mission passée, ou refus resté 14 jours sans renvoi. Le Producteur est prévenu, la
 * Face n'a jamais vu la demande. Aucun argent engagé. L'échéance se lit dans PriceReviewService::expiry.
 */
class ExpireHeldUgcRequestsCommand extends Command
{
    protected $signature = 'ugc:expire-held-requests';

    protected $description = 'Expire UGC bookings and close UGC missions held by the price review once their deadline has passed';

    public function handle(PriceReviewService $priceReviews): int
    {
        $held = [PriceReviewStatus::Pending->value, PriceReviewStatus::Refused->value];

        // Sélection large : l'échéance (jours du Bénin) se décide en PHP, sous verrou.
        $bookings = Booking::query()
            ->where('status', BookingStatus::Pending->value)
            ->whereIn('price_review_status', $held)
            ->get();
        $missions = Mission::query()
            ->whereIn('status', [MissionStatus::Draft->value, MissionStatus::PendingPayment->value])
            ->whereIn('price_review_status', $held)
            ->get();

        $expired = 0;
        $failed = 0;

        foreach ([...$bookings->all(), ...$missions->all()] as $owner) {
            $name = ($owner instanceof Booking ? 'booking' : 'mission')." #{$owner->id}";

            try {
                if ($priceReviews->expire($owner)) {
                    $this->info("Expired held UGC {$name}");
                    $expired++;
                }
            } catch (\Throwable $e) {
                $this->error("Failed to expire held UGC {$name}: {$e->getMessage()}");
                $failed++;
            }
        }

        $this->info("Done. Expired: {$expired}, Failed: {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
