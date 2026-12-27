<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\AdminRole;
use App\Enums\BookingStatus;
use App\Enums\PriceReviewStatus;
use App\Enums\ReliabilityReportStatus;
use App\Exceptions\MoneyColumnImmutableException;
use App\Mail\UgcPriceReviewMail;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\ReliabilityReport;
use App\Models\User;
use App\Services\FedapayService;
use App\Services\Ugc\PriceReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Ugc\Concerns\DispatchesFedapayWebhooks;
use Tests\TestCase;

/**
 * Vérification par l'admin d'une demande UGC sans preuve de prix (#316, contrat C9) : côté
 * Producteur et côté Face. Les routes admin sont dans Tests\Feature\Admin\AdminUgcPriceReviewTest.
 */
class UgcPriceReviewTest extends TestCase
{
    use DispatchesFedapayWebhooks;
    use RefreshDatabase;

    private User $producerUser;

    private User $faceUser;

    private Face $face;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Queue::fake();
        Mail::fake();
        $this->travelTo('2026-12-18 10:00:00');

        $producer = Producer::factory()->create(['type' => 'agency', 'agency_name' => 'Spa Lumière']);
        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $producer->id,
        ]);

        $this->face = Face::factory()->create(['is_available' => true]);
        $this->faceUser = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $this->face->id,
        ]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function productBooking(array $extra = []): array
    {
        return [
            'face_id' => $this->face->uuid,
            'type_contenu' => 'UGC',
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 20000,
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
            ...$extra,
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function prestationBooking(array $extra = []): array
    {
        return [
            'face_id' => $this->face->uuid,
            'type_contenu' => 'UGC',
            'ugc_nature' => 'prestation',
            'type_compensation' => 'product',
            'nom_produit' => 'Soin visage éclat 60 min',
            'valeur_produit' => 60000,
            'prestation_description' => 'Nettoyage, gommage, masque à l\'argile et massage du visage.',
            'prestation_location' => 'on_site',
            'prestation_address' => 'Haie Vive, Cotonou',
            'validity_starts_on' => '2026-12-22',
            'validity_ends_on' => '2027-01-20',
            ...$extra,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createBooking(array $data): TestResponse
    {
        return $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', $data, ['Accept' => 'application/json']);
    }

    // --- Création ---

    public function test_a_product_booking_without_proof_waits_for_the_admin(): void
    {
        $this->createBooking($this->productBooking())
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.price_review_status', 'pending')
            ->assertJsonPath('data.price_review_note', null);
    }

    public function test_a_prestation_booking_without_proof_waits_for_the_admin(): void
    {
        $this->createBooking($this->prestationBooking())
            ->assertCreated()
            ->assertJsonPath('data.price_review_status', 'pending');
    }

    public function test_a_booking_with_a_proof_never_waits_for_the_admin(): void
    {
        $this->createBooking($this->productBooking(['price_proof_links' => ['https://boutique.example.com/karite']]))
            ->assertCreated()
            ->assertJsonPath('data.price_review_status', null);
    }

    // --- La Face ne voit rien ---

    public function test_the_face_neither_sees_nor_hears_of_a_booking_waiting_for_the_admin(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $booking = Booking::firstOrFail();

        $this->actingAs($this->faceUser);
        $this->getJson('/api/v1/bookings')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/bookings?status=pending')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/bookings/'.$booking->uuid)->assertForbidden();
        $this->postJson('/api/v1/bookings/'.$booking->uuid.'/refuse', ['cancellation_reason' => 'Pas disponible'])->assertForbidden();
        $this->getJson('/api/v1/face/dashboard/booking-stats')->assertOk()->assertJsonPath('data.pending', 0);

        $this->assertSame(0, Notification::query()->where('user_id', $this->faceUser->id)->count());
        Mail::assertNothingQueued();
    }

    /** Le graphique mensuel de la Face ne compte que la demande partie avec une preuve (décembre 2026). */
    /** L'export de la Face ne révèle pas une demande qu'elle n'a pas reçue ; celui du Producteur la garde. */
    public function test_the_data_export_of_the_face_leaves_out_a_held_request(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $this->createBooking($this->productBooking(['price_proof_links' => ['https://boutique.example.com/karite']]))->assertCreated();
        [$held, $sent] = Booking::query()->orderBy('id')->get()->all();
        $exported = fn (User $user): array => array_column($this->actingAs($user)->getJson('/api/v1/user/data-export')->assertOk()->json('data.bookings'), 'uuid');

        $this->assertSame([$sent->uuid], $exported($this->faceUser));
        $this->assertEqualsCanonicalizing([$held->uuid, $sent->uuid], $exported($this->producerUser));
    }

    public function test_the_face_monthly_chart_leaves_out_a_booking_waiting_for_the_admin(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $this->createBooking($this->productBooking(['price_proof_links' => ['https://example.com/tarifs']]))->assertCreated();

        $month = collect($this->actingAs($this->faceUser)->getJson('/api/v1/face/dashboard/booking-chart-stats')->assertOk()->json('data.bookings_by_month'))
            ->firstWhere('month', '2026-12');
        $this->assertSame(1, $month['pending']);
    }

    public function test_the_face_sees_a_booking_sent_with_a_proof_as_before(): void
    {
        $this->createBooking($this->productBooking(['price_proof_links' => ['https://boutique.example.com/karite']]))->assertCreated();
        $booking = Booking::firstOrFail();

        $this->actingAs($this->faceUser);
        $this->getJson('/api/v1/bookings')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/bookings/'.$booking->uuid)->assertOk();
        $this->assertSame(1, Notification::query()->where('user_id', $this->faceUser->id)->where('type', 'booking_received')->count());
    }

    public function test_the_face_does_not_hear_of_a_held_booking_cancelled_by_the_producer(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $booking = Booking::firstOrFail();

        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/bookings/'.$booking->uuid.'/cancel', ['cancellation_reason' => 'other', 'custom_cancellation_reason' => 'Je n\'ai plus besoin de cette demande.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled_by_producer');

        $this->assertSame(0, Notification::query()->where('user_id', $this->faceUser->id)->count());
        Mail::assertNothingQueued();
    }

    // --- Paiement ---

    public function test_the_commission_cannot_be_paid_before_the_admin_approves(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $booking = Booking::firstOrFail();

        $this->mock(FedapayService::class, fn ($mock) => $mock->shouldNotReceive('initiatePaymentForUgcBooking'));

        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/bookings/'.$booking->uuid.'/pay-commission')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRICE_REVIEW_PENDING');

        $this->assertNull($booking->fresh()->fedapay_transaction_id);
    }

    public function test_a_payment_landing_on_a_held_booking_opens_nothing_and_never_throws(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $booking = Booking::firstOrFail();
        $booking->forceFill(['fedapay_transaction_id' => 4242])->saveQuietly();

        $this->dispatchWebhook('transaction.approved', 4242, 'ref-held');

        $fresh = $booking->fresh();
        $this->assertSame(BookingStatus::Pending, $fresh->status);
        $this->assertNull($fresh->commission_paid_at);
        $this->assertSame(PriceReviewStatus::Pending, $fresh->price_review_status);
        $this->assertSame(0, Notification::query()->where('user_id', $this->faceUser->id)->count());
    }

    public function test_once_approved_the_booking_reaches_the_face_and_the_producer_pays_from_the_approval(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $booking = Booking::firstOrFail();

        // Validée 2 jours après la création : sans la vérification, la demande aurait expiré à 48 h.
        $this->travelTo('2026-12-20 10:00:00');
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/approve', ['version' => PriceReviewService::versionOf($booking->fresh())])
            ->assertOk()
            ->assertJsonPath('data.price_review_status', 'approved');

        $this->assertSame(1, Notification::query()->where('user_id', $this->faceUser->id)->where('type', 'booking_received')->count());
        $this->assertSame(1, Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'ugc_price_review_approved')->count());
        Mail::assertQueued(UgcPriceReviewMail::class, fn (UgcPriceReviewMail $mail) => $mail->hasTo($this->producerUser->email)
            && $mail->subjectText === 'Votre demande UGC est validée');
        $this->actingAs($this->faceUser)->getJson('/api/v1/bookings/'.$booking->uuid)->assertOk();

        // Échéance de paiement : validation + 48 h.
        $this->actingAs($this->producerUser)
            ->getJson('/api/v1/bookings/'.$booking->uuid)
            ->assertJsonPath('data.ugc_commission_payment_deadline', '2026-12-22T10:00:00+00:00');

        $this->travelTo('2026-12-22 09:59:00');
        $this->artisan('bookings:expire-unpaid-ugc')->assertSuccessful();
        $this->assertSame(BookingStatus::Pending, $booking->fresh()->status);

        $this->mock(FedapayService::class, fn ($mock) => $mock->shouldReceive('initiatePaymentForUgcBooking')
            ->once()
            ->andReturn(['fedapay_transaction_id' => 777, 'checkout_url' => 'https://fedapay.test/ok']));
        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/bookings/'.$booking->uuid.'/pay-commission')
            ->assertOk()
            ->assertJsonPath('checkout_url', 'https://fedapay.test/ok');

        $this->dispatchWebhook('transaction.approved', 777, 'ref-ok');
        $paid = $booking->fresh();
        $this->assertSame(BookingStatus::CommissionPaid, $paid->status);
        $this->assertSame('2026-12-22 09:59:00', $paid->commission_paid_at?->format('Y-m-d H:i:s'));

        // Fenêtre d'acceptation complète : 7 jours à partir du paiement, donc après la validation.
        $this->travelTo('2026-12-29 09:58:00');
        $this->artisan('ugc:expire-unaccepted-deals')->assertSuccessful();
        $this->assertSame(BookingStatus::CommissionPaid, $booking->fresh()->status);
    }

    public function test_an_approved_booking_left_unpaid_expires_48_hours_after_the_approval(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $booking = Booking::firstOrFail();

        $this->travelTo('2026-12-19 10:00:00');
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/approve', ['version' => PriceReviewService::versionOf($booking->fresh())])
            ->assertOk();

        $this->travelTo('2026-12-21 10:00:00');
        $this->artisan('bookings:expire-unpaid-ugc')->assertSuccessful();
        $this->assertSame(BookingStatus::Expired, $booking->fresh()->status);
    }

    /** Le délai de 48 h de la commission ne court pas ; son expiration propre : UgcHeldRequestExpiryTest. */
    public function test_a_held_or_refused_request_never_expires_for_its_unpaid_commission(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $this->createBooking($this->prestationBooking())->assertCreated();
        [$pending, $refused] = Booking::query()->orderBy('id')->get()->all();

        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$refused->uuid.'/refuse', ['version' => PriceReviewService::versionOf($refused->fresh()), 'note' => 'La valeur ne correspond pas aux tarifs publiés.'])
            ->assertOk();

        $this->travelTo('2027-01-30 10:00:00');
        $this->artisan('bookings:expire-unpaid-ugc')->assertSuccessful();

        $this->assertSame(BookingStatus::Pending, $pending->fresh()->status);
        $this->assertSame(BookingStatus::Pending, $refused->fresh()->status);
    }

    public function test_the_to_process_filter_follows_the_review(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $this->createBooking($this->prestationBooking())->assertCreated();
        [$approved, $refused] = Booking::query()->orderBy('id')->get()->all();
        $toProcess = fn () => collect($this->actingAs($this->producerUser)
            ->getJson('/api/v1/bookings?status=to_process')
            ->assertOk()
            ->json('data'))->pluck('id')->all();

        // En attente de l'admin : rien à faire pour le Producteur.
        $this->assertSame([], $toProcess());

        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$refused->uuid.'/refuse', ['version' => PriceReviewService::versionOf($refused->fresh()), 'note' => 'La valeur ne correspond pas aux tarifs publiés.'])
            ->assertOk();
        $this->assertSame([$refused->uuid], $toProcess());

        // Validée 2 jours après la création : la commission reste à régler jusqu'à validation + 48 h.
        $this->travelTo('2026-12-20 10:00:00');
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$approved->uuid.'/approve', ['version' => PriceReviewService::versionOf($approved->fresh())])
            ->assertOk();
        $this->travelTo('2026-12-22 09:59:00');
        $this->assertEqualsCanonicalizing([$approved->uuid, $refused->uuid], $toProcess());

        $this->travelTo('2026-12-22 10:01:00');
        $this->assertSame([$refused->uuid], $toProcess());
    }

    // --- Refus, correction et renvoi ---

    public function test_a_refused_request_tells_the_producer_why_and_stays_hidden_from_the_face(): void
    {
        $this->createBooking($this->prestationBooking())->assertCreated();
        $booking = Booking::firstOrFail();

        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/refuse', ['version' => PriceReviewService::versionOf($booking->fresh()),
                'note' => 'La valeur déclarée de 60 000 F CFA ne correspond pas aux tarifs publiés (25 000 F CFA).',
            ])
            ->assertOk()
            ->assertJsonPath('data.price_review_status', 'refused');

        $this->actingAs($this->producerUser)
            ->getJson('/api/v1/bookings/'.$booking->uuid)
            ->assertOk()
            ->assertJsonPath('data.price_review_status', 'refused')
            ->assertJsonPath('data.price_review_note', 'La valeur déclarée de 60 000 F CFA ne correspond pas aux tarifs publiés (25 000 F CFA).');

        $notification = Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'ugc_price_review_refused')->sole();
        $this->assertSame(
            "Un administrateur a refusé votre demande «\u{00A0}Soin visage éclat 60 min\u{00A0}». Corrigez la valeur ou ajoutez une preuve de prix, puis renvoyez la demande sous 14\u{00A0}jours, et au plus tard le 20/01/2027, fin de sa période de validité. Passé ce délai, elle expire.\nMotif\u{00A0}: La valeur déclarée de 60 000 F CFA ne correspond pas aux tarifs publiés (25 000 F CFA).",
            $notification->data['message'],
        );
        Mail::assertQueued(UgcPriceReviewMail::class, fn (UgcPriceReviewMail $mail) => $mail->hasTo($this->producerUser->email)
            && $mail->reason === 'La valeur déclarée de 60 000 F CFA ne correspond pas aux tarifs publiés (25 000 F CFA).');

        $this->actingAs($this->faceUser)->getJson('/api/v1/bookings/'.$booking->uuid)->assertForbidden();
        $this->assertSame(0, Notification::query()->where('user_id', $this->faceUser->id)->count());

        $this->mock(FedapayService::class, fn ($mock) => $mock->shouldNotReceive('initiatePaymentForUgcBooking'));
        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/bookings/'.$booking->uuid.'/pay-commission')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRICE_REVIEW_PENDING');
    }

    public function test_a_refused_request_resent_with_a_proof_leaves_at_once_with_its_new_commission(): void
    {
        $this->createBooking($this->prestationBooking())->assertCreated();
        $booking = Booking::firstOrFail();
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/refuse', ['version' => PriceReviewService::versionOf($booking->fresh()), 'note' => 'Valeur trop élevée pour ce soin.'])
            ->assertOk();

        // Renvoi 5 jours après la création : le délai de paiement repart du renvoi.
        $this->travelTo('2026-12-23 10:00:00');
        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings/'.$booking->uuid.'/price-review/resubmit', [
                'valeur_produit' => 25000,
                'description' => 'Soin visage de 60 minutes, produits bio.',
                'price_proof_links' => ['https://spa-lumiere.example.com/tarifs'],
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.price_review_status', null)
            ->assertJsonPath('data.price_review_note', null)
            ->assertJsonPath('data.ugc_commission_payment_deadline', '2026-12-25T10:00:00+00:00');

        $fresh = $booking->fresh();
        $this->assertSame(25000, $fresh->valeur_produit);
        // max(2 500, 5 % de 25 000 = 1 250) = 2 500 F CFA.
        $this->assertSame(2500, $fresh->commission_ugc);
        $this->assertSame(2500, $fresh->montant_total_producteur);
        $this->assertSame('Soin visage de 60 minutes, produits bio.', $fresh->prestation_description);

        $this->assertSame(1, Notification::query()->where('user_id', $this->faceUser->id)->where('type', 'booking_received')->count());
        $this->actingAs($this->faceUser)->getJson('/api/v1/bookings/'.$booking->uuid)->assertOk();
    }

    public function test_a_refused_request_resent_without_proof_waits_for_the_admin_again(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $booking = Booking::firstOrFail();
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/refuse', ['version' => PriceReviewService::versionOf($booking->fresh()), 'note' => 'Valeur sous-déclarée.'])
            ->assertOk();

        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings/'.$booking->uuid.'/price-review/resubmit', ['valeur_produit' => 80000], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.price_review_status', 'pending')
            ->assertJsonPath('data.price_review_note', null);

        $fresh = $booking->fresh();
        // max(2 500, 5 % de 80 000 = 4 000) = 4 000 F CFA.
        $this->assertSame(4000, $fresh->commission_ugc);
        $this->assertSame(4000, $fresh->montant_total_producteur);
        $this->assertNull($fresh->price_reviewed_at);
        $this->assertNull($fresh->price_reviewed_by);
        $this->assertSame(0, Notification::query()->where('user_id', $this->faceUser->id)->count());
        $this->actingAs($this->faceUser)->getJson('/api/v1/bookings')->assertJsonCount(0, 'data');
    }

    public function test_a_proof_added_while_waiting_sends_the_request_at_once(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $booking = Booking::firstOrFail();

        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings/'.$booking->uuid.'/price-review/resubmit', [
                'price_proof_links' => ['https://boutique.example.com/karite'],
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.price_review_status', null)
            ->assertJsonCount(1, 'data.price_proofs');

        // Valeur inchangée : la commission aussi.
        $this->assertSame(2500, $booking->fresh()->commission_ugc);
        $this->actingAs($this->faceUser)->getJson('/api/v1/bookings')->assertJsonCount(1, 'data');
    }

    /** La fiche remplace son booking par la réponse : elle doit porter tout ce que la fiche affiche, la Face comprise. */
    public function test_every_price_review_answer_carries_the_same_booking_as_its_page(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $booking = Booking::firstOrFail();
        $page = $this->actingAs($this->producerUser)->getJson('/api/v1/bookings/'.$booking->uuid)->assertOk()->json('data');
        $this->assertSame($this->face->prenom, $page['face']['userable']['prenom']);

        $resent = $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings/'.$booking->uuid.'/price-review/resubmit', ['valeur_produit' => 30000], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.price_review_status', 'pending')
            ->json('data');
        $withProof = $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings/'.$booking->uuid.'/price-review/resubmit', ['price_proof_links' => ['https://boutique.example.com/karite']], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonCount(1, 'data.price_proofs')
            ->json('data');
        $cancelled = $this->actingAs($this->producerUser)
            ->postJson('/api/v1/bookings/'.$booking->uuid.'/cancel', ['cancellation_reason' => 'other', 'custom_cancellation_reason' => 'Produit retiré de la vente.'])
            ->assertOk()
            ->json('data');

        foreach ([$resent, $withProof, $cancelled] as $answer) {
            $this->assertSame([], array_values(array_diff(array_keys($page), array_keys($answer))));
            $this->assertSame($page['face'], $answer['face']);
            $this->assertSame($page['producer'], $answer['producer']);
            $this->assertCount(1, $answer['product_photos']);
        }
    }

    public function test_a_hybrid_commission_does_not_move_with_the_declared_value(): void
    {
        $this->createBooking($this->productBooking([
            'type_compensation' => 'hybrid',
            'nombre_videos' => 2,
            'montant_remuneration' => 15000,
        ]))->assertCreated();
        $booking = Booking::firstOrFail();
        $before = [$booking->commission_ugc, $booking->montant_total_producteur];

        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings/'.$booking->uuid.'/price-review/resubmit', ['valeur_produit' => 90000], ['Accept' => 'application/json'])
            ->assertOk();

        $fresh = $booking->fresh();
        $this->assertSame(90000, $fresh->valeur_produit);
        $this->assertSame($before, [$fresh->commission_ugc, $fresh->montant_total_producteur]);
    }

    public function test_only_a_waiting_or_refused_request_of_the_producer_can_be_resent(): void
    {
        $this->createBooking($this->productBooking(['price_proof_links' => ['https://boutique.example.com/karite']]))->assertCreated();
        $withProof = Booking::firstOrFail();

        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings/'.$withProof->uuid.'/price-review/resubmit', ['valeur_produit' => 90000], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRICE_REVIEW_NOT_CORRECTABLE');
        $this->assertSame(20000, $withProof->fresh()->valeur_produit);

        $this->createBooking($this->productBooking())->assertCreated();
        $held = Booking::query()->latest('id')->firstOrFail();
        $this->actingAs($this->faceUser)
            ->post('/api/v1/bookings/'.$held->uuid.'/price-review/resubmit', ['valeur_produit' => 1], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    public function test_a_blocked_producer_cannot_resend_a_refused_request(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $booking = Booking::firstOrFail();
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/refuse', ['version' => PriceReviewService::versionOf($booking->fresh()), 'note' => 'Valeur sous-déclarée.'])
            ->assertOk();
        // #318 : deux écarts prouvés en 12 mois bloquent tout nouvel UGC, renvoi compris.
        foreach (['2026-03-01 10:00:00', '2026-12-01 10:00:00'] as $decidedAt) {
            (new ReliabilityReport)->forceFill([
                'uuid' => (string) Str::uuid(),
                'owner_type' => Booking::class,
                'owner_id' => $booking->id,
                'producer_user_id' => $this->producerUser->id,
                'status' => ReliabilityReportStatus::Proven,
                'decided_at' => $decidedAt,
            ])->save();
        }

        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings/'.$booking->uuid.'/price-review/resubmit', [
                'valeur_produit' => 90000,
                'price_proof_links' => ['https://boutique.example.com/karite'],
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'UGC_CREATION_BLOCKED')
            ->assertJsonPath('errors.ugc.0', "Vous ne pouvez plus proposer d'UGC\u{00A0}: 2\u{00A0}écarts de valeur ont été prouvés en 12\u{00A0}mois. Vous pourrez de nouveau en proposer le 1er mars 2027. Vos deals en cours continuent normalement.");

        $fresh = $booking->fresh();
        $this->assertSame(PriceReviewStatus::Refused, $fresh->price_review_status);
        $this->assertSame(20000, $fresh->valeur_produit);
        $this->assertSame(0, $fresh->priceProofs()->count());
        $this->actingAs($this->faceUser)->getJson('/api/v1/bookings')->assertJsonCount(0, 'data');
    }

    public function test_an_approved_or_paid_booking_keeps_its_amounts(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $booking = Booking::firstOrFail();
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/approve', ['version' => PriceReviewService::versionOf($booking->fresh())])
            ->assertOk();

        $this->expectException(MoneyColumnImmutableException::class);
        $booking->fresh()->update(['valeur_produit' => 90000]);
    }

    /** Une demande retenue n'ouvre ses montants qu'au renvoi : aucune autre écriture ne les change. */
    public function test_a_held_request_never_rewrites_what_the_face_receives(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $booking = Booking::firstOrFail();
        $this->assertSame(PriceReviewStatus::Pending, $booking->price_review_status);

        $this->expectException(MoneyColumnImmutableException::class);
        $booking->update(['montant_face_recoit' => 5000]);
    }

    public function test_a_held_request_keeps_its_commission_outside_the_resubmission(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $booking = Booking::firstOrFail();

        try {
            $booking->update(['valeur_produit' => 90000, 'commission_ugc' => 4500, 'montant_total_producteur' => 4500]);
            $this->fail('Les montants d\'une demande retenue ont été réécrits hors du renvoi.');
        } catch (MoneyColumnImmutableException) {
        }

        $fresh = $booking->fresh();
        $this->assertSame(20000, $fresh->valeur_produit);
        // max(2 500, 5 % de 20 000 = 1 000) = 2 500 F CFA.
        $this->assertSame(2500, $fresh->commission_ugc);
        $this->assertSame(2500, $fresh->montant_total_producteur);
        $this->assertSame(0, $fresh->montant_face_recoit);
    }

    /**
     * Le Producteur renvoie sa demande sans preuve entre l'affichage et la décision : la valeur change, la
     * demande reste à vérifier. L'admin décide sur ce qu'il a lu (20 000 F CFA) : rien n'est décidé.
     */
    public function test_a_decision_on_a_value_that_changed_since_it_was_shown_is_refused(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $booking = Booking::firstOrFail();
        $shown = $this->actingAs($this->admin())->getJson('/api/v1/admin/ugc/price-reviews')->assertOk()->json('data.0.version');
        $this->assertIsString($shown);

        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings/'.$booking->uuid.'/price-review/resubmit', ['valeur_produit' => 30000], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.price_review_status', 'pending');

        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/approve', ['version' => $shown])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'PRICE_REVIEW_STALE')
            ->assertJsonPath('error.message', "La demande a changé\u{00A0}: relisez-la avant de décider.");
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/refuse', ['version' => $shown, 'note' => 'Valeur trop élevée.'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'PRICE_REVIEW_STALE');

        $fresh = $booking->fresh();
        $this->assertSame(PriceReviewStatus::Pending, $fresh->price_review_status);
        $this->assertNull($fresh->price_reviewed_by);
        $this->assertSame(0, Notification::query()->where('user_id', $this->faceUser->id)->count());

        // Sur la valeur relue, la décision passe.
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/approve', ['version' => $this->shownVersion()])
            ->assertOk();
    }

    /** Constat 7 : la valeur est la même, seule la description a changé depuis l'affichage. */
    public function test_a_decision_on_a_description_that_changed_since_it_was_shown_is_refused(): void
    {
        $this->createBooking($this->prestationBooking())->assertCreated();
        $booking = Booking::firstOrFail();
        $shown = $this->shownVersion();

        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings/'.$booking->uuid.'/price-review/resubmit', ['description' => 'Massage du dos, 20 minutes.'], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.valeur_produit', 60000);

        foreach (['approve' => [], 'refuse' => ['note' => 'Valeur trop élevée.']] as $action => $extra) {
            $this->actingAs($this->admin())
                ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/'.$action, ['version' => $shown, ...$extra])
                ->assertStatus(409)
                ->assertJsonPath('error.code', 'PRICE_REVIEW_STALE');
        }
        $this->assertSame(PriceReviewStatus::Pending, $booking->fresh()->price_review_status);

        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/approve', ['version' => $this->shownVersion()])
            ->assertOk();
    }

    /** La version suit ce que l'admin lit (nom, lieu, adresse, période) et rien d'autre. */
    public function test_the_version_follows_what_the_admin_reads_and_nothing_else(): void
    {
        $this->createBooking($this->prestationBooking())->assertCreated();
        $booking = Booking::firstOrFail();
        $shown = $this->shownVersion();

        $this->travelTo('2026-12-18 12:00:00');
        $booking->touch();
        $this->assertSame($shown, $this->shownVersion());

        foreach ([
            'nom_produit' => 'Soin du corps',
            'prestation_location' => 'at_face_home',
            'prestation_address' => 'Akpakpa, Cotonou',
            'validity_starts_on' => '2026-12-23',
            'validity_ends_on' => '2027-01-21',
        ] as $column => $value) {
            $before = $this->shownVersion();
            $booking->fresh()->update([$column => $value]);
            $this->assertNotSame($before, $this->shownVersion(), $column);
        }
    }

    // --- Renvoi avec une description vidée (constat 17) ---

    public function test_a_resubmission_with_an_emptied_description_is_refused_as_at_the_creation(): void
    {
        $this->createBooking($this->prestationBooking())->assertCreated();
        $booking = Booking::firstOrFail();

        foreach (['', '   '] as $empty) {
            $this->actingAs($this->producerUser)
                ->post('/api/v1/bookings/'.$booking->uuid.'/price-review/resubmit', ['valeur_produit' => 25000, 'description' => $empty], ['Accept' => 'application/json'])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['description' => 'La description de la prestation est obligatoire.']);
        }
        $this->assertSame(60000, $booking->fresh()->valeur_produit);

        // Clé absente : la description reste.
        $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings/'.$booking->uuid.'/price-review/resubmit', ['valeur_produit' => 25000], ['Accept' => 'application/json'])
            ->assertOk();
        $this->assertSame('Nettoyage, gommage, masque à l\'argile et massage du visage.', $booking->fresh()->prestation_description);
    }

    public function test_a_decision_without_the_version_shown_is_refused(): void
    {
        $this->createBooking($this->productBooking())->assertCreated();
        $booking = Booking::firstOrFail();

        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/approve')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['version']);
        $this->assertSame(PriceReviewStatus::Pending, $booking->fresh()->price_review_status);
    }

    // --- Anciens deals ---

    public function test_a_deal_from_before_the_rule_is_never_held(): void
    {
        $booking = Booking::factory()->create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
            'status' => BookingStatus::Pending,
            'type_contenu' => 'UGC',
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 20000,
            'commission_ugc' => 2500,
            'montant_total_producteur' => 2500,
            'montant_face_recoit' => 0,
            'tarif_base' => 0,
            'price_proof_required' => false,
        ]);

        $this->actingAs($this->faceUser)->getJson('/api/v1/bookings/'.$booking->uuid)->assertOk()->assertJsonPath('data.price_review_status', null);

        $this->mock(FedapayService::class, fn ($mock) => $mock->shouldReceive('initiatePaymentForUgcBooking')
            ->once()
            ->andReturn(['fedapay_transaction_id' => 31, 'checkout_url' => 'https://fedapay.test/old']));
        $this->actingAs($this->producerUser)->postJson('/api/v1/bookings/'.$booking->uuid.'/pay-commission')->assertOk();

        $this->actingAs($this->admin())->getJson('/api/v1/admin/ugc/price-reviews')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/bookings/'.$booking->uuid.'/approve', ['version' => PriceReviewService::versionOf($booking->fresh())])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRICE_REVIEW_ALREADY_DECIDED');
    }

    /** Version de la seule demande à vérifier, telle que la liste de l'admin la donne. */
    private function shownVersion(): string
    {
        return $this->actingAs($this->admin())->getJson('/api/v1/admin/ugc/price-reviews')->assertOk()->json('data.0.version');
    }

    private function admin(): Admin
    {
        return Admin::factory()->create(['role' => AdminRole::Admin]);
    }
}
