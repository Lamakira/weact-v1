<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Services\Ugc\UgcDisputeEligibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Règle du signalement « Produit non reçu ». Testée directement tant qu'aucune route ne
 * l'ouvre : à remplacer par des tests HTTP quand la Face pourra signaler (#271).
 */
class UgcDisputeReportEligibilityTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->setUpDisputeParties();
    }

    #[DataProvider('ugcDealForms')]
    public function test_the_report_opens_seven_days_after_the_shipment(string $form): void
    {
        $shippedAt = now();
        $deal = $this->makeReceivedDeal($form, [
            'shipped_at' => $shippedAt, 'recu_le' => null, 'tunnel_status' => UgcTunnelStatus::Shipped,
        ]);

        $this->travel(7 * 86400 - 1)->seconds();
        $this->assertSame('too_early', $this->blockedReason($deal));

        $this->travel(1)->seconds();
        $check = app(UgcDisputeEligibility::class)->report($deal->load(['shipment', 'ugcDisputes']));
        $this->assertTrue($check['allowed']);
        $this->assertTrue($shippedAt->copy()->addDays(7)->equalTo($check['available_at']));
    }

    public function test_the_report_is_blocked_once_received_used_or_ended(): void
    {
        $waiting = ['recu_le' => null, 'tunnel_status' => UgcTunnelStatus::Shipped];

        $this->assertSame('already_received', $this->blockedReason($this->makeReceivedDeal('paid_booking')));

        $used = $this->makeReceivedDeal('paid_booking', $waiting);
        $this->makeDispute($used, UgcDisputeType::ProductNotReceived, ['status' => UgcDisputeStatus::Withdrawn]);
        $this->assertSame('already_used', $this->blockedReason($used));

        $ended = $this->makeReceivedDeal('paid_booking', $waiting);
        $ended->update(['status' => BookingStatus::CancelledByProducer]);
        $this->assertSame('deal_ended', $this->blockedReason($ended));
    }

    private function blockedReason(mixed $deal): ?string
    {
        return app(UgcDisputeEligibility::class)->report($deal->load(['shipment', 'ugcDisputes']))['blocked_reason'];
    }
}
