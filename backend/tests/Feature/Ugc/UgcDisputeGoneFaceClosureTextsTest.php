<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\FinancialEventType;
use App\Enums\UgcDisputeType;
use App\Mail\AdminUgcGoneFaceClosedMail;
use App\Mail\UgcDisputeMail;
use App\Mail\WalletCreditedMail;
use App\Models\Booking;
use App\Models\CommissionSupplement;
use App\Models\FinancialEvent;
use App\Models\Notification;
use App\Models\ReliabilityReport;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Booking d'une Face au compte supprimé pendant un litige (correctif de revue, point 32) : la décision qui
 * laisserait le deal continuer le clôt. L'admin lit cette clôture et son montant avant de confirmer, le
 * Producteur lit pourquoi et combien, jamais « rien ne change ».
 *
 * Montants : produit seul ou prestation seule, commission de 3 000 ; payant, 44 000 = séquestre 36 000 +
 * commission 8 000.
 */
class UgcDisputeGoneFaceClosureTextsTest extends TestCase
{
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-27 10:00:00');
        Storage::fake('local');
        Storage::fake('public');
        Mail::fake();
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
        config(['alerts.critical.recipients' => ['admin@weact.test']]);
    }

    /**
     * @return array<string, array{0: UgcDisputeType, 1: bool}>
     */
    public static function disputes(): array
    {
        $cases = [];
        foreach (UgcDisputeType::cases() as $type) {
            $cases["{$type->value}, sans rémunération"] = [$type, false];
            $cases["{$type->value}, payant"] = [$type, true];
        }

        return $cases;
    }

    #[DataProvider('disputes')]
    public function test_the_admin_reads_a_closure_with_its_amount_and_the_producer_reads_why(UgcDisputeType $type, bool $paid): void
    {
        $booking = $this->bookingFor($type, $paid);
        $dispute = $this->makeDispute($booking, $type);
        $this->deleteFaceAccount();
        $amount = $paid ? 44000 : 3000;
        $label = $paid ? '44 000 F CFA' : '3 000 F CFA';
        $outcome = $type->closesInFavorOfFace() ? 'favor_producer' : 'favor_face';

        $option = $this->readable($this->option($outcome, $dispute));
        $this->assertTrue($option['closes_deal']);
        $this->assertSame($amount, $option['refund_amount']);
        $this->assertNull($option['blocked_reason']);
        $this->assertSame([
            ['closed', null, 'Booking clos : la Face a supprimé son compte'],
            ['wallet', $label, $paid ? 'rendus à Nala Cosmétiques' : 'de commission rendus à Nala Cosmétiques'],
        ], $option['summary']);
        $this->assertSame([
            ['closed', null, 'Le booking est clos : la Face a supprimé son compte et ne livrera pas ses vidéos.'],
            ['wallet', $label, ($paid ? '' : 'de commission ').'sont crédités sur le portefeuille de Nala Cosmétiques.'],
        ], $option['confirm']['consequences']);
        $this->assertSame("Clore et rendre {$label}", $option['confirm']['submit_label']);

        // Montant lu avant la suppression du compte : rien ne bouge, l'admin relit.
        $this->resolve($dispute, 0, $outcome)->assertStatus(409);
        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertBalances(0, 0);

        $this->resolve($dispute, $amount, $outcome)->assertOk();

        $this->assertSame(BookingStatus::CancelledByFace, $booking->fresh()->status);
        $this->assertBalances($amount, 0);
        $this->assertSame($amount, $this->credited($booking));
        $this->assertSame($amount, $this->refundEvents($booking));
        $this->assertSame($amount, $dispute->fresh()->refunded_amount);

        $closure = "Le booking est clos\u{00A0}: la Face a supprimé son compte. ".($paid ? "44\u{202F}000" : "3\u{202F}000")."\u{00A0}F\u{00A0}CFA ont été crédités sur votre portefeuille.";
        $message = Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'ugc_dispute_resolved')->sole()->data['message'];
        $this->assertStringContainsString($closure, $message);
        $this->assertStringNotContainsString('rien ne change', $message);
        $this->assertStringNotContainsString('continue', $message);
        Mail::assertQueued(UgcDisputeMail::class, fn (UgcDisputeMail $mail): bool => $mail->hasTo($this->producerUser->email)
            && str_contains(html_entity_decode($mail->render(), ENT_QUOTES), $closure));
        $this->assertAnnouncedOnce('ugc_dispute_resolved');

        $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$booking->uuid}")
            ->assertOk()
            ->assertJsonPath('data.ugc_dispute.disputes.0.face_gone_refund', $amount)
            ->assertJsonPath('data.ugc_dispute.disputes.0.amounts', null);
        $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes/history')
            ->assertOk()
            ->assertJsonPath('data.0.refunded_amount', $amount);
    }

    /** Décision du PO du 2026-12-21 : la clôture rend aussi le complément payé, l'admin le lit avant de confirmer. */
    public function test_the_admin_reads_that_the_paid_supplement_follows_a_gone_face_closure(): void
    {
        $booking = $this->bookingFor(UgcDisputeType::ReceptionContested, false);
        $dispute = $this->makeDispute($booking, UgcDisputeType::ReceptionContested);
        $report = new ReliabilityReport(['producer_user_id' => $this->producerUser->id, 'status' => 'proven', 'decided_at' => now()]);
        $report->owner()->associate($booking);
        $report->save();
        $supplement = CommissionSupplement::query()->create([
            'reliability_report_id' => $report->id, 'producer_user_id' => $this->producerUser->id, 'amount' => 3500,
            'status' => 'paid', 'paid_at' => now(), 'fedapay_transaction_id' => '9901',
        ]);
        $this->deleteFaceAccount();

        $option = $this->readable($this->option('favor_face', $dispute));
        $this->assertSame([
            ['closed', null, 'Le booking est clos : la Face a supprimé son compte et ne livrera pas ses vidéos.'],
            ['wallet', '3 000 F CFA', 'de commission sont crédités sur le portefeuille de Nala Cosmétiques.'],
            ['wallet', null, 'Le complément de commission payé (3 500 F CFA) lui est aussi rendu.'],
        ], $option['confirm']['consequences']);
        $this->assertSame(3000, $option['refund_amount']);

        $this->resolve($dispute, 3000, 'favor_face')->assertOk();

        $this->assertBalances(3000 + 3500, 0);
        $this->assertSame(3000, $this->credited($booking));
        $this->assertSame('refunded', $supplement->fresh()->status->value);
    }

    /** Séquestre déjà rendu à la suspension : seule la commission reste à rendre. */
    public function test_an_escrow_already_returned_is_not_announced_again(): void
    {
        $booking = $this->bookingFor(UgcDisputeType::ReceptionContested, paid: true);
        $dispute = $this->makeDispute($booking);
        $this->suspendFace($booking);
        $this->assertBalances(36000, 0);
        $this->deleteFaceAccount();

        $option = $this->readable($this->option('favor_face', $dispute));
        $this->assertSame(8000, $option['refund_amount']);
        $this->assertSame(['wallet', '8 000 F CFA', 'de commission rendus à Nala Cosmétiques'], $option['summary'][1]);

        $this->resolve($dispute, 8000, 'favor_face')->assertOk();
        $this->assertBalances(44000, 0);
        $this->assertSame(44000, $this->refundEvents($booking));
    }

    /** Booking déjà terminé : rien à clore, les mots ne changent pas. */
    public function test_an_ended_booking_keeps_its_words(): void
    {
        $booking = $this->bookingFor(UgcDisputeType::ReceptionContested, paid: false);
        $booking->update(['status' => BookingStatus::Completed]);
        $dispute = $this->makeDispute($booking);
        $this->deleteFaceAccount();

        $option = $this->readable($this->option('favor_face', $dispute));
        $this->assertFalse($option['closes_deal']);
        $this->assertSame(0, $option['refund_amount']);
        $this->assertSame(['check', null, 'Le deal est déjà terminé'], $option['summary'][0]);

        $this->resolve($dispute, 0, 'favor_face')->assertOk();
        $message = Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'ugc_dispute_resolved')->sole()->data['message'];
        $this->assertStringContainsString('rien ne change', $message);
        $this->assertBalances(0, 0);
    }

    /**
     * @return array<string, array{0: UgcDisputeType, 1: bool, 2: string}>
     */
    public static function withdrawals(): array
    {
        return [
            'réception contestée, produit seul' => [UgcDisputeType::ReceptionContested, false, 'Votre contestation est retirée.'],
            'réception contestée, payant' => [UgcDisputeType::ReceptionContested, true, 'Votre contestation est retirée.'],
            'fausse confirmation, prestation seule' => [UgcDisputeType::FalseVisitConfirmation, false, 'Votre signalement est retiré.'],
            'fausse confirmation, payante' => [UgcDisputeType::FalseVisitConfirmation, true, 'Votre signalement est retiré.'],
        ];
    }

    #[DataProvider('withdrawals')]
    public function test_a_producer_who_withdraws_reads_the_closure_and_its_amount(UgcDisputeType $type, bool $paid, string $withdrawn): void
    {
        $booking = $this->bookingFor($type, $paid);
        $dispute = $this->makeDispute($booking, $type);
        $this->deleteFaceAccount();
        $amount = $paid ? 44000 : 3000;

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw")
            ->assertOk()
            ->assertJsonPath('message', "{$withdrawn} Le booking est clos\u{00A0}: la Face a supprimé son compte. ".($paid ? "44\u{202F}000" : "3\u{202F}000")."\u{00A0}F\u{00A0}CFA ont été crédités sur votre portefeuille.")
            ->assertJsonPath('data.disputes.0.face_gone_refund', $amount);

        $this->assertBalances($amount, 0);
        $this->assertSame($amount, $this->credited($booking));
        $this->assertSame($amount, $this->refundEvents($booking));

        $subject = $type === UgcDisputeType::ReceptionContested ? 'Vous avez retiré votre contestation' : 'Vous avez retiré votre signalement';
        $message = $this->assertAnnouncedOnce('ugc_dispute_withdrawn');
        $this->assertStringContainsString($subject, $message);
        $this->assertStringContainsString("Le booking est clos\u{00A0}: la Face a supprimé son compte. ".($paid ? "44\u{202F}000" : "3\u{202F}000")."\u{00A0}F\u{00A0}CFA ont été crédités", $message);
    }

    /** Ce que le retrait rendra, lu avant de confirmer, par le Producteur seul. */
    #[DataProvider('withdrawals')]
    public function test_the_producer_reads_what_a_withdrawal_would_return(UgcDisputeType $type, bool $paid): void
    {
        $booking = $this->bookingFor($type, $paid);
        $this->makeDispute($booking, $type);
        $path = 'data.ugc_dispute.disputes.0.withdrawal_refund';

        // Face toujours là : le retrait ne clôt rien.
        $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$booking->uuid}")->assertOk()->assertJsonPath($path, null);
        $this->actingAs($this->faceUser)->getJson("/api/v1/bookings/{$booking->uuid}")->assertOk()->assertJsonMissingPath($path);

        $this->deleteFaceAccount();

        $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$booking->uuid}")->assertOk()
            ->assertJsonPath($path, $paid ? 44000 : 3000);
        $this->assertBalances(0, 0);
        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
    }

    /** Séquestre déjà rendu à la suspension : seule la commission est annoncée. */
    public function test_the_withdrawal_amount_leaves_out_an_escrow_already_returned(): void
    {
        $booking = $this->bookingFor(UgcDisputeType::ReceptionContested, paid: true);
        $dispute = $this->makeDispute($booking);
        $this->suspendFace($booking);
        $this->deleteFaceAccount();

        $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$booking->uuid}")->assertOk()
            ->assertJsonPath('data.ugc_dispute.disputes.0.withdrawal_refund', 8000);

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw")->assertOk()
            ->assertJsonPath('data.disputes.0.withdrawal_refund', null)
            ->assertJsonPath('data.disputes.0.face_gone_refund', 8000);
        $this->assertBalances(44000, 0);
        $this->assertSame(44000, $this->refundEvents($booking));
    }

    /** Litige ouvert par la Face, ou booking déjà terminé : le Producteur n'a rien à retirer, ou rien ne serait rendu. */
    public function test_no_withdrawal_amount_when_the_withdrawal_returns_nothing(): void
    {
        $reported = $this->bookingFor(UgcDisputeType::ProductDamaged, paid: false);
        $this->makeDispute($reported, UgcDisputeType::ProductDamaged);
        $ended = $this->bookingFor(UgcDisputeType::ReceptionContested, paid: false);
        $ended->update(['status' => BookingStatus::Completed]);
        $this->makeDispute($ended);
        $this->deleteFaceAccount();

        foreach ([$reported, $ended] as $booking) {
            $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$booking->uuid}")->assertOk()
                ->assertJsonPath('data.ugc_dispute.disputes.0.withdrawal_refund', null);
        }
    }

    /** Face toujours là : ni clôture ni montant. */
    public function test_a_withdrawal_with_a_living_face_announces_no_closure(): void
    {
        $booking = $this->bookingFor(UgcDisputeType::ReceptionContested, paid: false);
        $dispute = $this->makeDispute($booking);

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/disputes/{$dispute->uuid}/withdraw")
            ->assertOk()
            ->assertJsonPath('message', 'Votre contestation est retirée.')
            ->assertJsonPath('data.disputes.0.face_gone_refund', null);

        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertBalances(0, 0);
        // Le Producteur sait ce qu'il a retiré : seule la Face est prévenue.
        $this->assertSame(0, Notification::query()->where('user_id', $this->producerUser->id)->count());
        Mail::assertNotQueued(UgcDisputeMail::class, fn (UgcDisputeMail $mail): bool => $mail->hasTo($this->producerUser->email));
    }

    /** Un seul avis et un seul e-mail annoncent le montant au Producteur (point 35) ; l'admin garde le sien. */
    private function assertAnnouncedOnce(string $type): string
    {
        $notification = Notification::query()->where('user_id', $this->producerUser->id)->sole();
        $this->assertSame($type, $notification->type);
        Mail::assertNotQueued(WalletCreditedMail::class);
        $this->assertCount(1, Mail::queued(UgcDisputeMail::class, fn (UgcDisputeMail $mail): bool => $mail->hasTo($this->producerUser->email)));
        Mail::assertQueued(AdminUgcGoneFaceClosedMail::class);

        return $notification->data['message'];
    }

    private function bookingFor(UgcDisputeType $type, bool $paid): Booking
    {
        $booking = match ($type) {
            UgcDisputeType::ReceptionContested, UgcDisputeType::ProductDamaged => $this->makeReceivedDeal($paid ? 'paid_booking' : 'product_booking'),
            UgcDisputeType::ProductNotReceived => $this->makeShippedDeal($paid ? 'paid_booking' : 'product_booking'),
            UgcDisputeType::FalseVisitConfirmation => $this->makeVisitedPrestation($paid ? 'paid_prestation' : 'prestation_only'),
            UgcDisputeType::PrestationNotProvided => $this->makePrestationDeal($paid ? 'paid_prestation' : 'prestation_only'),
        };
        $this->assertInstanceOf(Booking::class, $booking);

        return $booking;
    }

    /** Adresse neutralisée, ce que lit User::isDeletedAccount : la suppression réelle refuse un séquestre encore bloqué. */
    private function deleteFaceAccount(): void
    {
        $this->faceUser->update(['email' => User::anonymizedEmailFor($this->faceUser->id)]);
    }

    private function credited(Booking $booking): int
    {
        return (int) WalletTransaction::query()->where('booking_id', $booking->id)->where('type', 'credit')->sum('amount');
    }

    private function refundEvents(Booking $booking): int
    {
        return (int) FinancialEvent::query()->where('booking_id', $booking->id)->where('type', FinancialEventType::Refund->value)->sum('amount');
    }
}
