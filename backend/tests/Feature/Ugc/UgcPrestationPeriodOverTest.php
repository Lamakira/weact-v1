<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\AdminRole;
use App\Enums\BookingStatus;
use App\Enums\FinancialEventType;
use App\Enums\PriceReviewStatus;
use App\Enums\UgcRefundReason;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\FinancialEvent;
use App\Models\Producer;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\FedapayService;
use App\Services\Ugc\PriceReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Ugc\Concerns\DispatchesFedapayWebhooks;
use Tests\TestCase;

/**
 * Prestation dont la période de validité est finie (correctif de revue, point 1) : la Face ne peut plus
 * l'accepter, le Producteur ne peut plus en payer la commission ni renvoyer sa demande, l'admin ne peut
 * plus la valider. Un booking payé et jamais accepté est clos à la fin de sa fenêtre d'acceptation.
 *
 * Demande créée le mardi 22 décembre 2026 à 10:00 UTC, période du 22 au mardi 29 décembre 2026. Le
 * Bénin vit à UTC+1 : le 29 décembre finit le 29 à 22:59:59 UTC, le lendemain commence à 23:00:00 UTC.
 * Valeur déclarée 60 000 F CFA : commission max(2 500, 5 % de 60 000) = 3 000 F CFA.
 */
class UgcPrestationPeriodOverTest extends TestCase
{
    use DispatchesFedapayWebhooks;
    use RefreshDatabase;

    private const LAST_DAY_EVENING = '2026-12-29 22:59:59';

    private const DAY_AFTER = '2026-12-29 23:00:00';

    private User $producerUser;

    private User $faceUser;

    private Face $face;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Queue::fake();
        Mail::fake();
        $this->travelTo('2026-12-22 10:00:00');

