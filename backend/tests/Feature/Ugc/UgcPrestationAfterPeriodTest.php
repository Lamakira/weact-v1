<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\UgcDisputeType;
use App\Models\Booking;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Prestation dont le passage n'est pas confirmé, autour de la fin de sa période (24 décembre 2026 au
 * 5 janvier 2027, jours du Bénin, UTC+1) : la période finit le 5 janvier à 23:00 UTC, le booking se clôt
 * tout seul le 7 janvier à 23:00 UTC. Entre les deux, la Face peut encore signaler une prestation non assurée.
 */
class UgcPrestationAfterPeriodTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const CLOSES_AT = '2027-01-07T23:00:00+00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-28 10:00:00');
        $this->setUpDisputeParties();
    }

    public function test_a_report_made_in_the_last_second_stops_the_automatic_closure(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $this->travelTo('2027-01-07 22:59:59');
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/bookings/{$deal->uuid}/disputes/not-provided", [
            'reason' => 'producer_unreachable', 'message' => 'Personne au salon.',
        ])->assertCreated();

        $this->travelTo('2027-01-07 23:00:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();

        $this->assertSame('accepted', $deal->fresh()->status->value);
        $this->assertDatabaseCount('ugc_suspensions', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function withdrawalMoments(): array
    {
        return [
            'dernière seconde de la période' => ['2027-01-05 22:59:59', false],
            'période finie' => ['2027-01-05 23:00:00', true],
            'délai de 48 h passé' => ['2027-01-09 10:00:00', true],
        ];
    }

    #[DataProvider('withdrawalMoments')]
    public function test_the_face_is_told_when_withdrawing_lets_the_booking_close(string $now, bool $closes): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $this->makeDispute($deal, UgcDisputeType::PrestationNotProvided);
        $this->travelTo($now);

        foreach (["/api/v1/bookings/{$deal->uuid}" => 'data', '/api/v1/bookings' => 'data.0'] as $url => $path) {
            $this->assertSame($closes, $this->actingAs($this->faceUser)->getJson($url)->assertOk()->json("{$path}.ugc_dispute.disputes.0.withdrawal_closes_booking"));
            $this->assertArrayNotHasKey(
                'withdrawal_closes_booking',
                $this->actingAs($this->producerUser)->getJson($url)->assertOk()->json("{$path}.ugc_dispute.disputes.0"),
            );
        }
    }

    public function test_withdrawing_after_the_period_tells_the_producer_that_the_booking_will_close(): void
    {
        $deal = $this->makePrestationDeal('paid_prestation');
        $dispute = $this->makeDispute($deal, UgcDisputeType::PrestationNotProvided);
        $this->travelTo('2027-01-09 10:00:00');

        $this->actingAs($this->faceUser)->postJson("/api/v1/face/disputes/{$dispute->uuid}/withdraw")->assertOk();

        $this->actingAs($this->faceUser)->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonMissingPath('data.ugc_dispute.disputes.0.withdrawal_closes_booking');
        $message = str_replace("\u{00A0}", ' ', (string) Notification::query()->where('type', 'ugc_dispute_withdrawn')->sole()->data['message']);
        $this->assertStringContainsString(
            'Le litige est fermé. La période de validité est terminée sans passage confirmé : le booking sera clos et vous serez remboursé de tout ce que vous avez payé.',
            $message,
        );

        // Et c'est ce qui arrive : 36 000 de séquestre et 8 000 de commission.
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(44000, (int) $this->producerUser->fresh()->balance);
    }

    public function test_both_parties_read_when_the_booking_closes_by_itself(): void
    {
        $deal = $this->makePrestationDeal('prestation_only');

        $this->assertSame([self::CLOSES_AT, self::CLOSES_AT], $this->closesAt($deal, $this->faceUser));
        $this->assertSame([self::CLOSES_AT, self::CLOSES_AT], $this->closesAt($deal, $this->producerUser));

        $deal->update(['status' => 'cancelled_by_face']);
        $this->assertSame([null, null], $this->closesAt($deal, $this->faceUser));
    }

    public function test_a_confirmed_visit_or_a_product_has_no_automatic_closure(): void
    {
        $this->assertSame(null, $this->closesAt($this->makeVisitedPrestation('paid_prestation'), $this->faceUser)[0]);
        $this->assertSame(null, $this->closesAt($this->makeReceivedDeal('paid_booking'), $this->faceUser)[0]);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function listMoments(): array
    {
        return [
            'veille de la période' => ['2026-12-23 22:59:59', false],
            'premier jour' => ['2026-12-23 23:00:00', true],
            'période finie, encore 48 h' => ['2027-01-05 23:00:00', true],
            'dernière seconde des 48 h' => ['2027-01-07 22:59:59', true],
            'clôture automatique' => ['2027-01-07 23:00:00', false],
        ];
    }

    #[DataProvider('listMoments')]
    public function test_the_visit_is_to_process_from_the_first_day_to_the_automatic_closure(string $now, bool $listed): void
    {
        $this->makePrestationDeal('paid_prestation');
        $this->travelTo($now);

        $this->actingAs($this->faceUser)->getJson('/api/v1/bookings?status=to_process')
            ->assertOk()
            ->assertJsonCount($listed ? 1 : 0, 'data');
    }

    /**
     * @return array{0: string|null, 1: string|null} La fiche, puis la liste
     */
    private function closesAt(Booking $deal, User $reader): array
    {
        $one = $this->actingAs($reader)->getJson("/api/v1/bookings/{$deal->uuid}")->assertOk()->json('data');
        $this->assertArrayHasKey('no_show_closes_at', $one);

        return [$one['no_show_closes_at'], $this->getJson('/api/v1/bookings')->assertOk()->json('data.0.no_show_closes_at')];
    }
}
