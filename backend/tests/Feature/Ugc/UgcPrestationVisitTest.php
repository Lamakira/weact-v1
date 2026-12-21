<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\DeliverableKind;
use App\Enums\PriceValueAnswer;
use App\Enums\UgcDisputeReason;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Events\UgcDeadlineApproaching;
use App\Listeners\Ugc\NotifyFaceOnDeadlineApproaching;
use App\Mail\UgcPrestationVisitConfirmedMail;
use App\Models\Booking;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\ReliabilityReport;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Ugc\UgcDeliverableService;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\Feature\Ugc\Concerns\DispatchesFedapayWebhooks;
use Tests\TestCase;

/**
 * Confirmation de passage d'un booking prestation (#320) : pendant la période de validité, la Face
 * confirme son passage avec 1 ou 2 photos et répond à la question de valeur. La confirmation
 * remplace la réception d'un produit : elle ancre les délais (vidéo sur place sous 3 jours).
 *
 * Booking créé le mardi 22 décembre 2026 à 10:00 UTC (11:00 au Bénin), période de validité du
 * jeudi 24 décembre 2026 au mardi 5 janvier 2027. Le Bénin vit à UTC+1 toute l'année : la période
 * s'ouvre le 23 décembre à 23:00:00 UTC et se ferme le 5 janvier à 23:00:00 UTC.
 */
