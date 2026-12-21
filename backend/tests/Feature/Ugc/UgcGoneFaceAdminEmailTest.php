<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Mail\AdminUgcGoneFaceClosedMail;
use App\Models\Booking;
use App\Services\Ugc\UgcRefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Booking UGC clos parce que la Face est partie (spec #308 : « le Producteur et l'admin sont prévenus ») :
 * un e-mail part en file d'attente vers chaque adresse d'alerte admin. Booking produit seul, commission
 * de 3 000 F CFA rendue en crédit.
 */
class UgcGoneFaceAdminEmailTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        $this->setUpDisputeParties();
        config([
            'alerts.critical.recipients' => ['afi@weact.test', 'yao@weact.test'],
            'app.frontend_url' => 'https://weact.test',
        ]);
    }

    public function test_every_alert_address_learns_that_the_booking_of_a_gone_face_is_closed(): void
    {
        Mail::fake();
        $booking = $this->receivedBooking();

        $this->actingAs($this->faceUser)->deleteJson('/api/v1/user/account', ['password' => 'password'])->assertOk();

        $this->assertNotNull($booking->fresh()->commission_refunded_at);
        Mail::assertQueued(AdminUgcGoneFaceClosedMail::class, 2);
        foreach (['afi@weact.test', 'yao@weact.test'] as $address) {
            Mail::assertQueued(AdminUgcGoneFaceClosedMail::class, fn (AdminUgcGoneFaceClosedMail $mail): bool => $mail->hasTo($address));
        }
        Mail::assertQueued(AdminUgcGoneFaceClosedMail::class, function (AdminUgcGoneFaceClosedMail $mail) use ($booking): bool {
            $mail->assertHasSubject("Booking UGC clos\u{00A0}: Coffret karité");
            $mail->assertSeeInHtml('Coffret karité');
            $mail->assertSeeInHtml('Compte de la Face supprimé, deal en cours');
            $mail->assertSeeInHtml("3\u{202F}000\u{00A0}F\u{00A0}CFA");
            $mail->assertSeeInHtml('Nala Cosmétiques');
            $mail->assertSeeInHtml("https://weact.test/admin/bookings/{$booking->uuid}");

            return true;
        });
    }

    public function test_another_refund_reason_sends_nothing_to_the_admin(): void
    {
        Mail::fake();
        $booking = $this->receivedBooking();
        $booking->update(['status' => 'commission_paid']);

        $this->assertTrue(app(UgcRefundService::class)->expireBookingPastAcceptanceWindow($booking));

        Mail::assertNotQueued(AdminUgcGoneFaceClosedMail::class);
    }

    public function test_without_alert_address_nothing_is_sent_and_the_booking_is_closed(): void
    {
        config(['alerts.critical.recipients' => []]);
        Mail::fake();
        Log::spy();
        $booking = $this->receivedBooking();

        $this->actingAs($this->faceUser)->deleteJson('/api/v1/user/account', ['password' => 'password'])->assertOk();

        $this->assertNotNull($booking->fresh()->commission_refunded_at);
        Mail::assertNotQueued(AdminUgcGoneFaceClosedMail::class);
        Log::shouldNotHaveReceived('warning');
    }

    private function receivedBooking(): Booking
    {
        $booking = $this->makeReceivedDeal('product_booking');
        $this->assertInstanceOf(Booking::class, $booking);
        $booking->update(['fedapay_transaction_id' => '4518702']);

        return $booking->fresh();
    }
}
