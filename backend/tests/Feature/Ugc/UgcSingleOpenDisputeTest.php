<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\DisputeResolutionOutcome;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Models\Booking;
use App\Models\Candidature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Un seul litige UGC ouvert à la fois sur un même deal (#310), dans les deux sens : réception
 * contestée pendant un « produit non reçu » ouvert, et l'inverse. Les deux types ne se croisent
 * pas dans le tunnel normal (la contestation suppose la réception, le signalement son absence) :
 * les litiges sont donc posés en base, la règle se joue sur les routes d'ouverture.
 */
class UgcSingleOpenDisputeTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const CODE = 'ugc_dispute_already_open';

    private const MESSAGE = 'Un litige est déjà ouvert sur ce deal. Vous pourrez en ouvrir un autre une fois qu\'il sera tranché ou retiré.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->setUpDisputeParties();
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_reception_cannot_be_contested_while_a_product_not_received_report_is_open(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $this->makeDispute($deal, UgcDisputeType::ProductNotReceived);

        $this->assertRefused($this->contest($deal));
        $this->assertDatabaseCount('ugc_disputes', 1);
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_product_cannot_be_reported_while_a_reception_contest_is_open(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $this->makeDispute($deal, UgcDisputeType::ReceptionContested);

        $this->assertRefused($this->reportNotReceived($deal, 'Le point relais n\'a rien.'));
        $this->assertDatabaseCount('ugc_disputes', 1);
    }

    public function test_the_contest_is_possible_once_the_report_is_withdrawn(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->makeDispute($deal, UgcDisputeType::ProductNotReceived, ['status' => UgcDisputeStatus::Withdrawn, 'withdrawn_at' => now()]);

        $this->contest($deal)->assertCreated();
        $this->assertDatabaseCount('ugc_disputes', 2);
    }

    public function test_the_contest_is_possible_once_the_report_is_decided(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->makeDispute($deal, UgcDisputeType::ProductNotReceived, $this->decided(DisputeResolutionOutcome::FavorFace));

        $this->contest($deal)->assertCreated();
    }

    public function test_the_report_is_possible_once_the_contest_is_withdrawn(): void
    {
        $deal = $this->makeShippedDeal('paid_booking');
        $this->makeDispute($deal, UgcDisputeType::ReceptionContested, ['status' => UgcDisputeStatus::Withdrawn, 'withdrawn_at' => now()]);

        $this->reportNotReceived($deal, 'Le point relais n\'a rien.')->assertCreated();
        $this->assertDatabaseCount('ugc_disputes', 2);
    }

    public function test_the_report_is_possible_once_the_contest_is_decided(): void
    {
        $deal = $this->makeShippedDeal('paid_booking');
        $this->makeDispute($deal, UgcDisputeType::ReceptionContested, $this->decided(DisputeResolutionOutcome::FavorFace));

        $this->reportNotReceived($deal, 'Le point relais n\'a rien.')->assertCreated();
    }

    public function test_a_window_already_closed_is_not_blamed_on_the_open_dispute(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', ['recu_le' => now()->subHours(73)]);
        $this->makeDispute($deal, UgcDisputeType::ProductNotReceived);

        $this->assertRefused($this->contest($deal), 'window_expired');
    }

    public function test_the_producer_reads_that_another_dispute_is_open(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->makeDispute($deal, UgcDisputeType::ProductNotReceived);

        $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonPath('data.ugc_dispute.contest.allowed', false)
            ->assertJsonPath('data.ugc_dispute.contest.blocked_reason', self::CODE);
    }

    public function test_the_face_reads_that_another_dispute_is_open(): void
    {
        $deal = $this->makeShippedDeal('paid_booking');
        $this->makeDispute($deal, UgcDisputeType::ReceptionContested);

        $this->actingAs($this->faceUser)->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonPath('data.ugc_dispute.report.allowed', false)
            ->assertJsonPath('data.ugc_dispute.report.blocked_reason', self::CODE);
    }

    /**
     * @return array<string, mixed>
     */
    private function decided(DisputeResolutionOutcome $outcome): array
    {
        return ['status' => UgcDisputeStatus::Resolved, 'outcome' => $outcome, 'resolved_at' => now(), 'admin_note' => 'Décision.'];
    }

    private function contest(Booking|Candidature $deal): TestResponse
    {
        $segment = $deal instanceof Booking ? 'bookings' : 'candidatures';

        return $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/{$segment}/{$deal->uuid}/disputes", [
                'reason' => 'different_product',
                'message' => 'Le coffret envoyé est en bois.',
            ]);
    }

    private function assertRefused(TestResponse $response, string $reason = self::CODE): void
    {
        $response->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.blocked_reason', $reason);

        if ($reason === self::CODE) {
            $this->assertSame(self::MESSAGE, $response->json('error.message'));
        }
    }
}
