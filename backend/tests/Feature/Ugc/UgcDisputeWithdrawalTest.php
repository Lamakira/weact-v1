<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\AdminRole;
use App\Enums\DisputeResolutionOutcome;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Events\UgcDisputeWithdrawn;
use App\Models\Admin;
use App\Models\Producer;
use App\Models\UgcDispute;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Litige UGC (#268) : le Producteur retire sa contestation, définitivement.
 */
class UgcDisputeWithdrawalTest extends TestCase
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
    public function test_the_producer_withdraws_the_contest(string $form): void
    {
        Event::fake([UgcDisputeWithdrawn::class]);
        $deal = $this->makeReceivedDeal($form);
        $dispute = $this->makeDispute($deal);
        $dealStatus = $deal->status;

        $this->withdraw($dispute)
            ->assertOk()
            ->assertJsonPath('message', 'Votre contestation est retirée.')
            ->assertJsonPath('data.disputes.0.status', 'withdrawn')
            ->assertJsonPath('data.disputes.0.withdrawn_at', now()->toIso8601String())
            ->assertJsonPath('data.contest.allowed', false)
            ->assertJsonPath('data.contest.blocked_reason', 'already_used');

        $this->assertDatabaseHas('ugc_disputes', [
            'id' => $dispute->id,
            'status' => 'withdrawn',
            'withdrawn_at' => now(),
            'outcome' => null,
            'resolved_at' => null,
            'refunded_amount' => null,
        ]);
        $this->assertSame($dealStatus, $deal->fresh()->status);
        $this->assertSame(UgcTunnelStatus::Received, $deal->shipment->fresh()->tunnel_status);
        $this->assertDatabaseCount('wallet_transactions', 0);
        Event::assertDispatchedTimes(UgcDisputeWithdrawn::class, 1);
        Event::assertDispatched(UgcDisputeWithdrawn::class, fn (UgcDisputeWithdrawn $event): bool => $event->dispute->is($dispute));
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_withdrawal_is_final(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $dispute = $this->makeDispute($deal);
        $this->withdraw($dispute)->assertOk();

        $segment = str_ends_with($form, 'booking') ? 'bookings' : 'candidatures';
        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/{$segment}/{$deal->uuid}/disputes", [
                'reason' => 'other',
                'message' => 'Je conteste de nouveau.',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.blocked_reason', 'already_used');

        $this->assertDatabaseCount('ugc_disputes', 1);
        $this->assertSame(UgcDisputeStatus::Withdrawn, $dispute->fresh()->status);
    }

    public function test_a_contest_is_withdrawn_once(): void
    {
        $dispute = $this->makeDispute($this->makeReceivedDeal('paid_booking'));
        $withdrawnAt = now();
        $this->withdraw($dispute)->assertOk();
        Event::fake([UgcDisputeWithdrawn::class]);
        $this->travel(1)->hours();

        $this->withdraw($dispute)
            ->assertConflict()
            ->assertJsonPath('error.code', 'CONFLICT')
            ->assertJsonPath('error.message', 'Vous avez déjà retiré cette contestation.')
            ->assertJsonPath('error.ugc_dispute.disputes.0.status', 'withdrawn');

        $this->assertEquals($withdrawnAt, $dispute->fresh()->withdrawn_at);
        Event::assertNotDispatched(UgcDisputeWithdrawn::class);
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_decided_dispute_can_no_longer_be_withdrawn(string $form): void
    {
        Event::fake([UgcDisputeWithdrawn::class]);
        $admin = Admin::factory()->create(['role' => AdminRole::Admin, 'name' => 'Koffi Trancheur']);
        $dispute = $this->makeDispute($this->makeReceivedDeal($form), attributes: [
            'status' => UgcDisputeStatus::Resolved,
            'outcome' => DisputeResolutionOutcome::FavorFace,
            'admin_note' => 'Les photos montrent bien le coffret.',
            'resolved_by_admin_id' => $admin->id,
            'resolved_at' => now(),
            'refunded_amount' => 0,
        ]);

        $response = $this->withdraw($dispute)
            ->assertConflict()
            ->assertJsonPath('error.code', 'CONFLICT')
            ->assertJsonPath('error.message', "Un administrateur a déjà tranché ce litige\u{00A0}: votre contestation ne peut plus être retirée.")
            ->assertJsonPath('error.ugc_dispute.disputes.0.outcome', 'favor_face')
            ->assertJsonPath('error.ugc_dispute.disputes.0.admin_note', 'Les photos montrent bien le coffret.');

        $this->assertStringNotContainsString('Koffi', $response->getContent());
        $this->assertSame(UgcDisputeStatus::Resolved, $dispute->fresh()->status);
        $this->assertNull($dispute->fresh()->withdrawn_at);
        Event::assertNotDispatched(UgcDisputeWithdrawn::class);
    }

    #[DataProvider('ugcDealForms')]
    public function test_only_the_author_withdraws_the_contest(string $form): void
    {
        $dispute = $this->makeDispute($this->makeReceivedDeal($form));
        $otherProducer = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => Producer::factory()->create()->id,
        ]);

        $this->withdraw($dispute, as: $otherProducer)->assertForbidden();
        $this->withdraw($dispute, as: $this->faceUser)->assertForbidden();

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
    }

    public function test_nobody_withdraws_the_report_of_a_product_not_received(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', ['recu_le' => null, 'tunnel_status' => UgcTunnelStatus::Shipped]);
        $dispute = $this->makeDispute($deal, UgcDisputeType::ProductNotReceived);

        $this->withdraw($dispute, as: $this->faceUser)->assertForbidden();
        $this->withdraw($dispute, as: $this->producerUser)->assertForbidden();

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
    }

    private function withdraw(UgcDispute $dispute, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->producerUser)
            ->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw");
    }
}