class UgcPrestationVisitTest extends TestCase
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
        Mail::fake();

        $producer = Producer::factory()->create();
        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $producer->id,
        ]);

        $this->face = Face::factory()->create(['is_available' => true, 'prenom' => 'Aïcha', 'nom' => 'Bello']);
        $this->faceUser = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $this->face->id,
        ]);
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);
    }

    // ===================================================================
    // Fabriques : un booking prestation créé, payé et accepté par les routes
    // ===================================================================

    /**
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
                // #316 : une preuve de prix évite la vérification par l'admin avant le paiement.
                'price_proof_links' => ['https://spa-lumiere.example.com/carte'],
                ...$extra,
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');

        $booking = Booking::where('uuid', $uuid)->firstOrFail();
        $booking->update(['fedapay_transaction_id' => 950]);
        $this->dispatchWebhook('transaction.approved', 950, 'ref_950');

        // La page de la Face garde cette réponse : sans l'envoi, pas de carte de suivi avant un rechargement.
        $this->actingAs($this->faceUser)
            ->postJson("/api/v1/bookings/{$booking->uuid}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Accepted->value)
            ->assertJsonPath('data.shipment.tunnel_status', 'awaiting_visit')
            ->assertJsonPath('data.no_show_closes_at', $booking->noShowClosesAt()?->toIso8601String());

        return $booking->refresh();
    }

    private function shipmentOf(Booking $booking): Shipment
    {
        return $booking->shipment()->firstOrFail();
    }

    /**
     * @param  list<UploadedFile>|null  $photos  null : une photo
     */
    private function confirmVisit(Booking $booking, ?string $answer = 'yes', ?array $photos = null): TestResponse
    {
        $data = ['visit_photos' => $photos ?? [UploadedFile::fake()->image('cabine.jpg', 800, 600)]];
        if ($answer !== null) {
            $data['value_answer'] = $answer;
        }

        return $this->actingAs($this->faceUser)->post(
            "/api/v1/face/shipments/{$this->shipmentOf($booking)->uuid}/confirm-visit",
            $data,
            ['Accept' => 'application/json'],
        );
    }

    private function assertStillAwaitingVisit(Booking $booking): void
    {
        $shipment = $this->shipmentOf($booking);
        $this->assertSame('awaiting_visit', $shipment->tunnel_status->value);
        $this->assertNull($shipment->recu_le);
        $this->assertNull($shipment->value_answer);
        $this->assertSame(0, $shipment->receptionPhotos()->count());
        $this->assertDatabaseCount('reliability_reports', 0);
    }

    // ===================================================================
    // Confirmation pendant la période de validité
    // ===================================================================

    public function test_the_face_confirms_her_visit_during_the_period_and_her_on_site_video_is_due_3_days_later(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');

        $this->confirmVisit($booking, 'yes', [
            UploadedFile::fake()->image('cabine.jpg', 800, 600),
            UploadedFile::fake()->image('accueil.png', 800, 600),
        ])
            ->assertOk()
            ->assertJsonPath('data.tunnel_status', 'received')
            ->assertJsonPath('data.tunnel_status_label', 'Passage confirmé')
            ->assertJsonPath('data.recu_le', '2026-12-26T09:20:00+00:00')
            // 26 décembre 09:20 UTC + 3 jours.
            ->assertJsonPath('data.unboxing_deadline_at', '2026-12-29T09:20:00+00:00')
            ->assertJsonPath('data.avis_deadline_at', null)
            ->assertJsonCount(2, 'data.reception_photos')
            ->assertJsonPath('message', "Passage confirmé\u{00A0}: la vidéo sur place est à livrer sous 3\u{00A0}jours.");

        $shipment = $this->shipmentOf($booking);
        $this->assertSame('received', $shipment->tunnel_status->value);
        $this->assertSame('2026-12-26 09:20:00', $shipment->recu_le?->format('Y-m-d H:i:s'));
        $this->assertSame(PriceValueAnswer::Yes, $shipment->value_answer);
        $this->assertSame(2, $shipment->receptionPhotos()->count());
        $this->assertSame(['reception'], $shipment->receptionPhotos()->pluck('kind')->unique()->values()->all());
        $this->assertDatabaseCount('reliability_reports', 0);
        $this->assertSame(BookingStatus::Accepted, $booking->refresh()->status);
    }

    /** La page n'a pas à se recharger : la réponse dit déjà les droits de litige d'après la confirmation. */
    public function test_the_confirmation_answers_with_the_dispute_rights_it_changes(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');

        $answer = $this->confirmVisit($booking)
            ->assertOk()
            ->assertJsonPath('ugc_dispute.not_provided.allowed', false)
            ->json('ugc_dispute');

        $this->assertSame(
            $this->actingAs($this->faceUser)->getJson("/api/v1/bookings/{$booking->uuid}")->assertOk()->json('data.ugc_dispute'),
            $answer,
        );
    }

    public function test_the_period_opens_at_midnight_in_benin_on_its_first_day(): void
    {
        $booking = $this->acceptedPrestation();

        // 23 décembre 23:59:59 au Bénin : la veille du premier jour.
        Carbon::setTestNow('2026-12-23 22:59:59');
        $this->confirmVisit($booking)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VISIT_TOO_EARLY')
            ->assertJsonPath('error.message', 'Vous pourrez confirmer votre passage à partir du 24 décembre 2026, premier jour de la période de validité.');
        $this->assertStillAwaitingVisit($booking);

        // 24 décembre 00:00:00 au Bénin.
        Carbon::setTestNow('2026-12-23 23:00:00');
        $this->confirmVisit($booking)->assertOk()->assertJsonPath('data.tunnel_status', 'received');
    }

    public function test_the_period_closes_at_the_end_of_its_last_day_in_benin(): void
    {
        $booking = $this->acceptedPrestation();

        // 5 janvier 23:59:59 au Bénin : dernier instant de la période.
        Carbon::setTestNow('2027-01-05 22:59:59');
        $this->confirmVisit($booking)->assertOk();
    }

    public function test_after_the_period_the_visit_can_no_longer_be_confirmed(): void
    {
        $booking = $this->acceptedPrestation();

        // 6 janvier 00:00:00 au Bénin.
        Carbon::setTestNow('2027-01-05 23:00:00');
        $this->confirmVisit($booking)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VISIT_TOO_LATE')
            ->assertJsonPath('error.message', "La période de validité s'est terminée le 5 janvier 2027\u{00A0}: le passage ne peut plus être confirmé.");
        $this->assertStillAwaitingVisit($booking);
    }

    // ===================================================================
    // Photos et question de valeur
    // ===================================================================

    public function test_a_visit_without_photo_is_refused(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');

        $this->confirmVisit($booking, 'yes', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['visit_photos' => 'Ajoutez au moins une photo de votre passage.']);
        $this->assertStillAwaitingVisit($booking);
    }

    public function test_a_visit_with_3_photos_is_refused(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');

        $this->confirmVisit($booking, 'yes', [
            UploadedFile::fake()->image('1.jpg', 800, 600),
            UploadedFile::fake()->image('2.jpg', 800, 600),
            UploadedFile::fake()->image('3.jpg', 800, 600),
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['visit_photos' => 'Vous ne pouvez joindre que 2 photos de votre passage.']);
        $this->assertStillAwaitingVisit($booking);
    }

    public function test_a_visit_photo_must_be_a_jpg_or_png_image(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');

        $this->confirmVisit($booking, 'yes', [UploadedFile::fake()->create('passage.pdf', 100, 'application/pdf')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('visit_photos.0');
        $this->assertStillAwaitingVisit($booking);
    }

    public function test_a_new_prestation_cannot_be_confirmed_without_an_answer(): void
    {
        $booking = $this->acceptedPrestation();
        $this->assertTrue($booking->price_proof_required);
        Carbon::setTestNow('2026-12-26 09:20:00');

        $this->confirmVisit($booking, null)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['value_answer' => 'Dites si la valeur annoncée correspond à la prestation reçue.']);
        $this->assertStillAwaitingVisit($booking);
    }

    public function test_a_no_creates_a_reliability_report_and_the_deal_goes_on(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');

        $this->confirmVisit($booking, 'no')->assertOk()->assertJsonPath('data.tunnel_status', 'received');

        $shipment = $this->shipmentOf($booking);
        $report = ReliabilityReport::query()->sole();
        $this->assertSame($shipment->id, $report->shipment_id);
        $this->assertSame($this->producerUser->id, $report->producer_user_id);
        $this->assertSame(Booking::class, $report->owner_type);
        $this->assertSame($booking->id, $report->owner_id);
        $this->assertSame(60000, (int) $report->declared_value);
        $this->assertSame('open', $report->status->value);
        $this->assertSame(PriceValueAnswer::No, $shipment->value_answer);
    }

    public function test_yes_and_unknown_create_no_report(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');

        $this->confirmVisit($booking, 'unknown')->assertOk();

        $this->assertSame(PriceValueAnswer::Unknown, $this->shipmentOf($booking)->value_answer);
        $this->assertDatabaseCount('reliability_reports', 0);
    }

    public function test_the_producer_never_sees_the_answer(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');
        $this->confirmVisit($booking, 'no')->assertOk();

        $json = $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$booking->uuid}")->assertOk();
        $json->assertJsonMissingPath('data.shipment.value_answer');
        $this->assertStringNotContainsString('value_answer', $json->getContent());
    }

    public function test_the_producer_cannot_contest_a_visit_as_a_product_reception(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');
        $this->confirmVisit($booking, 'yes')->assertOk();

        // La contestation d'une réception de produit ne vaut pas pour un passage : le Producteur signale une
        // fausse confirmation (#321).
        $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$booking->uuid}")
            ->assertOk()
            ->assertJsonPath('data.ugc_dispute.contest.blocked_reason', 'no_product')
            ->assertJsonPath('data.ugc_dispute.false_visit.allowed', true);

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/bookings/{$booking->uuid}/disputes", [
                'reason' => 'photos_do_not_show_product',
                'message' => 'Les photos ne montrent pas la cabine du spa.',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.blocked_reason', 'no_product')
            ->assertJsonPath('error.message', "Aucun produit n'est livré sur une prestation\u{00A0}: le passage ne se conteste pas comme une réception.");
        $this->assertDatabaseCount('ugc_disputes', 0);
    }

    // ===================================================================
    // Une seule confirmation, et seulement sur un deal en attente de passage
    // ===================================================================

    public function test_a_second_confirmation_is_refused_and_changes_nothing(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');
        $this->confirmVisit($booking, 'yes')->assertOk();

        Carbon::setTestNow('2026-12-27 12:00:00');
        $this->confirmVisit($booking, 'no', [
            UploadedFile::fake()->image('a.jpg', 800, 600),
            UploadedFile::fake()->image('b.jpg', 800, 600),
        ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ALREADY_VISITED')
            ->assertJsonPath('error.message', 'Votre passage est déjà confirmé.');

        $shipment = $this->shipmentOf($booking);
        $this->assertSame('2026-12-26 09:20:00', $shipment->recu_le?->format('Y-m-d H:i:s'));
        $this->assertSame(PriceValueAnswer::Yes, $shipment->value_answer);
        $this->assertSame(1, $shipment->receptionPhotos()->count());
        $this->assertDatabaseCount('reliability_reports', 0);
        $this->assertSame(1, Notification::where('type', 'ugc_visit_confirmed')->count());
    }

    public function test_a_second_click_without_an_answer_is_told_the_visit_is_already_confirmed(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');
        $this->confirmVisit($booking, 'yes')->assertOk();

        $this->confirmVisit($booking, null)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ALREADY_VISITED');
    }

    public function test_an_open_dispute_blocks_the_confirmation(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');
        // Un litige ouvert sur le deal (les types de la prestation arrivent avec #321).
        $booking->ugcDisputes()->create([
            'type' => UgcDisputeType::ReceptionContested,
            'reason' => UgcDisputeReason::cases()[0],
            'message' => 'Litige ouvert sur ce deal pour le test.',
            'status' => UgcDisputeStatus::Open,
            'opened_by_user_id' => $this->producerUser->id,
            'opened_at' => now(),
        ]);

        $this->confirmVisit($booking)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.blocked_reason', 'ugc_dispute_already_open')
            ->assertJsonPath('error.message', "Un litige est ouvert sur ce deal\u{00A0}: le passage ne peut pas être confirmé tant qu'il n'est pas tranché ou retiré.");
        $this->assertStillAwaitingVisit($booking);
    }

    public function test_only_the_face_of_the_deal_confirms_the_visit(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');
        $otherFace = Face::factory()->create();
        $otherFaceUser = User::factory()->create(['userable_type' => Face::class, 'userable_id' => $otherFace->id]);

        $this->actingAs($otherFaceUser)
            ->post("/api/v1/face/shipments/{$this->shipmentOf($booking)->uuid}/confirm-visit", [
                'visit_photos' => [UploadedFile::fake()->image('x.jpg', 800, 600)],
                'value_answer' => 'yes',
            ], ['Accept' => 'application/json'])
            ->assertForbidden();
        $this->assertStillAwaitingVisit($booking);
    }

    public function test_a_product_cannot_be_confirmed_as_a_visit_and_still_counts_7_days_from_its_reception(): void
    {
        $uuid = $this->actingAs($this->producerUser)
            ->post('/api/v1/bookings', [
                'face_id' => $this->face->uuid,
                'type_contenu' => 'UGC',
                'type_compensation' => 'product',
                'nom_produit' => 'Coffret Karité',
                'valeur_produit' => 60000,
                'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
                'price_proof_links' => ['https://boutique.example.com/karite'],
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');
        $booking = Booking::where('uuid', $uuid)->firstOrFail();
        $booking->update(['fedapay_transaction_id' => 951]);
        $this->dispatchWebhook('transaction.approved', 951, 'ref_951');
        $this->actingAs($this->faceUser)->postJson("/api/v1/bookings/{$booking->uuid}/accept")->assertOk();
        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/bookings/{$booking->uuid}/confirm-shipment", ['transporteur' => 'DHL', 'numero_suivi' => 'TRK-1'])
            ->assertCreated();
        $shipment = $booking->shipment()->firstOrFail();

        Carbon::setTestNow('2026-12-26 09:20:00');
        $this->actingAs($this->faceUser)
            ->post("/api/v1/face/shipments/{$shipment->uuid}/confirm-visit", [
                'visit_photos' => [UploadedFile::fake()->image('x.jpg', 800, 600)],
                'value_answer' => 'yes',
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_STATUS');
        $this->assertSame('shipped', $shipment->refresh()->tunnel_status->value);

        $this->actingAs($this->faceUser)
            ->post("/api/v1/face/shipments/{$shipment->uuid}/confirm-receipt", [
                'reception_photos' => [UploadedFile::fake()->image('recu.jpg', 800, 600)],
                'value_answer' => 'yes',
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.tunnel_status_label', 'Produit reçu')
            // 26 décembre 09:20 UTC + 7 jours.
            ->assertJsonPath('data.unboxing_deadline_at', '2027-01-02T09:20:00+00:00');
    }

    // ===================================================================
    // Le Producteur est prévenu, avec les photos
    // ===================================================================

    public function test_the_producer_is_told_of_the_visit_in_app_and_by_email_and_sees_the_photos(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');
        $this->confirmVisit($booking, 'no', [
            UploadedFile::fake()->image('cabine.jpg', 800, 600),
            UploadedFile::fake()->image('accueil.jpg', 800, 600),
        ])->assertOk();

        $notification = Notification::where('user_id', $this->producerUser->id)->where('type', 'ugc_visit_confirmed')->sole();
        $this->assertSame(
            "Aïcha Bello a confirmé son passage pour « Soin visage éclat 60 min ». 2 photos jointes. La vidéo sur place est attendue sous 3\u{00A0}jours.",
            data_get($notification->data, 'message'),
        );
        $this->assertSame("/producer/bookings/{$booking->uuid}", data_get($notification->data, 'url'));
        $this->assertSame(0, Notification::where('user_id', $this->producerUser->id)->where('type', 'ugc_product_received')->count());

        Mail::assertQueued(UgcPrestationVisitConfirmedMail::class, function (UgcPrestationVisitConfirmedMail $mail): bool {
            $html = $mail->render();

            return $mail->hasTo($this->producerUser->email)
                && $mail->envelope()->subject === 'Aïcha Bello a confirmé son passage'
                && str_contains($html, 'Soin visage éclat 60 min')
                && str_contains($html, '2 photos')
                && ! str_contains($html, 'valeur')
                && ! str_contains($html, 'colis');
        });

        $this->actingAs($this->producerUser)
            ->getJson("/api/v1/bookings/{$booking->uuid}")
            ->assertOk()
            ->assertJsonPath('data.shipment.tunnel_status_label', 'Passage confirmé')
            ->assertJsonPath('data.shipment.recu_le', '2026-12-26T09:20:00+00:00')
            ->assertJsonPath('data.shipment.unboxing_deadline_at', '2026-12-29T09:20:00+00:00')
            ->assertJsonCount(2, 'data.shipment.reception_photos');
    }

    // ===================================================================
    // Délais : vidéo sur place sous 3 jours, avis sous 7 jours
    // ===================================================================

    private function mockDeliverableStorage(): void
    {
        $this->partialMock(UgcDeliverableService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getVideoDuration')->andReturn(42.0);
            $mock->shouldReceive('storeMedia')->andReturnUsing(
                fn (UploadedFile $video, DeliverableKind $kind): array => [
                    'video_path' => "ugc/deliverables/{$kind->value}/test.mp4",
                    'thumbnail_path' => "ugc/deliverables/{$kind->value}/thumbnails/test.jpg",
                    'duree_seconds' => 42,
                ]
            );
        });
    }

    private function uploadVideo(Booking $booking, string $name): TestResponse
    {
        return $this->actingAs($this->faceUser)->postJson(
            "/api/v1/face/shipments/{$this->shipmentOf($booking)->uuid}/deliverables",
            ['video' => UploadedFile::fake()->create($name, 5 * 1024, 'video/mp4')],
        );
    }

    private function validateVideo(string $deliverableUuid): TestResponse
    {
        return $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/deliverables/{$deliverableUuid}/validate");
    }

    public function test_the_on_site_video_is_named_and_due_3_days_after_the_visit_then_the_review_7_days_after_its_validation(): void
    {
        $this->mockDeliverableStorage();
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');
        $this->confirmVisit($booking)->assertOk();

        Carbon::setTestNow('2026-12-27 08:00:00');
        $onSite = $this->uploadVideo($booking, 'sur-place.mp4')
            ->assertCreated()
            ->assertJsonPath('data.kind', 'unboxing')
            ->assertJsonPath('data.kind_label', 'Vidéo sur place')
            ->assertJsonPath('data.chrono_started_at', '2026-12-26T09:20:00+00:00')
            ->assertJsonPath('data.deadline_at', '2026-12-29T09:20:00+00:00')
            ->assertJsonPath('message', "Vidéo sur place déposée\u{00A0}: en attente de validation du Producteur")
            ->json('data.id');
        $this->assertSame('Vidéo sur place en validation', $this->actingAs($this->faceUser)
            ->getJson("/api/v1/bookings/{$booking->uuid}")->json('data.shipment.tunnel_status_label'));
        $this->assertStringContainsString(
            'Une nouvelle vidéo sur place a été déposée pour « Soin visage éclat 60 min »',
            (string) data_get(Notification::where('type', 'ugc_deliverable_uploaded')->sole()->data, 'message'),
        );

        Carbon::setTestNow('2026-12-27 15:00:00');
        $this->validateVideo($onSite)->assertOk();

        $this->actingAs($this->faceUser)
            ->getJson("/api/v1/bookings/{$booking->uuid}")
            ->assertOk()
            ->assertJsonPath('data.shipment.tunnel_status', 'avis_pending')
            // 27 décembre 15:00 UTC + 7 jours.
            ->assertJsonPath('data.shipment.avis_deadline_at', '2027-01-03T15:00:00+00:00');
        $this->assertSame(
            "Votre vidéo sur place « Soin visage éclat 60 min » est validée\u{00A0}: vous pouvez maintenant déposer votre Avis (7\u{00A0}jours).",
            data_get(Notification::where('type', 'ugc_deliverable_validated')->sole()->data, 'message'),
        );
    }

    public function test_a_prestation_deal_goes_all_the_way_to_completed(): void
    {
        $this->mockDeliverableStorage();
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');
        $this->confirmVisit($booking)->assertOk();

        Carbon::setTestNow('2026-12-27 08:00:00');
        $onSite = $this->uploadVideo($booking, 'sur-place.mp4')->assertCreated()->json('data.id');
        $this->validateVideo($onSite)->assertOk();

        Carbon::setTestNow('2026-12-30 10:00:00');
        $avis = $this->uploadVideo($booking, 'avis.mp4')
            ->assertCreated()
            ->assertJsonPath('data.kind', 'avis')
            ->assertJsonPath('data.kind_label', 'Avis')
            ->assertJsonPath('data.deadline_at', '2027-01-03T08:00:00+00:00')
            ->json('data.id');
        $this->validateVideo($avis)->assertOk();

        $this->assertSame('completed', $this->shipmentOf($booking)->tunnel_status->value);
        $this->assertSame(BookingStatus::Completed, $booking->refresh()->status);
    }

    public function test_the_deadline_task_reminds_then_suspends_on_the_3_day_clock_of_the_on_site_video(): void
    {
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');
        $this->confirmVisit($booking)->assertOk();

        // +29 h sur 72 h : 40 % passés, premier rappel (un produit, à 7 jours, n'en serait qu'à 17 %).
        Carbon::setTestNow('2026-12-27 14:20:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(1, $this->shipmentOf($booking)->last_notified_threshold);
        // Le rappel part en file : on rejoue son listener pour lire le texte reçu par la Face.
        Queue::assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === NotifyFaceOnDeadlineApproaching::class);
        app(NotifyFaceOnDeadlineApproaching::class)->handle(new UgcDeadlineApproaching($this->shipmentOf($booking), 1));
        $reminder = Notification::where('user_id', $this->faceUser->id)->where('type', 'ugc_deliverable_deadline_approaching')->sole();
        $this->assertSame(
            'Plus que 1 jour pour déposer votre Vidéo sur place « Soin visage éclat 60 min ». Pensez à filmer !',
            data_get($reminder->data, 'message'),
        );

        // +44 h : 61 %, deuxième palier.
        Carbon::setTestNow('2026-12-28 05:20:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(2, $this->shipmentOf($booking)->last_notified_threshold);

        // +62 h : 86 %, dernier palier avant la suspension.
        Carbon::setTestNow('2026-12-28 23:20:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(3, $this->shipmentOf($booking)->last_notified_threshold);
        $this->assertSame('received', $this->shipmentOf($booking)->tunnel_status->value);

        // 3 jours pile après le passage : délai dépassé, suspension.
        Carbon::setTestNow('2026-12-29 09:20:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame('suspended', $this->shipmentOf($booking)->tunnel_status->value);
        $this->assertDatabaseHas('ugc_suspensions', [
            'shipment_id' => $this->shipmentOf($booking)->id,
            'face_id' => $this->face->id,
            'reason' => 'unboxing_deadline_missed',
        ]);
    }

    public function test_the_review_clock_of_a_prestation_runs_over_7_days(): void
    {
        $this->mockDeliverableStorage();
        $booking = $this->acceptedPrestation();
        Carbon::setTestNow('2026-12-26 09:20:00');
        $this->confirmVisit($booking)->assertOk();
        Carbon::setTestNow('2026-12-27 08:00:00');
        $this->validateVideo($this->uploadVideo($booking, 'sur-place.mp4')->assertCreated()->json('data.id'))->assertOk();
        $validatedAt = Carbon::parse('2026-12-27 08:00:00');

        // +3 jours sur 7 : 43 %, un seul palier (avec un départ compté sur 14 jours, on en serait à 71 %).
        Carbon::setTestNow($validatedAt->copy()->addDays(3));
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(1, $this->shipmentOf($booking)->last_notified_threshold);

        // 7 jours pile après la validation : l'avis n'est pas arrivé, suspension.
        Carbon::setTestNow('2027-01-03 08:00:00');
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame('suspended', $this->shipmentOf($booking)->tunnel_status->value);
        $this->assertDatabaseHas('ugc_suspensions', [
            'shipment_id' => $this->shipmentOf($booking)->id,
            'reason' => 'avis_deadline_missed',
        ]);
    }

    // ===================================================================
    // Liste « à traiter » de la Face
    // ===================================================================

    public function test_a_prestation_awaiting_the_visit_is_in_the_face_list_to_process(): void
    {
        $booking = $this->acceptedPrestation();
        // Premier jour de la période : avant, le passage ne se confirme pas encore.
        Carbon::setTestNow('2026-12-24 10:00:00');

        $rows = collect($this->actingAs($this->faceUser)->getJson('/api/v1/bookings')->assertOk()->json('data'))
            ->pluck('requires_my_action', 'id');
        $this->assertTrue($rows[$booking->uuid]);

        $this->actingAs($this->faceUser)
            ->getJson('/api/v1/bookings?status=to_process')
            ->assertOk()
            ->assertJsonPath('data.0.id', $booking->uuid);
    }
}
