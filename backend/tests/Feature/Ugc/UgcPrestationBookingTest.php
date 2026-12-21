<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Mail\UgcCommissionPaidMail;
use App\Mail\UgcDealAcceptedMail;
use App\Models\Booking;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Ugc\Concerns\DispatchesFedapayWebhooks;
use Tests\TestCase;

/**
 * Booking UGC prestation (#319) : le Producteur offre une prestation sur place ou à domicile au lieu
 * d'un produit expédié. Même commission qu'un produit de même valeur, période de validité de 7 à
 * 60 jours, et après le paiement puis l'acceptation le deal attend le passage de la Face, sans
 * aucune expédition possible.
 *
 * Temps figé au mardi 22 décembre 2026, 10:00 UTC (11:00 au Bénin) : « aujourd'hui » = 2026-12-22.
 */
class UgcPrestationBookingTest extends TestCase
{
    use DispatchesFedapayWebhooks;
    use RefreshDatabase;

    private User $producerUser;

    private User $faceUser;

    private Face $face;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-22 10:00:00');
        Storage::fake('local');
        Queue::fake();

        $producer = Producer::factory()->create();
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
    private function prestationData(array $extra = []): array
    {
        return [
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
            'validity_ends_on' => '2027-01-20',
            ...$extra,
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function productData(array $extra = []): array
    {
        return [
            'face_id' => $this->face->uuid,
            'type_contenu' => 'UGC',
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 60000,
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
            ...$extra,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function create(array $data): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', $data, ['Accept' => 'application/json']);
    }

    // ===================================================================
    // Création : nature, champs, commission
    // ===================================================================

    public function test_producer_creates_a_prestation_only_booking_with_the_commission_of_a_product_of_same_value(): void
    {
        $this->create($this->prestationData())
            ->assertCreated()
            ->assertJsonPath('data.ugc_nature', 'prestation')
            ->assertJsonPath('data.nom_produit', 'Soin visage éclat 60 min')
            ->assertJsonPath('data.prestation_description', 'Nettoyage, gommage, masque à l\'argile et massage du visage.')
            ->assertJsonPath('data.prestation_location', 'on_site')
            ->assertJsonPath('data.prestation_address', 'Rue 12.104, Haie Vive, Cotonou')
            ->assertJsonPath('data.validity_starts_on', '2026-12-22')
            ->assertJsonPath('data.validity_ends_on', '2027-01-20')
            // 5 % de 60 000 F = 3 000 F (au-dessus du plancher de 2 500 F).
            ->assertJsonPath('data.commission_ugc', 3000)
            ->assertJsonPath('data.montant_total_producteur', 3000)
            ->assertJsonPath('data.montant_face_recoit', 0)
            ->assertJsonPath('data.nombre_videos', 2)
            ->assertJsonPath('data.status', BookingStatus::Pending->value)
            ->assertJsonPath('data.price_proof_required', true);

        $this->create($this->productData())
            ->assertCreated()
            ->assertJsonPath('data.ugc_nature', 'product')
            ->assertJsonPath('data.commission_ugc', 3000);
    }

    public function test_a_low_value_prestation_pays_the_floor_commission_like_a_product(): void
    {
        // 5 % de 30 000 F = 1 500 F, sous le plancher : 2 500 F.
        $this->create($this->prestationData(['valeur_produit' => 30000]))
            ->assertCreated()
            ->assertJsonPath('data.commission_ugc', 2500)
            ->assertJsonPath('data.montant_total_producteur', 2500);

        $this->create($this->productData(['valeur_produit' => 30000]))
            ->assertCreated()
            ->assertJsonPath('data.commission_ugc', 2500);
    }

    public function test_producer_creates_a_paid_prestation_booking_priced_like_a_paid_product(): void
    {
        // Face Pro : 40 000 F de tarif. Producteur +10 % = 44 000 F ; Face −10 % = 36 000 F ;
        // WeAct garde 4 000 + 4 000 = 8 000 F.
        $paid = ['type_compensation' => 'hybrid', 'montant_remuneration' => 40000, 'nombre_videos' => 2];

        $this->create($this->prestationData($paid))
            ->assertCreated()
            ->assertJsonPath('data.ugc_nature', 'prestation')
            ->assertJsonPath('data.type_compensation', 'hybrid')
            ->assertJsonPath('data.commission_ugc', 8000)
            ->assertJsonPath('data.montant_total_producteur', 44000)
            ->assertJsonPath('data.montant_face_recoit', 36000);

        $this->create($this->productData($paid))
            ->assertCreated()
            ->assertJsonPath('data.commission_ugc', 8000)
            ->assertJsonPath('data.montant_total_producteur', 44000);
    }

    public function test_a_prestation_needs_no_product_photo_and_never_stores_one(): void
    {
        $this->create($this->prestationData([
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
        ]))->assertCreated();

        $this->assertCount(0, Booking::firstOrFail()->productPhotos);
    }

    public function test_a_prestation_takes_a_price_proof_like_a_product(): void
    {
        $this->create($this->prestationData([
            'price_proof_links' => ['https://spa-lumiere.example.com/carte'],
        ]))
            ->assertCreated()
            ->assertJsonCount(1, 'data.price_proofs')
            ->assertJsonPath('data.price_proofs.0.kind', 'link');
    }

    public function test_a_product_booking_sent_without_nature_stays_a_product_without_prestation_fields(): void
    {
        $this->create($this->productData([
            'prestation_description' => 'ignoré',
            'prestation_location' => 'on_site',
            'prestation_address' => 'ignorée',
            'validity_starts_on' => '2026-12-22',
            'validity_ends_on' => '2027-01-20',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.ugc_nature', 'product')
            ->assertJsonPath('data.prestation_description', null)
            ->assertJsonPath('data.prestation_location', null)
            ->assertJsonPath('data.prestation_address', null)
            ->assertJsonPath('data.validity_starts_on', null)
            ->assertJsonPath('data.validity_ends_on', null);
    }

    public function test_a_product_booking_still_requires_a_product_photo(): void
    {
        $this->create($this->productData(['product_photos' => null]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_photos']);
    }

    // ===================================================================
    // Validation des champs de la prestation
    // ===================================================================

    public function test_prestation_fields_are_required(): void
    {
        $this->create($this->prestationData([
            'nom_produit' => '',
            'prestation_description' => '',
            'prestation_location' => '',
            'prestation_address' => '',
            'validity_starts_on' => '',
            'validity_ends_on' => '',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'nom_produit' => 'Le nom de la prestation est obligatoire.',
                'prestation_description' => 'La description de la prestation est obligatoire.',
                'prestation_location' => 'Indiquez où se passe la prestation.',
                'prestation_address' => 'L\'adresse de la prestation est obligatoire.',
                'validity_starts_on' => 'La date de début de la période de validité est obligatoire.',
                'validity_ends_on' => 'La date de fin de la période de validité est obligatoire.',
            ]);

        $this->assertSame(0, Booking::count());
    }

    public function test_description_is_capped_at_1000_characters_and_location_is_on_site_or_at_face_home(): void
    {
        $this->create($this->prestationData([
            'prestation_description' => str_repeat('a', 1001),
            'prestation_location' => 'remote',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['prestation_description', 'prestation_location']);

        $this->create($this->prestationData([
            'prestation_description' => str_repeat('a', 1000),
            'prestation_location' => 'at_face_home',
            'prestation_address' => 'Cotonou, Fidjrossè',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.prestation_location', 'at_face_home');
    }

    public function test_an_unknown_nature_is_refused(): void
    {
        $this->create($this->prestationData(['ugc_nature' => 'service']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ugc_nature']);
    }

    public function test_a_validity_period_of_6_days_is_refused(): void
    {
        // Du 22 au 27 décembre inclus = 6 jours.
        $this->create($this->prestationData(['validity_ends_on' => '2026-12-27']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'validity_ends_on' => "Choisissez une période d’au moins 7\u{00A0}jours\u{00A0}: le 28/12/2026 au plus tôt.",
            ]);
    }

    public function test_a_validity_period_of_7_days_is_accepted(): void
    {
        // Du 22 au 28 décembre inclus = 7 jours.
        $this->create($this->prestationData(['validity_ends_on' => '2026-12-28']))->assertCreated();
    }

    public function test_a_validity_period_of_60_days_is_accepted(): void
    {
        // Du 22 décembre au 19 février inclus = 10 + 31 + 19 = 60 jours.
        $this->create($this->prestationData(['validity_ends_on' => '2027-02-19']))->assertCreated();
    }

    public function test_a_validity_period_of_61_days_is_refused(): void
    {
        $this->create($this->prestationData(['validity_ends_on' => '2027-02-20']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'validity_ends_on' => "Choisissez une période de 60\u{00A0}jours au plus\u{00A0}: le 19/02/2027 au plus tard.",
            ]);
    }

    public function test_a_validity_period_starting_in_the_past_is_refused(): void
    {
        $this->create($this->prestationData([
            'validity_starts_on' => '2026-12-21',
            'validity_ends_on' => '2027-01-20',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'validity_starts_on' => 'La période de validité ne peut pas commencer avant aujourd’hui.',
            ]);
    }

    public function test_today_is_read_in_the_business_timezone(): void
    {
        // 23:30 UTC le 21 = 00:30 le 22 au Bénin : le 22 est déjà « aujourd'hui ».
        Carbon::setTestNow('2026-12-21 23:30:00');

        $this->create($this->prestationData())->assertCreated();
    }

    public function test_an_end_before_the_start_is_refused(): void
    {
        $this->create($this->prestationData([
            'validity_starts_on' => '2027-01-20',
            'validity_ends_on' => '2026-12-30',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['validity_ends_on']);
    }

    // ===================================================================
    // Règles reprises du produit : accès, préférence, chat
    // ===================================================================

    public function test_a_prestation_only_booking_is_refused_for_a_face_wanting_paid_ugc_only(): void
    {
        $this->face->update(['ugc_paid_only' => true]);

        $this->create($this->prestationData())
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'type_compensation' => "Cette Face accepte uniquement les UGC payants\u{00A0}: choisissez «\u{00A0}UGC payant\u{00A0}».",
            ]);

        $this->create($this->prestationData([
            'type_compensation' => 'hybrid',
            'montant_remuneration' => 5000,
            'nombre_videos' => 2,
        ]))->assertCreated();
    }

    public function test_a_face_below_starter_cannot_receive_a_prestation(): void
    {
        FaceSubscription::query()->where('face_id', $this->face->id)->delete();

        $this->create($this->prestationData())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['type_contenu']);
    }

    public function test_the_chat_stays_closed_before_the_commission_is_paid(): void
    {
        $booking = $this->createdPrestation();

        $this->actingAs($this->producerUser)
            ->getJson("/api/v1/bookings/{$booking->uuid}/messages")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'CHAT_LOCKED');
    }

    // ===================================================================
    // Paiement de la commission, puis acceptation : en attente de passage
    // ===================================================================

    private function createdPrestation(array $extra = []): Booking
    {
        // Avec une preuve de prix : la commission se paie sans attendre l'admin (#316).
        $uuid = $this->create($this->prestationData(['price_proof_links' => ['https://spa-lumiere.example.com/carte'], ...$extra]))->assertCreated()->json('data.id');

        return Booking::where('uuid', $uuid)->firstOrFail();
    }

    private function payCommission(Booking $booking, int $transactionId = 950): void
    {
        $booking->update(['fedapay_transaction_id' => $transactionId]);
        $this->dispatchWebhook('transaction.approved', $transactionId, "ref_{$transactionId}");
    }

    private function acceptedPrestation(array $extra = []): Booking
    {
        $booking = $this->createdPrestation($extra);
        $this->payCommission($booking);

        $this->actingAs($this->faceUser)
            ->postJson("/api/v1/bookings/{$booking->uuid}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Accepted->value);

        return $booking->refresh();
    }

    public function test_the_face_sees_every_detail_of_the_prestation_before_accepting(): void
    {
        $booking = $this->createdPrestation([
            'price_proof_links' => ['https://spa-lumiere.example.com/carte'],
        ]);
        $this->payCommission($booking);

        $this->actingAs($this->faceUser)
            ->getJson("/api/v1/bookings/{$booking->uuid}")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::CommissionPaid->value)
            ->assertJsonPath('data.can_accept', true)
            ->assertJsonPath('data.ugc_nature', 'prestation')
            ->assertJsonPath('data.nom_produit', 'Soin visage éclat 60 min')
            ->assertJsonPath('data.prestation_description', 'Nettoyage, gommage, masque à l\'argile et massage du visage.')
            ->assertJsonPath('data.prestation_location', 'on_site')
            ->assertJsonPath('data.prestation_location_label', 'Sur place')
            ->assertJsonPath('data.prestation_address', 'Rue 12.104, Haie Vive, Cotonou')
            ->assertJsonPath('data.validity_starts_on', '2026-12-22')
            ->assertJsonPath('data.validity_ends_on', '2027-01-20')
            ->assertJsonPath('data.valeur_produit', 60000)
            ->assertJsonPath('data.type_compensation', 'product')
            // Chat fermé avant l'acceptation : la preuve de prix n'est pas encore remise à la Face.
            ->assertJsonMissingPath('data.price_proofs');
    }

    public function test_after_payment_and_acceptance_the_deal_awaits_the_visit_without_any_shipping_data(): void
    {
        $booking = $this->acceptedPrestation();

        $this->actingAs($this->faceUser)
            ->getJson("/api/v1/bookings/{$booking->uuid}")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Accepted->value)
            ->assertJsonPath('data.shipment.tunnel_status', 'awaiting_visit')
            ->assertJsonPath('data.shipment.tunnel_status_label', 'En attente de passage')
            ->assertJsonPath('data.shipment.transporteur', null)
            ->assertJsonPath('data.shipment.numero_suivi', null)
            ->assertJsonPath('data.shipment.shipped_at', null)
            ->assertJsonPath('data.shipment.recu_le', null)
            ->assertJsonPath('data.shipment.destinataire', null)
            ->assertJsonPath('data.shipment.unboxing_deadline_at', null)
            // Seul recours avant le passage (#321) : signaler une prestation non assurée.
            ->assertJsonPath('data.ugc_dispute.not_provided.allowed', true)
            ->assertJsonPath('data.ugc_dispute.report.blocked_reason', 'deal_ended');

        // La conversation s'ouvre après le paiement et l'acceptation, comme pour un produit.
        $this->actingAs($this->producerUser)
            ->getJson("/api/v1/bookings/{$booking->uuid}/messages")
            ->assertOk();
    }

    public function test_a_paid_prestation_locks_the_face_share_in_escrow_like_a_paid_product(): void
    {
        $booking = $this->acceptedPrestation([
            'type_compensation' => 'hybrid',
            'montant_remuneration' => 40000,
            'nombre_videos' => 2,
        ]);

        $this->assertDatabaseHas('escrow_transactions', [
            'booking_id' => $booking->id,
            'amount' => 36000,
            'status' => 'locked',
        ]);
        $this->assertSame('awaiting_visit', $booking->shipment?->tunnel_status->value);
    }

    public function test_the_producer_cannot_ship_a_prestation(): void
    {
        $booking = $this->acceptedPrestation();

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/bookings/{$booking->uuid}/confirm-shipment", [
                'transporteur' => 'DHL',
                'numero_suivi' => 'TRK-1',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'PRESTATION_NOT_SHIPPABLE')
            ->assertJsonPath('error.message', "Ce booking est une prestation\u{00A0}: il n'y a rien à expédier.");

        $shipment = $booking->refresh()->shipment;
        $this->assertSame('awaiting_visit', $shipment?->tunnel_status->value);
        $this->assertNull($shipment?->transporteur);
    }

    public function test_a_prestation_awaiting_the_visit_cannot_be_marked_received_nor_reported_not_received(): void
    {
        $booking = $this->acceptedPrestation();
        $shipment = $booking->shipment;
        $this->assertNotNull($shipment);

        $this->actingAs($this->faceUser)
            ->post("/api/v1/face/shipments/{$shipment->uuid}/confirm-receipt", [
                'reception_photos' => [UploadedFile::fake()->image('recu.jpg', 600, 600)],
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS');

        $this->assertSame('awaiting_visit', $shipment->refresh()->tunnel_status->value);
        $this->assertNull($shipment->recu_le);

        $this->actingAs($this->faceUser)
            ->postJson("/api/v1/face/bookings/{$booking->uuid}/disputes", [
                'message' => 'Le point relais n\'a aucun colis à mon nom.',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.blocked_reason', 'deal_ended')
            ->assertJsonPath('error.message', 'Aucun produit n\'a encore été expédié pour ce deal.');
        $this->assertDatabaseCount('ugc_disputes', 0);
    }

    public function test_an_accepted_prestation_never_asks_the_producer_to_ship(): void
    {
        $booking = $this->acceptedPrestation();

        $rows = collect($this->actingAs($this->producerUser)->getJson('/api/v1/bookings')->assertOk()->json('data'))
            ->pluck('requires_my_action', 'id');

        $this->assertFalse($rows[$booking->uuid]);
    }

    public function test_the_deadline_and_suspension_tasks_leave_a_deal_awaiting_the_visit_alone(): void
    {
        $booking = $this->acceptedPrestation();

        // Période finie le 20 janvier (23:00 UTC) ; dernière seconde avant les 48 h de la règle « la Face ne
        // vient pas » (#322, UgcPrestationNoShowTest), qui clôt ensuite le deal.
        Carbon::setTestNow('2027-01-22 22:59:59');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->artisan('ugc:enforce-suspensions')->assertSuccessful();

        $this->assertSame('awaiting_visit', $booking->shipment()->firstOrFail()->tunnel_status->value);
        $this->assertSame(BookingStatus::Accepted, $booking->refresh()->status);
        $this->assertDatabaseCount('ugc_suspensions', 0);
        $this->assertNull($booking->commission_refunded_at);
    }

    public function test_a_prestation_not_accepted_within_the_window_expires_like_a_product(): void
    {
        $booking = $this->createdPrestation();
        $this->payCommission($booking);

        Carbon::setTestNow('2027-01-05 10:00:00'); // 14 jours après le paiement, fenêtre de 7 jours
        $this->artisan('ugc:expire-unaccepted-deals')->assertSuccessful();

        $booking->refresh();
        $this->assertSame(BookingStatus::Expired, $booking->status);
        $this->assertNotNull($booking->commission_refunded_at);
        $this->assertNull($booking->shipment);
    }

    public function test_a_product_booking_still_ships_after_acceptance(): void
    {
        $uuid = $this->create($this->productData(['price_proof_links' => ['https://boutique.example.com/karite']]))->assertCreated()->json('data.id');
        $booking = Booking::where('uuid', $uuid)->firstOrFail();
        $this->payCommission($booking, 951);

        $this->actingAs($this->faceUser)
            ->postJson("/api/v1/bookings/{$booking->uuid}/accept")
            ->assertOk();

        $this->assertNull($booking->refresh()->shipment);

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/bookings/{$booking->uuid}/confirm-shipment", [
                'transporteur' => 'DHL',
                'numero_suivi' => 'TRK-1',
            ])
            ->assertCreated()
            ->assertJsonPath('data.tunnel_status', 'shipped')
            ->assertJsonPath('data.transporteur', 'DHL');
    }

    public function test_the_parties_are_told_about_the_visit_not_about_a_parcel(): void
    {
        Mail::fake();
        $booking = $this->createdPrestation();
        $this->payCommission($booking);

        $this->assertStringContainsString(
            'acceptez le deal UGC pour profiter de la prestation.',
            (string) data_get(Notification::where('user_id', $this->faceUser->id)->where('type', 'ugc_commission_paid')->firstOrFail()->data, 'message'),
        );
        Mail::assertQueued(UgcCommissionPaidMail::class, function (UgcCommissionPaidMail $mail): bool {
            $html = $mail->render();

            return $mail->prestation
                && str_contains($html, 'fixez votre passage avec le Producteur')
                && ! str_contains($html, 'colis');
        });

        $this->actingAs($this->faceUser)->postJson("/api/v1/bookings/{$booking->uuid}/accept")->assertOk();

        Mail::assertQueued(UgcDealAcceptedMail::class, function (UgcDealAcceptedMail $mail): bool {
            $html = $mail->render();

            return $mail->envelope()->subject === 'Votre deal UGC est accepté : fixez le passage de la Face'
                && str_contains($html, 'fixez avec la Face le créneau de son passage')
                && ! str_contains($html, 'expédi');
        });
    }
}
