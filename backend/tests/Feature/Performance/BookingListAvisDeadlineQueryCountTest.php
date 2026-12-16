<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\UgcTunnelStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Un booking UGC qui attend la vidéo Avis affiche une échéance tirée de l'Unboxing validé : la liste
 * des bookings ne doit pas la chercher ligne par ligne (#287).
 */
class BookingListAvisDeadlineQueryCountTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-10 09:00:00');
        $this->setUpDisputeParties();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function viewers(): array
    {
        return ['Face' => ['faceUser'], 'Producteur' => ['producerUser']];
    }

    #[DataProvider('viewers')]
    public function test_the_list_takes_as_many_queries_with_ten_bookings_awaiting_the_avis_as_with_one(string $viewer): void
    {
        $this->bookingAwaitingAvis();
        [$withOne, $rows] = $this->list($viewer);
        $this->assertCount(1, $rows);

        for ($i = 0; $i < 9; $i++) {
            $this->bookingAwaitingAvis();
        }
        [$withTen, $rows] = $this->list($viewer);

        $this->assertCount(10, $rows);
        $this->assertSame($withOne, $withTen);
        // Unboxing validé le 8 décembre à 09 h, 14 jours pour l'Avis.
        $this->assertSame(
            array_fill(0, 10, '2026-12-22T09:00:00+00:00'),
            array_column(array_column($rows, 'shipment'), 'avis_deadline_at'),
        );
    }

    private function bookingAwaitingAvis(): void
    {
        $booking = $this->makeReceivedDeal('product_booking', [
            'tunnel_status' => UgcTunnelStatus::AvisPending,
            'recu_le' => '2026-12-05 09:00:00',
        ]);
        $booking->deliverables()->create([
            'kind' => DeliverableKind::Unboxing,
            'validation_status' => DeliverableValidationStatus::Validated,
            'chrono_started_at' => '2026-12-05 09:00:00',
            'deadline_at' => '2026-12-12 09:00:00',
            'submitted_at' => '2026-12-07 09:00:00',
            'validated_at' => '2026-12-08 09:00:00',
            'video_path' => 'ugc/deliverables/unboxing/seed.mp4',
            'duree_seconds' => 42,
        ]);
    }

    /**
     * @return array{0: int, 1: list<array<string, mixed>>}
     */
    private function list(string $viewer): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $rows = $this->actingAs($this->{$viewer})->getJson('/api/v1/bookings')->assertOk()->json('data');
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$count, $rows];
    }
}
