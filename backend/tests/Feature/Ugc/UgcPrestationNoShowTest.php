<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\EscrowStatus;
use App\Enums\FinancialEventType;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcRefundReason;
use App\Enums\UgcSuspensionAppealStatus;
use App\Enums\UgcSuspensionReason;
use App\Enums\UgcTunnelStatus;
use App\Enums\WalletCreditMotif;
use App\Mail\WalletCreditedMail;
use App\Models\Booking;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\FinancialEvent;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\UgcDispute;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\PlatformRevenueService;
use App\Services\Ugc\UgcSuspensionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Ugc\Concerns\DispatchesFedapayWebhooks;
use Tests\TestCase;

/**
 * Booking prestation, la Face ne vient pas (#322) : 48 h après la fin de la période de validité, sans
 * confirmation de passage ni litige ouvert, la tâche des délais suspend la Face 7 jours, rend la
 * commission au Producteur en crédit (et le séquestre d'un UGC payant), et clôt le booking.
 *
 * Booking créé le mardi 22 décembre 2026 à 10:00 UTC, période de validité du jeudi 24 décembre 2026
 * au mardi 5 janvier 2027. Le Bénin vit à UTC+1 toute l'année : la période se ferme le 5 janvier à
 * 23:00:00 UTC (6 janvier 00:00 au Bénin) ; 48 h plus tard, le 7 janvier 2027 à 23:00:00 UTC.
 */
class UgcPrestationNoShowTest extends TestCase
{
    use DispatchesFedapayWebhooks;
    use RefreshDatabase;

    private const LAST_SECOND_BEFORE = '2027-01-07 22:59:59';

    private const THRESHOLD = '2027-01-07 23:00:00';

    private const FACE_NOTICE = "Votre compte UGC est suspendu\u{00A0}: aucun passage n'a été confirmé pour « Soin visage éclat 60 min » pendant la période de validité, et le booking est clos. Vous pouvez faire appel depuis votre page de suspension.";

    private const PRODUCER_NOTICE = "Votre booking UGC « Soin visage éclat 60 min » est clos\u{00A0}: la Face n'a pas confirmé son passage pendant la période de validité. %s ont été crédités sur votre portefeuille WeAct.";

    private User $producerUser;

    private User $faceUser;

    private Face $face;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-22 10:00:00');
        Storage::fake('local');
        Queue::fake();
        Mail::fake();

