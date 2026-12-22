<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\PriceReviewStatus;
use App\Enums\UgcRefundReason;
use App\Events\BookingCommissionPaid;
use App\Events\BookingExpired;
use App\Events\UgcCommissionRefunded;
use App\Listeners\Booking\NotifyFaceOnUgcCommissionPaid;
use App\Listeners\Booking\NotifyPartiesOnBookingExpired;
use App\Listeners\Booking\SendUgcCommissionPaidEmail;
use App\Listeners\Ugc\NotifyProducerOnUgcRefunded;
use App\Mail\BookingExpiredMail;
use App\Mail\UgcCommissionPaidMail;
use App\Models\Booking;
use App\Models\Notification;
use App\Services\Account\DeletedNameInNotifications;
use App\Services\Ugc\PriceReviewNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Un booking UGC avec rémunération règle le total (rémunération et frais) : aucun texte ne parle de la
 * seule commission. Sans rémunération, c'est bien la commission qui est réglée.
 */
final class UgcPaidBookingWordingTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-22 10:00:00');
        $this->setUpDisputeParties();
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function forms(): array
    {
        return [
            'avec rémunération' => ['paid_prestation', true],
            'sans rémunération' => ['prestation_only', false],
        ];
    }

    /** @param  array<string, mixed>  $overrides */
    private function pendingBooking(string $form, array $overrides = []): Booking
    {
        $booking = $this->makePrestationDeal($form);
        $booking->shipment()->delete();
        $booking->forceFill([
            'status' => BookingStatus::Pending,
            'accepted_at' => null,
            'commission_paid_at' => null,
            ...$overrides,
        ])->save();

        return Booking::findOrFail($booking->id);
    }

    private function assertWording(string $text, string $paid, string $commission, bool $hasPay): void
    {
        $this->assertStringContainsString($hasPay ? $paid : $commission, $text);
        if ($hasPay) {
            $this->assertStringNotContainsStringIgnoringCase('commission', $text);
        }
    }

    #[DataProvider('forms')]
    public function test_the_dashboard_names_what_the_producer_pays(string $form, bool $hasPay): void
    {
        $this->pendingBooking($form);

        $items = $this->actingAs($this->producerUser)->getJson('/api/v1/producer/dashboard/todo')->assertOk()->json('data');
        $item = collect($items)->firstWhere('type', 'ugc_booking_commission');

        $this->assertWording($item['title'], 'Régler le paiement de la demande UGC', 'Régler la commission de la demande UGC', $hasPay);
    }

    #[DataProvider('forms')]
    public function test_the_admin_approval_names_what_the_producer_pays(string $form, bool $hasPay): void
    {
        $notice = PriceReviewNotices::forProducer($this->pendingBooking($form, ['price_review_status' => PriceReviewStatus::Approved]));

        $this->assertWording($notice['text'], 'Réglez le paiement sous', 'Réglez la commission sous', $hasPay);
        $this->assertWording($notice['cta'], 'Régler le paiement', 'Régler la commission', $hasPay);
    }

    #[DataProvider('forms')]
    public function test_payment_refusals_name_what_the_producer_pays(string $form, bool $hasPay): void
    {
        $held = $this->pendingBooking($form, ['price_review_status' => PriceReviewStatus::Pending]);
        $late = $this->pendingBooking($form, ['created_at' => now()->subHours(49)]);
        $error = fn (Booking $booking): string => $this->actingAs($this->producerUser)
            ->postJson("/api/v1/bookings/{$booking->uuid}/pay-commission")
            ->assertUnprocessable()
            ->json('errors.status.0');

        $this->assertWording($error($held), 'vous pourrez régler le paiement', 'vous pourrez régler la commission', $hasPay);
        $this->assertWording($error($late), 'pour régler le paiement', 'pour régler la commission', $hasPay);
    }

    #[DataProvider('forms')]
    public function test_the_face_reads_what_the_producer_paid(string $form, bool $hasPay): void
    {
        Mail::fake();
        $booking = $this->pendingBooking($form, ['status' => BookingStatus::CommissionPaid, 'commission_paid_at' => now()]);

        app(NotifyFaceOnUgcCommissionPaid::class)->handle(new BookingCommissionPaid($booking));
        app(SendUgcCommissionPaidEmail::class)->handle(new BookingCommissionPaid($booking));

        $notification = Notification::where('user_id', $this->faceUser->id)->where('type', 'ugc_commission_paid')->sole();
        $this->assertWording($notification->data['message'], 'a réglé le paiement', 'a réglé la commission', $hasPay);
        Mail::assertQueued(UgcCommissionPaidMail::class, function (UgcCommissionPaidMail $mail) use ($hasPay): bool {
            $this->assertWording($mail->render(), 'a réglé le paiement de votre deal', 'a réglé la commission de votre deal', $hasPay);

            return true;
        });

        // Compte du Producteur supprimé : son nom disparaît de la phrase, quelle que soit sa forme.
        app(DeletedNameInNotifications::class)->replace($this->producerUser);
        $this->assertStringNotContainsString('Nala', $notification->fresh()->data['message']);
    }

    #[DataProvider('forms')]
    public function test_the_expiry_names_what_was_not_paid(string $form, bool $hasPay): void
    {
        Mail::fake();
        $booking = $this->pendingBooking($form, ['status' => BookingStatus::Expired]);

        app(NotifyPartiesOnBookingExpired::class)->handle(new BookingExpired($booking));

        $messages = Notification::where('type', 'booking_expired')->get()->map(fn (Notification $n): string => $n->data['message']);
        $this->assertNotEmpty($messages);
        foreach ($messages as $message) {
            $this->assertWording($message, "le paiement n'a pas été réglé", "la commission n'a pas été réglée", $hasPay);
        }

        $mail = fn (bool $forProducer): string => (new BookingExpiredMail($booking, BookingExpiredMail::kindFor($booking), $forProducer))->render();
        $this->assertWording($mail(true), 'Le paiement de votre demande UGC', 'La commission de votre demande UGC', $hasPay);
        $this->assertWording($mail(false), "n'a pas réglé le paiement", "n'a pas réglé la commission", $hasPay);
    }

    #[DataProvider('forms')]
    public function test_a_late_payment_is_announced_without_naming_the_commission(string $form): void
    {
        $booking = $this->pendingBooking($form, [
            'status' => BookingStatus::Expired,
            'commission_refund_reason' => UgcRefundReason::CommissionPaidAfterExpiry,
        ]);

        app(NotifyProducerOnUgcRefunded::class)->handle(new UgcCommissionRefunded($booking));

        $message = Notification::where('user_id', $this->producerUser->id)->where('type', 'ugc_commission_refunded')->sole()->data['message'];
        $this->assertStringContainsString("Paiement reçu après l'expiration de votre demande", $message);
    }
}
