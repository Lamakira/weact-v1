<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\EscrowStatus;
use App\Enums\FinancialEventType;
use App\Enums\UgcRefundReason;
use App\Enums\UgcSuspensionAppealStatus;
use App\Enums\UgcSuspensionReason;
use App\Enums\UgcTunnelStatus;
use App\Enums\WalletCreditMotif;
use App\Mail\WalletCreditedMail;
use App\Models\Booking;
use App\Models\Deliverable;
use App\Models\FinancialEvent;
use App\Models\ImageContract;
use App\Models\Notification;
use App\Models\Shipment;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\PlatformRevenueService;
use App\Services\Ugc\UgcRefundService;
use App\Services\Ugc\UgcSuspensionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Décision 1 du PO (2026-12-17, fenêtre confirmée le 2026-12-18) : la Face d'un booking UGC suspendue
 * qui ne reprend pas son deal dans sa fenêtre de reprise. Au passage horaire qui suit la fin de la
 * fenêtre, la commission est rendue au Producteur en crédit, même produit déjà envoyé, et le booking est
 * clos. Le séquestre d'un UGC payant est déjà rendu par la suspension.
 */
class AbandonedUgcBookingClosureTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const PRODUCER_NOTICE = "Votre booking UGC « Coffret karité » est clos\u{00A0}: la Face n'a pas livré ses vidéos. %s ont été crédités sur votre portefeuille WeAct.";

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->setUpDisputeParties();
    }

    /**
     * Forme du booking bloqué en production (mesurée le 2026-12-18) : produit seul, commission de
     * 2 500 F payée et jamais rendue, produit envoyé et reçu, envoi suspendu, suspension levée
     * automatiquement depuis longtemps.
     */
    public function test_the_booking_stuck_in_production_is_closed_and_its_commission_given_back(): void
    {
        $this->travelTo('2026-12-18 10:00:00');
        $booking = $this->stuckProductOnlyBooking();
        $contract = $this->effectiveContract($booking);
        $this->assertSame(2500, app(PlatformRevenueService::class)->fromBookings());

        $this->enforce();

        $this->assertSame(2500, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(2500, (int) WalletTransaction::query()->where('booking_id', $booking->id)->where('type', 'credit')->sole()->amount);
        $refund = FinancialEvent::query()->where('booking_id', $booking->id)->sole();
        $this->assertSame(FinancialEventType::Refund, $refund->type);
        $this->assertSame(2500, (int) $refund->amount);
        $this->assertSame(0, app(PlatformRevenueService::class)->fromBookings());

        $booking->refresh();
        $this->assertSame(BookingStatus::CancelledByFace, $booking->status);
        $this->assertSame(Booking::FACE_GONE_CLOSURE_REASON, $booking->cancellation_reason);
        $this->assertSame(UgcRefundReason::FaceSuspendedWithoutResume, $booking->commission_refund_reason);
        $this->assertNotNull($booking->commission_refunded_at);
        $this->assertSame(UgcTunnelStatus::Suspended, $booking->shipment->tunnel_status);

        // Rien n'est retiré sans litige : le contrat d'image déjà effectif reste en place.
        $contract->refresh();
        $this->assertNotNull($contract->effective_at);
        $this->assertNull($contract->voided_at);

        $notice = Notification::query()->where('user_id', $this->producerUser->id)->sole();
        $this->assertSame('ugc_commission_refunded', $notice->type);
        $this->assertSame(sprintf(self::PRODUCER_NOTICE, "2\u{202F}500\u{00A0}F\u{00A0}CFA"), $notice->data['message']);
        $this->assertStringNotContainsStringIgnoringCase('susp', (string) json_encode($notice->data));
        Mail::assertQueued(WalletCreditedMail::class, fn (WalletCreditedMail $mail) => $mail->amount === 2500
            && $mail->motif === WalletCreditMotif::UgcBookingClosedRefund
            && $mail->hasTo($this->producerUser->email));
        $this->assertSame('Remboursement : booking UGC clos sans les vidéos', WalletCreditMotif::UgcBookingClosedRefund->label());

        // Deuxième passage : rien de plus.
        $money = $this->money();
        $this->enforce();
        $this->assertSame($money, $this->money());
        $this->assertSame(1, Notification::query()->where('user_id', $this->producerUser->id)->count());
        Mail::assertQueuedCount(1);
    }

    /**
     * UGC payant (rémunération 40 000, payé 44 000, séquestre 36 000, commission 8 000) : la suspension
     * a déjà rendu les 36 000, la fin de la fenêtre rend les 8 000 de commission.
     */
    public function test_a_paid_booking_gets_its_commission_back_on_top_of_the_escrow(): void
    {
        $this->freezeSecond();
        $booking = $this->suspendedBooking('paid_booking');
        // Payant : le contrat signé ne prend effet qu'à la fin du deal. La clôture ne l'annule pas (C3).
        $contract = $this->signedContract($booking, effectiveAt: null);
        $this->assertSame(36000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(8000, app(PlatformRevenueService::class)->fromBookings());
        Notification::query()->delete();

        // Dernière seconde de la fenêtre : rien.
        $this->travel(7)->days();
        $this->enforce();
        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertSame(36000, (int) $this->producerUser->fresh()->balance);

        $this->travel(1)->seconds();
        $this->enforce();

        $this->assertSame(44000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, app(PlatformRevenueService::class)->fromBookings());
        $this->assertSame([36000, 8000], FinancialEvent::query()->where('booking_id', $booking->id)
            ->where('type', FinancialEventType::Refund->value)->orderBy('id')->pluck('amount')->map(fn ($a) => (int) $a)->all());
        $booking->refresh();
        $this->assertSame(BookingStatus::CancelledByFace, $booking->status);
        $this->assertSame(UgcRefundReason::FaceSuspendedWithoutResume, $booking->commission_refund_reason);

        $notice = Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'ugc_commission_refunded')->sole();
        $this->assertSame(sprintf(self::PRODUCER_NOTICE, "8\u{202F}000\u{00A0}F\u{00A0}CFA"), $notice->data['message']);
        Mail::assertQueued(WalletCreditedMail::class, fn (WalletCreditedMail $mail) => $mail->amount === 8000
            && $mail->motif === WalletCreditMotif::UgcBookingClosedRefund);

        $this->assertNull($contract->fresh()->voided_at);

        $money = $this->money();
        $this->enforce();
        $this->assertSame($money, $this->money());
    }

    /**
     * Cœur partagé (#312, #322) appelé sans aucun envoi, séquestre encore bloqué : la part de la Face et
     * la commission sont rendues, 36 000 + 8 000. Un deuxième appel ne rend rien.
     */
    public function test_the_shared_closure_gives_back_a_held_escrow_and_the_commission_without_any_shipment(): void
    {
        $this->freezeSecond();
        $booking = $this->makeReceivedDeal('paid_booking');
        $booking->shipment()->delete();

        $this->assertSame(44000, $this->closeAsGone($booking));

        $this->assertSame(44000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(EscrowStatus::Refunded->value, $booking->escrowTransaction()->first()->status);
        $this->assertSame(BookingStatus::CancelledByFace, $booking->fresh()->status);
        $this->assertSame(0, app(PlatformRevenueService::class)->fromBookings());
        $this->assertSame(
            sprintf(self::PRODUCER_NOTICE, "44\u{202F}000\u{00A0}F\u{00A0}CFA"),
            Notification::query()->where('user_id', $this->producerUser->id)->sole()->data['message'],
        );
        Mail::assertQueued(WalletCreditedMail::class, fn (WalletCreditedMail $mail) => $mail->amount === 44000);

        $money = $this->money();
        $this->assertSame(0, $this->closeAsGone($booking));
        $this->assertSame($money, $this->money());
    }

    /**
     * Décision du PO du 2026-12-21, comme pour une place de mission (PO 2026-12-17) : un booking repris,
     * dont la vidéo suivante est encore dans les temps à la levée de la suspension, continue. Rien ne
     * bouge à la levée. S'il rate ensuite ce délai, une nouvelle suspension ne rend pas deux fois le
     * séquestre, et la fin de la nouvelle fenêtre clôt le booking et rend la commission.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('resumedForms')]
    public function test_a_resumed_booking_with_its_next_video_still_in_time_continues_after_the_lift(string $form, int $escrow, int $commission): void
    {
        $this->freezeSecond();
        $booking = $this->suspendedBooking($form);
        $this->travel(6)->days();
        $this->resume()->assertOk();
        Deliverable::factory()->create([
            'owner_type' => $booking->getMorphClass(), 'owner_id' => $booking->id,
            'kind' => DeliverableKind::Unboxing, 'validation_status' => DeliverableValidationStatus::Validated, 'validated_at' => now(),
        ]);
        $booking->shipment()->update(['tunnel_status' => UgcTunnelStatus::AvisPending]);
        $money = $this->money();

        $this->travel(2)->days();
        $this->enforce();
        $this->artisan('ugc:process-deadlines')->assertSuccessful();

        $this->assertNotNull(UgcSuspension::query()->where('shipment_id', $booking->shipment()->first()->id)->sole()->reactivated_at);
        $this->assertSame(UgcTunnelStatus::AvisPending, $booking->shipment()->first()->tunnel_status);
        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertSame($money, $this->money());

        // Avis jamais envoyé dans ses 14 jours : nouvelle suspension, sans rendre une seconde fois le séquestre.
        $this->travel(13)->days();
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(UgcTunnelStatus::Suspended, $booking->shipment()->first()->tunnel_status);
        $this->assertSame($escrow, (int) $this->producerUser->fresh()->balance);
        // Rien n'est crédité cette fois : ni e-mail de crédit, ni « argent rendu » dans l'avis (revue du 2026-12-21).
        $this->assertSame($escrow > 0 ? 1 : 0, Mail::queued(WalletCreditedMail::class, fn (WalletCreditedMail $mail) => $mail->motif === WalletCreditMotif::UgcSuspensionRefund)->count());
        $notices = Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'ugc_video_not_delivered')->orderBy('id')->pluck('data')->pluck('message')->all();
        $this->assertCount(2, $notices);
        $this->assertStringNotContainsString('argent dû', $notices[1]);

        // Fin de la nouvelle fenêtre : booking clos, commission rendue une fois.
        $this->travel(8)->days();
        $this->enforce();
        $this->assertSame(BookingStatus::CancelledByFace, $booking->fresh()->status);
        $this->assertSame($escrow + $commission, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, app(PlatformRevenueService::class)->fromBookings());
    }

    /**
     * Revue Fable de #325 : le booking qui a continué après sa levée rate de nouveau son délai alors que
     * la Face est déjà suspendue pour un autre deal. Il n'a pas de suspension à lui : sa fenêtre est celle
     * de la suspension en cours de la Face, pas celle de son ancienne suspension levée.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('resumedForms')]
    public function test_a_continued_booking_waits_for_the_window_of_the_face_s_current_suspension(string $form, int $escrow, int $commission): void
    {
        $this->freezeSecond();
        $booking = $this->suspendedBooking($form);
        $this->travel(6)->days();
        $this->resume()->assertOk();
        Deliverable::factory()->create([
            'owner_type' => $booking->getMorphClass(), 'owner_id' => $booking->id,
            'kind' => DeliverableKind::Unboxing, 'validation_status' => DeliverableValidationStatus::Validated, 'validated_at' => now(),
        ]);
        $booking->shipment()->update(['tunnel_status' => UgcTunnelStatus::AvisPending]);
        $this->travel(2)->days();
        $this->enforce();
        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);

        // La Face est suspendue pour une prestation non assurée, puis l'Avis de ce booking dépasse ses 14 jours.
        $this->travel(10)->days();
        UgcSuspension::create([
            'face_id' => $this->face->id,
            'shipment_id' => null,
            'reason' => UgcSuspensionReason::VisitNotConfirmed,
            'appeal_status' => UgcSuspensionAppealStatus::None,
            'suspended_at' => now(),
        ]);
        $this->travel(4)->days();
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(UgcTunnelStatus::Suspended, $booking->shipment()->first()->tunnel_status);

        // Encore dans la fenêtre de la suspension en cours : rien n'est clos ni rendu.
        $this->enforce();
        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertSame($escrow, (int) $this->producerUser->fresh()->balance);

        // Fin de cette fenêtre : booking clos, commission rendue.
        $this->travel(4)->days();
        $this->enforce();
        $this->assertSame(BookingStatus::CancelledByFace, $booking->fresh()->status);
        $this->assertSame($escrow + $commission, (int) $this->producerUser->fresh()->balance);
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: int}>
     */
    public static function resumedForms(): array
    {
        return [
            'produit seul' => ['product_booking', 0, 3000],
            'payant' => ['paid_booking', 36000, 8000],
        ];
    }

    /** Reprise dans la fenêtre et vidéo envoyée à temps : le deal continue, rien n'est rendu. */
    public function test_a_deal_resumed_in_time_is_kept(): void
    {
        $this->freezeSecond();
        $booking = $this->suspendedBooking('product_booking');
        $this->travel(6)->days();
        $this->resume()->assertOk();
        $booking->shipment()->update(['tunnel_status' => UgcTunnelStatus::UnboxingInReview]);
        $money = $this->money();

        $this->travel(2)->days();
        $this->enforce();

        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertNull($booking->fresh()->commission_refunded_at);
        $this->assertSame($money, $this->money());
    }

    /** Reprise et clôture en même temps : la Face a gagné, l'envoi est relu sous verrou. */
    public function test_the_closure_reads_the_shipment_again_under_lock(): void
    {
        $this->freezeSecond();
        $booking = $this->suspendedBooking('product_booking');
        $this->travel(8)->days();
        $stale = $booking->shipment()->first();
        $booking->shipment()->update(['tunnel_status' => UgcTunnelStatus::Received]);

        $this->assertFalse(app(UgcSuspensionService::class)->closeAbandonedBooking($stale));
        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
    }

    /** Litige ouvert : l'admin décide, même s'il arrive entre la sélection et le verrou. */
    public function test_a_deal_with_an_open_dispute_is_left_to_the_admin(): void
    {
        $this->freezeSecond();
        $booking = $this->suspendedBooking('product_booking');
        $this->travel(8)->days();
        $stale = $booking->shipment()->first();
        $dispute = $this->makeDispute($booking);

        $this->assertFalse(app(UgcSuspensionService::class)->closeAbandonedBooking($stale));
        $this->enforce();
        $this->assertSame(BookingStatus::Accepted, $booking->fresh()->status);
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);

        $dispute->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        $this->enforce();
        $this->assertSame(BookingStatus::CancelledByFace, $booking->fresh()->status);
        $this->assertSame(3000, (int) $this->producerUser->fresh()->balance);
    }

    // ---------------------------------------------------------------- Aides

    /** Produit reçu, vidéo jamais envoyée : le cron suspend la Face et rend le séquestre dû. */
    private function suspendedBooking(string $form): Booking
    {
        $booking = $this->makeReceivedDeal($form, ['recu_le' => now()->subDays(30)]);
        $this->assertInstanceOf(Booking::class, $booking);
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(UgcTunnelStatus::Suspended, $booking->shipment()->first()->tunnel_status);

        return $booking->fresh();
    }

    private function resume(): TestResponse
    {
        return $this->actingAs($this->faceUser)->postJson('/api/v1/face/ugc/suspension/resume');
    }

    private function stuckProductOnlyBooking(): Booking
    {
        $booking = Booking::create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
            'status' => BookingStatus::Accepted,
            'accepted_at' => '2026-11-02 09:00:00',
            'type_contenu' => 'UGC',
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret karité',
            'valeur_produit' => 40000,
            'nombre_videos' => 2,
            'montant_remuneration' => null,
            'commission_ugc' => 2500,
            'commission_paid_at' => '2026-11-01 15:00:00',
            'fedapay_transaction_id' => '4518702',
            'tarif_base' => 0,
            'montant_total_producteur' => 2500,
            'montant_face_recoit' => 0,
        ]);

        /** @var Shipment $shipment */
        $shipment = $booking->shipment()->create([
            'transporteur' => 'Gozem',
            'numero_suivi' => 'GZ-48213',
            'tunnel_status' => UgcTunnelStatus::Suspended,
            'shipped_at' => '2026-11-03 11:00:00',
            'recu_le' => '2026-11-04 16:00:00',
            'destinataire_nom' => 'Aïcha Dossou',
            'destinataire_ville' => 'Cotonou',
            'destinataire_pays' => 'Bénin',
        ]);

        UgcSuspension::create([
            'face_id' => $this->face->id,
            'shipment_id' => $shipment->id,
            'reason' => UgcSuspensionReason::UnboxingDeadlineMissed,
            'appeal_status' => UgcSuspensionAppealStatus::None,
            'suspended_at' => '2026-11-12 17:30:00',
            'reactivated_at' => '2026-11-19 17:30:00',
        ]);

        return $booking;
    }

    private function closeAsGone(Booking $booking): int
    {
        return DB::transaction(fn (): int => app(UgcRefundService::class)->closeBookingOfGoneFace(
            Booking::query()->lockForUpdate()->findOrFail($booking->id),
            UgcRefundReason::FaceSuspendedWithoutResume,
        ));
    }

    /** Produit seul reçu : le contrat d'image a pris effet à la réception. */
    private function effectiveContract(Booking $booking): ImageContract
    {
        return $this->signedContract($booking, effectiveAt: '2026-11-04 16:00:00');
    }

    private function signedContract(Booking $booking, ?string $effectiveAt): ImageContract
    {
        return ImageContract::create([
            'booking_id' => $booking->id,
            'template_version' => 'v1',
            'finalite' => 'Campagne réseaux sociaux de la marque',
            'supports' => ['social'],
            'territoire' => 'benin',
            'duree_annees' => 1,
            'snapshot' => [],
            'producer_signed_name' => 'Nala Cosmétiques',
            'producer_signed_at' => '2026-10-31 10:00:00',
            'producer_signed_email_masked' => 'p•••••@example.com',
            'face_signed_name' => 'Aïcha Dossou',
            'face_signed_at' => '2026-11-02 09:00:00',
            'face_signed_email_masked' => 'a•••••@example.com',
            'effective_at' => $effectiveAt,
        ]);
    }

    private function enforce(): void
    {
        $this->artisan('ugc:enforce-suspensions')->assertSuccessful();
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