        $producer = Producer::factory()->create();
        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $producer->id,
            'balance' => 0,
        ]);

        $this->face = Face::factory()->create(['is_available' => true, 'prenom' => 'Aïcha', 'nom' => 'Bello']);
        $this->faceUser = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $this->face->id,
            'balance' => 0,
        ]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);
    }

    // ===================================================================
    // Prestation seule
    // ===================================================================

    /** Valeur 60 000 : commission de 3 000 (5 %), seul montant payé. */
    public function test_a_prestation_only_booking_without_a_visit_is_closed_48_hours_after_the_period(): void
    {
        $booking = $this->acceptedPrestation();
        $this->assertSame(3000, (int) $booking->commission_ugc);

        // 47 h 59 min 59 s après la fin de la période : rien.
        Carbon::setTestNow(self::LAST_SECOND_BEFORE);
        $this->processDeadlines();
        $this->assertNothingHappened($booking);

        Notification::query()->delete();
        Carbon::setTestNow(self::THRESHOLD);
        $this->processDeadlines();

        // Argent : portefeuille, journal financier, revenus admin.
        $this->assertSame(3000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame([3000], $this->credits($booking));
        $refund = FinancialEvent::query()->where('booking_id', $booking->id)->where('type', FinancialEventType::Refund->value)->sole();
        $this->assertSame(3000, (int) $refund->amount);
        $this->assertSame(0, app(PlatformRevenueService::class)->fromBookings());

        // Booking clos, raison propre au cas ; le tunnel reste « en attente de passage ».
        $booking->refresh();
        $this->assertSame(BookingStatus::CancelledByFace, $booking->status);
        $this->assertSame(Booking::FACE_GONE_CLOSURE_REASON, $booking->cancellation_reason);
        $this->assertSame(UgcRefundReason::FaceDidNotShowUp, $booking->commission_refund_reason);
        $this->assertSame('2027-01-07 23:00:00', $booking->commission_refunded_at?->format('Y-m-d H:i:s'));
        $this->assertSame(UgcTunnelStatus::AwaitingVisit, $booking->shipment()->firstOrFail()->tunnel_status);

        // Face suspendue 7 jours, avec sa raison.
        $suspension = UgcSuspension::query()->where('face_id', $this->face->id)->sole();
        $this->assertSame(UgcSuspensionReason::VisitNotConfirmed, $suspension->reason);
        $this->assertSame('2027-01-07 23:00:00', $suspension->suspended_at->format('Y-m-d H:i:s'));
        $this->assertNull($suspension->reactivated_at);
        $this->assertSame($booking->shipment()->firstOrFail()->id, $suspension->shipment_id);
        $this->assertSame(UgcSuspensionAppealStatus::None, $suspension->appeal_status);

        // La Face sait pourquoi ; le Producteur est prévenu du crédit, sans apprendre la suspension.
        $faceNotice = Notification::query()->where('user_id', $this->faceUser->id)->sole();
        $this->assertSame('ugc_account_suspended', $faceNotice->type);
        $this->assertSame(self::FACE_NOTICE, $faceNotice->data['message']);
        $this->assertSame('/face/ugc/suspension', $faceNotice->data['url']);

        $producerNotice = Notification::query()->where('user_id', $this->producerUser->id)->sole();
        $this->assertSame('ugc_commission_refunded', $producerNotice->type);
        $this->assertSame(sprintf(self::PRODUCER_NOTICE, "3\u{202F}000\u{00A0}F\u{00A0}CFA"), $producerNotice->data['message']);
        $this->assertStringNotContainsStringIgnoringCase('susp', (string) json_encode($producerNotice->data));
        Mail::assertQueued(WalletCreditedMail::class, 1);
        Mail::assertQueued(WalletCreditedMail::class, fn (WalletCreditedMail $mail) => $mail->amount === 3000
            && $mail->motif === WalletCreditMotif::UgcBookingClosedRefund
            && $mail->hasTo($this->producerUser->email));

        // Deuxième passage : rien de plus.
        $money = $this->money();
        $this->processDeadlines();
        $this->assertSame($money, $this->money());
        $this->assertSame(1, UgcSuspension::query()->count());
        $this->assertSame(2, Notification::query()->count());
        Mail::assertQueued(WalletCreditedMail::class, 1);

        // Levée automatique 7 jours après, par la règle existante ; le booking reste clos.
        Carbon::setTestNow('2027-01-14 23:00:00');
        $this->artisan('ugc:enforce-suspensions')->assertSuccessful();
        $this->assertSame('2027-01-14 23:00:00', $suspension->fresh()->reactivated_at?->format('Y-m-d H:i:s'));
        $this->assertSame(BookingStatus::CancelledByFace, $booking->fresh()->status);
        $this->assertSame($money, $this->money());
        $this->processDeadlines();
        $this->assertSame(1, UgcSuspension::query()->count());
    }

    // ===================================================================
    // Prestation payante
    // ===================================================================

    /**
     * Face Pro, rémunération 40 000 : payé 44 000, séquestre 36 000, commission 8 000. Les deux sont
     * rendus, 44 000 au total, en une seule notification et un seul e-mail.
     */
    public function test_a_paid_prestation_booking_gets_its_escrow_back_on_top_of_the_commission(): void
    {
        $booking = $this->acceptedPrestation(['type_compensation' => 'hybrid', 'montant_remuneration' => 40000, 'nombre_videos' => 2]);
        $this->assertSame(44000, (int) $booking->montant_total_producteur);
        $this->assertSame(36000, (int) $booking->montant_face_recoit);
        $this->assertSame(8000, (int) $booking->commission_ugc);
        $this->assertSame(EscrowStatus::Locked->value, $booking->escrowTransaction()->firstOrFail()->status);

        Carbon::setTestNow(self::LAST_SECOND_BEFORE);
        $this->processDeadlines();
        $this->assertNothingHappened($booking);

        Notification::query()->delete();
        Carbon::setTestNow(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertSame(44000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame([36000, 8000], $this->credits($booking));
        $this->assertSame([36000, 8000], FinancialEvent::query()->where('booking_id', $booking->id)
            ->where('type', FinancialEventType::Refund->value)->orderBy('id')->pluck('amount')->map(fn ($a) => (int) $a)->all());
        $this->assertSame(0, app(PlatformRevenueService::class)->fromBookings());
        $this->assertSame(EscrowStatus::Refunded->value, $booking->escrowTransaction()->firstOrFail()->status);
        $this->assertSame(0, (int) $this->faceUser->fresh()->balance);

        $booking->refresh();
        $this->assertSame(BookingStatus::CancelledByFace, $booking->status);
        $this->assertSame(UgcRefundReason::FaceDidNotShowUp, $booking->commission_refund_reason);
        $this->assertSame(UgcSuspensionReason::VisitNotConfirmed, UgcSuspension::query()->where('face_id', $this->face->id)->sole()->reason);

        $producerNotice = Notification::query()->where('user_id', $this->producerUser->id)->sole();
        $this->assertSame(sprintf(self::PRODUCER_NOTICE, "44\u{202F}000\u{00A0}F\u{00A0}CFA"), $producerNotice->data['message']);
        $this->assertSame(self::FACE_NOTICE, Notification::query()->where('user_id', $this->faceUser->id)->sole()->data['message']);
        Mail::assertQueued(WalletCreditedMail::class, 1);
        Mail::assertQueued(WalletCreditedMail::class, fn (WalletCreditedMail $mail) => $mail->amount === 44000
            && $mail->motif === WalletCreditMotif::UgcBookingClosedRefund);

        $money = $this->money();
        $this->processDeadlines();
        $this->assertSame($money, $this->money());
        Mail::assertQueued(WalletCreditedMail::class, 1);
    }

    // ===================================================================
    // Ce qui gagne sur la règle
    // ===================================================================

    /** Litige ouvert (dont la « prestation non assurée » de #321) : l'admin décide. Retiré : la règle s'applique. */
    public function test_nothing_happens_while_a_dispute_is_open(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow(self::THRESHOLD);
        $dispute = $this->openDispute($booking);

        $this->processDeadlines();
        $this->assertNothingHappened($booking);

        $dispute->update(['status' => UgcDisputeStatus::Withdrawn, 'withdrawn_at' => now()]);
        $this->processDeadlines();
        $this->assertSame(BookingStatus::CancelledByFace, $booking->fresh()->status);
        $this->assertSame(3000, (int) $this->producerUser->fresh()->balance);
    }

    /** Litige ouvert entre la sélection de la tâche et le verrou : relu sous verrou, il gagne. */
    public function test_a_dispute_opened_after_the_selection_wins(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow(self::THRESHOLD);
        $stale = $booking->shipment()->firstOrFail();
        $this->openDispute($booking);

        $this->assertFalse(app(UgcSuspensionService::class)->closeNoShowPrestation($stale));
        $this->assertNothingHappened($booking);
    }

    /** Passage confirmé le dernier jour de la période : le deal continue (vidéo sur place due le 8 janvier). */
    public function test_nothing_happens_once_the_visit_is_confirmed(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2027-01-05 12:00:00');
        $this->actingAs($this->faceUser)->post(
            "/api/v1/face/shipments/{$booking->shipment()->firstOrFail()->uuid}/confirm-visit",
            ['visit_photos' => [UploadedFile::fake()->image('cabine.jpg', 800, 600)], 'value_answer' => 'yes'],
            ['Accept' => 'application/json'],
        )->assertOk();

        Carbon::setTestNow(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertNull($booking->fresh()->commission_refunded_at);
        $this->assertSame(UgcTunnelStatus::Received, $booking->shipment()->firstOrFail()->tunnel_status);
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, UgcSuspension::query()->count());
    }

    /** Passage confirmé entre la sélection et le verrou : l'envoi est relu sous verrou. */
    public function test_a_visit_confirmed_after_the_selection_wins(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow(self::THRESHOLD);
        $stale = $booking->shipment()->firstOrFail();
        $booking->shipment()->update(['tunnel_status' => UgcTunnelStatus::Received, 'recu_le' => '2027-01-05 12:00:00']);

        $this->assertFalse(app(UgcSuspensionService::class)->closeNoShowPrestation($stale));
        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertSame(0, UgcSuspension::query()->count());
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
    }

    // ===================================================================
    // Face déjà suspendue, produit
    // ===================================================================

    /**
     * Face déjà suspendue pour un autre deal : le booking est clos, sans deuxième suspension. Elle est
     * prévenue de la clôture, sans nouvel avis de suspension.
     */
    public function test_a_face_already_suspended_elsewhere_is_not_suspended_twice(): void
    {
        $booking = $this->acceptedPrestation();
        $earlier = UgcSuspension::create([
            'face_id' => $this->face->id,
            'shipment_id' => null,
            'reason' => UgcSuspensionReason::UnboxingDeadlineMissed,
            'appeal_status' => UgcSuspensionAppealStatus::None,
            'suspended_at' => '2027-01-03 10:00:00',
        ]);
        Notification::query()->delete();

        Carbon::setTestNow(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertSame(BookingStatus::CancelledByFace, $booking->fresh()->status);
        $this->assertSame(3000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame([$earlier->id], UgcSuspension::query()->pluck('id')->all());
        $faceNotice = Notification::query()->where('user_id', $this->faceUser->id)->sole();
        $this->assertSame('ugc_booking_closed_no_visit', $faceNotice->type);
        $this->assertSame("Votre booking UGC « Soin visage éclat 60 min » est clos\u{00A0}: aucun passage n'a été confirmé pendant la période de validité.", $faceNotice->data['message']);
        $this->assertSame("/face/bookings/{$booking->uuid}", $faceNotice->data['url']);

        // Deuxième passage : rien de plus.
        $this->processDeadlines();
        $this->assertSame(1, Notification::query()->where('user_id', $this->faceUser->id)->count());
    }

    /**
     * Un booking produit n'est jamais concerné, même dans une forme impossible (envoi en attente de
     * passage, période échue) : la règle ne lit que les prestations.
     */
    public function test_a_product_booking_is_never_concerned(): void
    {
        $booking = $this->acceptedPrestation();
        $booking->update(['ugc_nature' => 'product']);

        Carbon::setTestNow('2027-02-01 10:00:00');
        $this->processDeadlines();

        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, UgcSuspension::query()->count());
    }

    // ===================================================================
    // Page de suspension de la Face
    // ===================================================================

    public function test_the_suspension_page_says_why_and_offers_no_late_completion(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow(self::THRESHOLD);
        $this->processDeadlines();

        $this->actingAs($this->faceUser)->getJson('/api/v1/face/ugc/suspension')
            ->assertOk()
            ->assertJsonPath('data.is_suspended', true)
            ->assertJsonPath('data.suspension.reason', 'visit_not_confirmed')
            ->assertJsonPath('data.suspension.reason_label', 'Passage non confirmé pendant la période de validité')
            ->assertJsonPath('data.suspension.deal.owner_uuid', $booking->uuid)
            ->assertJsonPath('data.suspension.deal.product_name', 'Soin visage éclat 60 min')
            // Fin de la période : 5 janvier 23:59:59 au Bénin, soit 6 janvier 00:00 au Bénin.
            ->assertJsonPath('data.suspension.deal.missed_deadline_at', '2027-01-05T23:00:00+00:00');

        $this->actingAs($this->faceUser)->postJson('/api/v1/face/ugc/suspension/resume')
            ->assertStatus(422)
            ->assertJsonPath('error.message', "Ce deal n'est plus disponible pour une reprise.");
        $this->assertSame(UgcTunnelStatus::AwaitingVisit, $booking->shipment()->firstOrFail()->tunnel_status);
    }

    // ===================================================================
    // Aides
    // ===================================================================

    /**
     * Booking prestation créé, payé et accepté par les routes (forme réelle de l'envoi : en attente de
     * passage, sans données d'expédition).
     *
     * @param  array<string, mixed>  $extra
     */
    private function acceptedPrestation(array $extra = []): Booking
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
                'validity_starts_on' => '2026-12-24',
                'validity_ends_on' => '2027-01-05',
                // Avec une preuve, la demande ne passe pas par la vérification de l'admin (#316).
                'price_proof_links' => ['https://example.com/tarifs'],
                ...$extra,
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');

        $booking = Booking::where('uuid', $uuid)->firstOrFail();
        $booking->update(['fedapay_transaction_id' => 950]);
        $this->dispatchWebhook('transaction.approved', 950, 'ref_950');

        $this->actingAs($this->faceUser)
            ->postJson("/api/v1/bookings/{$booking->uuid}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Accepted->value);

        $booking->refresh();
        $this->assertSame(UgcTunnelStatus::AwaitingVisit, $booking->shipment()->firstOrFail()->tunnel_status);

        return $booking;
    }

    private function openDispute(Booking $booking): UgcDispute
    {
        return $booking->ugcDisputes()->create([
            'type' => UgcDisputeType::ProductNotReceived,
            'reason' => null,
            'message' => 'Le salon était fermé le jour convenu.',
            'status' => UgcDisputeStatus::Open,
            'opened_by_user_id' => $this->faceUser->id,
            'opened_at' => now(),
        ]);
    }

    private function processDeadlines(): void
    {
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
    }

    private function assertNothingHappened(Booking $booking): void
    {
        $booking->refresh();
        $this->assertSame(BookingStatus::Accepted, $booking->status);
        $this->assertNull($booking->commission_refunded_at);
        $this->assertSame(UgcTunnelStatus::AwaitingVisit, $booking->shipment()->firstOrFail()->tunnel_status);
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, WalletTransaction::query()->where('booking_id', $booking->id)->count());
        $this->assertSame(0, UgcSuspension::query()->count());
    }

    /** @return list<int> */
    private function credits(Booking $booking): array
    {
        return WalletTransaction::query()->where('booking_id', $booking->id)->where('type', 'credit')
            ->orderBy('id')->pluck('amount')->map(fn ($a) => (int) $a)->values()->all();
    }

    /** @return array<string, mixed> */
    private function money(): array
    {
        return [
            'soldes' => User::query()->orderBy('id')->pluck('balance', 'id')->all(),
            'mouvements' => WalletTransaction::query()->count(),
            'journal' => FinancialEvent::query()->count(),
            'statuts' => Booking::query()->orderBy('id')->pluck('status', 'id')->map(fn (BookingStatus $s) => $s->value)->all(),
            'revenu' => app(PlatformRevenueService::class)->fromBookings(),
        ];
    }
}