        $producer = Producer::factory()->create(['type' => 'agency', 'agency_name' => 'Spa Lumière']);
        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $producer->id,
            'balance' => 0,
        ]);

        $this->face = Face::factory()->create(['is_available' => true]);
        $this->faceUser = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $this->face->id,
            'balance' => 0,
        ]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);
    }

    // --- Acceptation par la Face ---

    public function test_the_face_accepts_on_the_last_day_of_the_period(): void
    {
        $booking = $this->paidPrestation();

        $this->travelTo(self::LAST_DAY_EVENING);
        $this->accept($booking)
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Accepted->value);
    }

    public function test_the_face_cannot_accept_the_day_after_the_period(): void
    {
        $booking = $this->paidPrestation();

        $this->travelTo(self::DAY_AFTER);
        $this->accept($booking)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRESTATION_PERIOD_OVER')
            ->assertJsonPath('errors.status.0', "La période de validité de cette prestation est terminée\u{00A0}: ce booking ne peut plus être accepté.");

        $fresh = $booking->fresh();
        $this->assertSame(BookingStatus::CommissionPaid, $fresh->status);
        $this->assertNull($fresh->shipment()->first());
    }

    // --- Paiement de la commission ---

    public function test_the_commission_cannot_be_paid_the_day_after_the_period(): void
    {
        $booking = $this->createPrestation(withProof: false);

        // Validée le dernier jour : le délai de 48 h pour payer court encore le lendemain.
        $this->travelTo('2026-12-29 22:00:00');
        $this->approve($booking)->assertOk();

        $this->travelTo(self::DAY_AFTER);
        $this->mock(FedapayService::class, fn ($mock) => $mock->shouldNotReceive('initiatePaymentForUgcBooking'));
        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/bookings/{$booking->uuid}/pay-commission")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRESTATION_PERIOD_OVER')
            ->assertJsonPath('errors.status.0', "La période de validité de cette prestation est terminée\u{00A0}: la commission ne peut plus être réglée.");

        $this->assertNull($booking->fresh()->fedapay_transaction_id);
    }

    // --- Vérification par l'admin et renvoi par le Producteur ---

    public function test_the_admin_cannot_approve_the_day_after_the_period_and_still_refuses(): void
    {
        $booking = $this->createPrestation(withProof: false);

        $this->travelTo(self::DAY_AFTER);
        $this->approve($booking)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRESTATION_PERIOD_OVER')
            ->assertJsonPath('errors.status.0', "La période de validité de cette prestation est terminée\u{00A0}: refusez cette demande.");
        $this->assertSame(PriceReviewStatus::Pending, $booking->fresh()->price_review_status);

        $this->actingAs($this->admin())
            ->postJson("/api/v1/admin/ugc/price-reviews/bookings/{$booking->uuid}/refuse", ['version' => PriceReviewService::versionOf($booking->fresh()), 'note' => 'La période de validité est passée.'])
            ->assertOk();
        $this->assertSame(PriceReviewStatus::Refused, $booking->fresh()->price_review_status);
    }

    public function test_the_producer_cannot_resend_a_refused_request_the_day_after_the_period(): void
    {
        $booking = $this->createPrestation(withProof: false);
        $this->travelTo('2026-12-23 10:00:00');
        $this->actingAs($this->admin())
            ->postJson("/api/v1/admin/ugc/price-reviews/bookings/{$booking->uuid}/refuse", ['version' => PriceReviewService::versionOf($booking->fresh()), 'note' => 'Valeur trop élevée pour ce soin.'])
            ->assertOk();

        $this->travelTo(self::DAY_AFTER);
        $this->actingAs($this->producerUser)
            ->post("/api/v1/bookings/{$booking->uuid}/price-review/resubmit", [
                'valeur_produit' => 25000,
                'price_proof_links' => ['https://spa-lumiere.example.com/tarifs'],
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRESTATION_PERIOD_OVER')
            ->assertJsonPath('errors.status.0', "La période de validité de cette prestation est terminée\u{00A0}: cette demande ne peut plus être renvoyée.");

        $fresh = $booking->fresh();
        $this->assertSame(PriceReviewStatus::Refused, $fresh->price_review_status);
        $this->assertSame(60000, $fresh->valeur_produit);
        $this->assertSame(0, $fresh->priceProofs()->count());
    }

    // --- Payée, jamais acceptée : close à la fin de la fenêtre d'acceptation ---

    /**
     * Commission payée le 23 décembre à 10:00 : la fenêtre d'acceptation de 7 jours finit le 30 décembre
     * à 10:00, après la période. La commission de 3 000 F CFA est rendue, la Face n'est pas sanctionnée.
     */
    public function test_a_paid_prestation_never_accepted_is_closed_when_its_acceptance_window_ends(): void
    {
        $booking = $this->paidPrestation();

        $this->travelTo('2026-12-30 09:59:59');
        $this->artisan('ugc:expire-unaccepted-deals')->assertSuccessful();
        $this->assertSame(BookingStatus::CommissionPaid, $booking->fresh()->status);

        $this->travelTo('2026-12-30 10:00:00');
        $this->artisan('ugc:expire-unaccepted-deals')->assertSuccessful();

        $fresh = $booking->fresh();
        $this->assertSame(BookingStatus::Expired, $fresh->status);
        $this->assertNotNull($fresh->commission_refunded_at);
        $this->assertSame(UgcRefundReason::AcceptanceWindowExpired, $fresh->commission_refund_reason);
        $this->assertSame(3000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(3000, (int) WalletTransaction::query()->where('booking_id', $booking->id)->where('type', 'credit')->sole()->amount);
        $refund = FinancialEvent::query()->where('booking_id', $booking->id)->where('type', FinancialEventType::Refund->value)->sole();
        $this->assertSame(3000, (int) $refund->amount);
        $this->assertSame(0, (int) $this->faceUser->fresh()->balance);
        $this->assertDatabaseCount('ugc_suspensions', 0);
    }

    // ---------------------------------------------------------------- Aides

    private function createPrestation(bool $withProof): Booking
    {
        $uuid = $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', [
                'face_id' => $this->face->uuid,
                'type_contenu' => 'UGC',
                'ugc_nature' => 'prestation',
                'type_compensation' => 'product',
                'nom_produit' => 'Soin visage éclat 60 min',
                'prestation_description' => 'Nettoyage, gommage, masque à l\'argile et massage du visage.',
                'valeur_produit' => 60000,
                'prestation_location' => 'on_site',
                'prestation_address' => 'Rue 12.104, Haie Vive, Cotonou',
                'validity_starts_on' => '2026-12-22',
                'validity_ends_on' => '2026-12-29',
                ...($withProof ? ['price_proof_links' => ['https://spa-lumiere.example.com/carte']] : []),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');

        $booking = Booking::query()->where('uuid', $uuid)->firstOrFail();
        $this->assertSame(3000, (int) $booking->commission_ugc);

        return $booking;
    }

    /** Commission payée le 23 décembre à 10:00, dans le délai de 48 h. */
    private function paidPrestation(): Booking
    {
        $booking = $this->createPrestation(withProof: true);

        $this->travelTo('2026-12-23 10:00:00');
        $booking->update(['fedapay_transaction_id' => 950]);
        $this->dispatchWebhook('transaction.approved', 950, 'ref_950');
        $this->assertSame(BookingStatus::CommissionPaid, $booking->fresh()->status);

        return $booking->fresh();
    }

    private function accept(Booking $booking): TestResponse
    {
        return $this->actingAs($this->faceUser)->postJson("/api/v1/bookings/{$booking->uuid}/accept");
    }

    private function approve(Booking $booking): TestResponse
    {
        return $this->actingAs($this->admin())->postJson("/api/v1/admin/ugc/price-reviews/bookings/{$booking->uuid}/approve", ['version' => PriceReviewService::versionOf($booking->fresh())]);
    }

    private function admin(): Admin
    {
        return Admin::factory()->create(['role' => AdminRole::Admin]);
    }
}
