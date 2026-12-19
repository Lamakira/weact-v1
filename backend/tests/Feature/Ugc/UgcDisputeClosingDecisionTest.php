<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\UgcDisputeType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Deux litiges tranchés sur le même deal : seul celui dont la décision a clos le deal porte le bilan
 * d'argent et la place de mission. L'autre a laissé le deal continuer.
 */
class UgcDisputeClosingDecisionTest extends TestCase
{
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-28 10:00:00');
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
    }

    /**
     * Premier litige perdu par son auteur (le deal continue), second gagné (le deal est clos).
     *
     * @return array<string, array{0: string, 1: UgcDisputeType, 2: string, 3: UgcDisputeType, 4: string, 5: int, 6: array<string, int>}>
     */
    public static function successiveDisputes(): array
    {
        $contest = UgcDisputeType::ReceptionContested;
        $damaged = UgcDisputeType::ProductDamaged;

        return [
            'booking, contestation puis produit abîmé' => ['paid_booking', $contest, 'favor_face', $damaged, 'favor_face', 36000, ['refunded' => 36000, 'already_refunded' => 0, 'kept' => 8000, 'paid' => 44000]],
            'booking, produit abîmé puis contestation' => ['paid_booking', $damaged, 'favor_producer', $contest, 'favor_producer', 44000, ['refunded' => 44000, 'already_refunded' => 0, 'kept' => 0, 'paid' => 44000]],
            'mission, produit abîmé puis contestation' => ['paid_mission', $damaged, 'favor_producer', $contest, 'favor_producer', 36000, ['refunded' => 36000, 'already_refunded' => 0, 'kept' => 8000, 'paid' => 44000]],
        ];
    }

    /**
     * @param  array<string, int>  $amounts
     */
    #[DataProvider('successiveDisputes')]
    public function test_only_the_decision_that_closed_the_deal_shows_its_amounts_and_the_place(
        string $form,
        UgcDisputeType $firstType,
        string $firstOutcome,
        UgcDisputeType $closingType,
        string $closingOutcome,
        int $refund,
        array $amounts,
    ): void {
        $deal = $this->makeReceivedDeal($form);
        $first = $this->makeDispute($deal, $firstType);
        $this->resolve($first, outcome: $firstOutcome)->assertOk();
        $this->travel(1)->hours();
        $closing = $this->makeDispute($deal, $closingType);
        $this->resolve($closing, $refund, $closingOutcome)->assertOk();

        $this->assertFalse($first->fresh()->hasClosed($deal->fresh()));
        $this->assertTrue($closing->fresh()->hasClosed($deal->fresh()));

        $block = $form === 'paid_mission'
            ? $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$deal->mission->uuid}/candidatures")->assertOk()->json('data.0.ugc_dispute')
            : $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$deal->uuid}")->assertOk()->json('data.ugc_dispute');
        $disputes = collect($block['disputes'])->keyBy('id');

        $this->assertNull($disputes[$first->uuid]['amounts']);
        $this->assertNull($disputes[$first->uuid]['place']);
        $this->assertSame($amounts, $disputes[$closing->uuid]['amounts']);
        $this->assertSame($form === 'paid_mission', $disputes[$closing->uuid]['place'] !== null);
    }
}
