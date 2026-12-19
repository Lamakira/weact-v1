<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\AdminRole;
use App\Enums\BookingStatus;
use App\Enums\MissionStatus;
use App\Enums\PriceReviewStatus;
use App\Mail\BookingExpiredMail;
use App\Mail\UgcPriceReviewMail;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Ugc\PriceReviewService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ImageContract\Concerns\BuildsImageContracts;
use Tests\TestCase;

/**
 * Une demande UGC retenue par la vérification de prix expire (revue du 2026-12-19, constat 4) :
 * période de la prestation finie, date limite de la mission passée, ou refus resté 14 jours sans renvoi.
 *
 * Le Bénin est à UTC+1 : un jour y finit à 23:00:00 UTC. Demandes créées le 18 décembre 2026 à 10:00 UTC,
 * prestation valable jusqu'au 20 janvier 2027, mission ouverte jusqu'au 15 janvier 2027.
 */
class UgcHeldRequestExpiryTest extends TestCase
{
    use BuildsImageContracts;
    use RefreshDatabase;

    private const COMMAND = 'ugc:expire-held-requests';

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

    // --- 1. Prestation : période finie ---

    public function test_a_waiting_prestation_expires_once_its_last_day_is_over_in_benin(): void
    {
        $booking = $this->prestation();

        $this->travelTo('2027-01-20 22:59:59');
        $this->expire();
        $this->assertSame(BookingStatus::Pending, $booking->fresh()->status);

        $this->travelTo('2027-01-20 23:00:00');
        $this->expire();

        $fresh = $booking->fresh();
        $this->assertSame(BookingStatus::Expired, $fresh->status);
        $this->assertSame(PriceReviewStatus::Pending, $fresh->price_review_status);
        $this->assertProducerToldOnce(
            "/producer/bookings/{$booking->uuid}",
            "Votre demande «\u{00A0}Soin visage éclat 60 min\u{00A0}» a expiré\u{00A0}: la période de validité de la prestation est terminée. Vous n'avez rien payé.",
            'Votre demande UGC a expiré',
        );
        $this->assertFaceHeardNothing();
        $this->actingAs($this->faceUser)->getJson('/api/v1/bookings/'.$booking->uuid)->assertForbidden();
        $this->actingAs($this->faceUser)->getJson('/api/v1/bookings')->assertOk()->assertJsonCount(0, 'data');
        $this->assertNoMoneyMoved();
    }

    public function test_a_refused_prestation_expires_with_its_period_when_it_ends_before_the_14_days(): void
    {
        $booking = $this->prestation(['validity_starts_on' => '2026-12-18', 'validity_ends_on' => '2026-12-25']);
        $this->refuse($booking);
        $this->assertExpiresAt('2026-12-25T23:00:00+00:00', $booking);

        $this->travelTo('2026-12-25 23:00:00');
        $this->expire();

        $this->assertSame(BookingStatus::Expired, $booking->fresh()->status);
        $this->assertSame(PriceReviewStatus::Refused, $booking->fresh()->price_review_status);
    }

    public function test_a_product_waiting_for_the_admin_has_no_deadline(): void
    {
        $booking = $this->product();
        $this->assertExpiresAt(null, $booking);

        $this->travelTo('2027-06-30 10:00:00');
        $this->expire();

        $this->assertSame(BookingStatus::Pending, $booking->fresh()->status);
        $this->assertNoticeCount(0);
    }

    // --- 2. Mission : date limite de candidature passée ---

    /** @return array<string, array{0: array<string, mixed>, 1: MissionStatus}> */
    public static function missionForms(): array
    {
        return [
            'produit seul, en attente de paiement' => [['type_compensation' => 'product', 'nombre_videos' => null, 'montant_remuneration' => null], MissionStatus::PendingPayment],
            'hybride, en brouillon' => [[], MissionStatus::Draft],
        ];
    }

    /** @param  array<string, mixed>  $form */
    #[DataProvider('missionForms')]
    public function test_a_waiting_mission_closes_once_its_deadline_day_is_over_in_benin(array $form, MissionStatus $held): void
    {
        $mission = $this->mission($form);
        $this->assertSame($held, $mission->status);
        $this->assertExpiresAt('2027-01-15T23:00:00+00:00', $mission);

        $this->travelTo('2027-01-15 22:59:59');
        $this->expire();
        $this->assertSame($held, $mission->fresh()->status);

        $this->travelTo('2027-01-15 23:00:00');
        $this->expire();

        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
        $this->assertSame(PriceReviewStatus::Pending, $mission->fresh()->price_review_status);
        $this->assertNull($mission->fresh()->published_at);
        $this->assertProducerToldOnce(
            "/producer/missions/{$mission->uuid}",
            "Votre mission «\u{00A0}Unboxing du coffret Karité\u{00A0}» est clôturée sans avoir été publiée\u{00A0}: sa date limite de candidature est passée. Vous n'avez rien payé.",
            'Votre mission UGC est clôturée',
        );
        $this->assertFaceHeardNothing();
        $this->assertNoMoneyMoved();
    }

    /**
     * Close par un refus resté 14 jours : la date limite, elle, n'est pas passée. Rien ne la remet en ligne.
     *
     * @param  array<string, mixed>  $form
     */
    #[DataProvider('missionForms')]
    public function test_a_mission_closed_this_way_stays_invisible_and_closed(array $form): void
    {
        $mission = $this->mission($form);
        $this->refuse($mission);
        $this->travelTo('2027-01-01 10:00:00');
        $this->expire();
        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);

        $this->actingAs($this->producerUser)->getJson('/api/v1/producer/missions/'.$mission->uuid)
            ->assertOk()
            ->assertJsonPath('data.can_reopen', false)
            ->assertJsonPath('data.can_add_places', false)
            ->assertJsonPath('data.is_accepting_candidatures', false)
            ->assertJsonPath('data.price_review_status', 'refused')
            ->assertJsonPath('data.price_review_expires_at', null);

        $this->actingAs($this->producerUser)->postJson('/api/v1/producer/missions/'.$mission->uuid.'/reopen')->assertStatus(422);
        $this->actingAs($this->producerUser)->postJson('/api/v1/producer/missions/'.$mission->uuid.'/add-places', ['places' => 2])->assertStatus(422);
        $this->resend($mission)->assertStatus(422)->assertJsonPath('error.code', 'PRICE_REVIEW_NOT_CORRECTABLE');
        $this->actingAs($this->admin())
            ->postJson('/api/v1/admin/ugc/price-reviews/missions/'.$mission->uuid.'/approve', ['version' => PriceReviewService::versionOf($mission->fresh())])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRICE_REVIEW_ALREADY_DECIDED');

        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
        $this->assertNull($mission->fresh()->freePlaceOpenUntil());

        $this->actingAs($this->faceUser)->getJson('/api/v1/face/ugc/missions')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->faceUser)->getJson('/api/v1/face/missions')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->faceUser)->getJson('/api/v1/face/missions/'.$mission->uuid)->assertNotFound();
        $this->actingAs($this->faceUser)->postJson('/api/v1/face/missions/'.$mission->uuid.'/apply')->assertNotFound();
        $this->getJson('/api/v1/public/missions')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/public/missions/'.$mission->slug)->assertNotFound();
        $this->assertFaceHeardNothing();
    }

    // --- 3. Refus resté 14 jours sans renvoi ---

    public function test_a_refused_request_expires_14_days_after_the_refusal(): void
    {
        $product = $this->product();
        $mission = $this->mission([]);
        $this->travelTo('2026-12-20 09:30:00');
        $this->refuse($product);
        $this->refuse($mission);
        $this->assertExpiresAt('2027-01-03T09:30:00+00:00', $product);
        $this->assertExpiresAt('2027-01-03T09:30:00+00:00', $mission);

        $this->travelTo('2027-01-03 09:29:59');
        $this->expire();
        $this->assertSame(BookingStatus::Pending, $product->fresh()->status);
        $this->assertSame(MissionStatus::Draft, $mission->fresh()->status);

        $this->travelTo('2027-01-03 09:30:00');
        $this->expire();
        $this->assertSame(BookingStatus::Expired, $product->fresh()->status);
        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
        $this->assertSame(
            [
                "Votre demande «\u{00A0}Coffret Karité\u{00A0}» a expiré\u{00A0}: elle a été refusée et vous ne l'avez pas renvoyée sous 14\u{00A0}jours. Vous n'avez rien payé.",
                "Votre mission «\u{00A0}Unboxing du coffret Karité\u{00A0}» est clôturée sans avoir été publiée\u{00A0}: elle a été refusée et vous ne l'avez pas renvoyée sous 14\u{00A0}jours. Vous n'avez rien payé.",
            ],
            $this->notices()->pluck('data.message')->all(),
        );
        $this->assertFaceHeardNothing();
        $this->resend($product)->assertStatus(422)->assertJsonPath('error.code', 'PRICE_REVIEW_NOT_CORRECTABLE');
    }

    public function test_the_refusal_says_until_when_to_resend(): void
    {
        $prestation = $this->prestation();
        $mission = $this->mission([]);
        $this->refuse($prestation);
        $this->refuse($mission);

        $messages = Notification::query()->where('type', 'ugc_price_review_refused')->orderBy('id')->get()->pluck('data.message')->all();
        $this->assertSame([
            "Un administrateur a refusé votre demande «\u{00A0}Soin visage éclat 60 min\u{00A0}». Corrigez la valeur ou ajoutez une preuve de prix, puis renvoyez la demande sous 14\u{00A0}jours, et au plus tard le 20/01/2027, fin de sa période de validité. Passé ce délai, elle expire.\nMotif\u{00A0}: Valeur à justifier.",
            "Un administrateur a refusé votre demande «\u{00A0}Unboxing du coffret Karité\u{00A0}». Corrigez la valeur ou ajoutez une preuve de prix, puis renvoyez la demande sous 14\u{00A0}jours, et au plus tard le 15/01/2027, sa date limite de candidature. Passé ce délai, elle expire.\nMotif\u{00A0}: Valeur à justifier.",
        ], $messages);
    }

    // --- Relecture sous verrou, deuxième passage ---

    /** La tâche a lu la demande avant le renvoi, et l'expire après : le renvoi gagne. */
    public function test_a_resubmission_arrived_just_before_wins(): void
    {
        $product = $this->product();
        $mission = $this->mission([]);
        $this->refuse($product);
        $this->refuse($mission);
        $this->travelTo('2027-01-01 10:00:00');
        $read = [$product->fresh(), $mission->fresh()];

        $this->resend($product, ['valeur_produit' => 30000])->assertOk()->assertJsonPath('data.price_review_status', 'pending');
        $this->resend($mission, ['price_proof_links' => ['https://boutique.example.com/karite']])->assertOk()->assertJsonPath('data.price_review_status', null);

        foreach ($read as $owner) {
            $this->assertFalse(app(PriceReviewService::class)->expire($owner));
        }
        $this->expire();

        $this->assertSame(BookingStatus::Pending, $product->fresh()->status);
        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
        $this->assertNoticeCount(0);
    }

    /** Validée le dernier soir, la tâche passe après minuit : la validation gagne. */
    public function test_an_approval_arrived_just_before_wins(): void
    {
        $prestation = $this->prestation();
        $mission = $this->mission([]);
        $this->travelTo('2027-01-15 22:59:59');
        $read = [$prestation->fresh(), $mission->fresh()];
        foreach ($read as $owner) {
            $this->decide($owner, 'approve')->assertOk();
        }

        $this->travelTo('2027-01-20 23:00:00');
        foreach ($read as $owner) {
            $this->assertFalse(app(PriceReviewService::class)->expire($owner));
        }
        $this->expire();

        $this->assertSame(BookingStatus::Pending, $prestation->fresh()->status);
        $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
        $this->assertNoticeCount(0);
    }

    public function test_a_second_run_changes_nothing_and_tells_nobody_twice(): void
    {
        $prestation = $this->prestation();
        $mission = $this->mission([]);
        $this->travelTo('2027-01-21 10:00:00');
        $this->expire();
        $this->assertNoticeCount(2);
        $state = [$prestation->fresh()->getAttributes(), $mission->fresh()->getAttributes()];

        $this->travelTo('2027-01-21 11:00:00');
        $this->expire();

        $this->assertNoticeCount(2);
        $this->assertSame($state, [$prestation->fresh()->getAttributes(), $mission->fresh()->getAttributes()]);
    }

    /** Une demande déjà annulée, ou jamais retenue, n'est pas touchée. */
    public function test_only_open_held_requests_expire(): void
    {
        $cancelled = $this->prestation();
        $this->actingAs($this->producerUser)
            ->postJson('/api/v1/bookings/'.$cancelled->uuid.'/cancel', ['cancellation_reason' => 'other', 'custom_cancellation_reason' => 'Plus besoin.'])
            ->assertOk();
        $published = $this->mission(['price_proof_links' => ['https://boutique.example.com/karite']]);
        $this->assertExpiresAt(null, $published);

        $this->travelTo('2027-01-21 10:00:00');
        $this->expire();

        $this->assertSame(BookingStatus::CancelledByProducer, $cancelled->fresh()->status);
        $this->assertSame(MissionStatus::Published, $published->fresh()->status);
        $this->assertNoticeCount(0);
    }

    public function test_the_image_contract_of_an_expired_request_is_voided(): void
    {
        $booking = $this->prestation();
        $contract = $this->makeContract($booking);

        $this->travelTo('2027-01-20 23:00:00');
        $this->expire();

        $this->assertNotNull($contract->fresh()->voided_at);
    }

    /** Un délai absent de la configuration ne vaut pas zéro : il viderait toute la file. */
    public function test_a_missing_delay_falls_back_to_14_days(): void
    {
        $booking = $this->product();
        $this->refuse($booking);
        config(['ugc.price_review_correction_days' => null]);

        $this->travelTo('2026-12-31 10:00:00');
        $this->expire();
        $this->assertSame(BookingStatus::Pending, $booking->fresh()->status);
    }

    public function test_the_command_runs_every_hour_without_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, self::COMMAND));

        $this->assertNotNull($event);
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    // ---------------------------------------------------------------- Aides

    /** Tri « à traiter d'abord » : une demande refusée se classe par sa vraie échéance (PriceReviewService::expiry). */
    public function test_refused_requests_are_sorted_by_their_expiry_in_the_list(): void
    {
        $product = $this->product();
        $prestation = $this->prestation(['validity_ends_on' => '2026-12-28']);
        $payable = $this->product();
        $this->refuse($prestation);
        $this->decide($payable, 'approve')->assertOk();
        // Refusé en dernier : sans échéance, il passerait devant la prestation.
        $this->travel(1)->minutes();
        $this->refuse($product);

        $this->assertSame('2026-12-28T23:00:00+00:00', PriceReviewService::expiry($prestation->fresh())['at']->toIso8601String());
        $this->assertSame('2027-01-01T10:01:00+00:00', PriceReviewService::expiry($product->fresh())['at']->toIso8601String());

        $this->assertSame(
            [$payable->uuid, $prestation->uuid, $product->uuid],
            $this->actingAs($this->producerUser)->getJson('/api/v1/bookings')->assertOk()->json('data.*.id'),
        );
    }

    private function expire(): void
    {
        $this->artisan(self::COMMAND)->assertSuccessful();
    }

    /** @param  array<string, mixed>  $extra */
    private function prestation(array $extra = []): Booking
    {
        return $this->book([
            'ugc_nature' => 'prestation',
            'nom_produit' => 'Soin visage éclat 60 min',
            'valeur_produit' => 60000,
            'prestation_description' => 'Nettoyage, gommage et massage du visage.',
            'prestation_location' => 'on_site',
            'prestation_address' => 'Haie Vive, Cotonou',
            'validity_starts_on' => '2026-12-22',
            'validity_ends_on' => '2027-01-20',
            ...$extra,
        ]);
    }

    private function product(): Booking
    {
        return $this->book([
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 20000,
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function book(array $data): Booking
    {
        $this->actingAs($this->producerUser)->post('/api/v1/bookings', [
            'face_id' => $this->face->uuid,
            'type_contenu' => 'UGC',
            'type_compensation' => 'product',
            ...$data,
        ], ['Accept' => 'application/json'])->assertCreated();

        return Booking::query()->latest('id')->firstOrFail();
    }

    /** @param  array<string, mixed>  $form */
    private function mission(array $form): Mission
    {
        $this->actingAs($this->producerUser)->post('/api/v1/producer/missions', [
            'titre' => 'Unboxing du coffret Karité',
            'description' => 'Nous cherchons des Faces pour un unboxing et un avis.',
            'profil_recherche' => 'Faces lifestyle, lumière naturelle',
            'date_limite_candidature' => '2027-01-15',
            'nombre_faces_voulu' => 3,
            'type_mission' => 'ugc',
            'genre_voulu' => 'femme',
            'type_compensation' => 'hybrid',
            'nombre_videos' => 2,
            'montant_remuneration' => 15000,
            'nom_produit' => 'Coffret Karité',
            'valeur_produit' => 35000,
            'product_photos' => [UploadedFile::fake()->image('produit.jpg', 600, 600)],
            ...$form,
        ], ['Accept' => 'application/json'])->assertCreated();

        return Mission::query()->latest('id')->firstOrFail();
    }

    private function admin(): Admin
    {
        return Admin::factory()->create(['role' => AdminRole::Admin]);
    }

    private function refuse(Booking|Mission $owner): void
    {
        $this->decide($owner, 'refuse', ['note' => 'Valeur à justifier.'])->assertOk();
    }

    /** @param  array<string, mixed>  $extra */
    private function decide(Booking|Mission $owner, string $action, array $extra = []): TestResponse
    {
        $kind = $owner instanceof Booking ? 'bookings' : 'missions';

        return $this->actingAs($this->admin())->postJson("/api/v1/admin/ugc/price-reviews/{$kind}/{$owner->uuid}/{$action}", [
            'version' => PriceReviewService::versionOf($owner->fresh()),
            ...$extra,
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function resend(Booking|Mission $owner, array $data = ['valeur_produit' => 30000]): TestResponse
    {
        $path = $owner instanceof Booking ? "bookings/{$owner->uuid}" : "producer/missions/{$owner->uuid}";

        return $this->actingAs($this->producerUser)->post("/api/v1/{$path}/price-review/resubmit", $data, ['Accept' => 'application/json']);
    }

    private function assertExpiresAt(?string $expected, Booking|Mission $owner): void
    {
        $path = $owner instanceof Booking ? "bookings/{$owner->uuid}" : "producer/missions/{$owner->uuid}";
        $this->actingAs($this->producerUser)->getJson("/api/v1/{$path}")->assertOk()->assertJsonPath('data.price_review_expires_at', $expected);
    }

    /** @return \Illuminate\Support\Collection<int, Notification> */
    private function notices(): \Illuminate\Support\Collection
    {
        return Notification::query()->where('type', 'ugc_price_review_expired')->orderBy('id')->get();
    }

    private function assertNoticeCount(int $count): void
    {
        $this->assertCount($count, $this->notices());
        $subjects = ['Votre demande UGC a expiré', 'Votre mission UGC est clôturée'];
        $this->assertCount($count, Mail::queued(UgcPriceReviewMail::class, fn (UgcPriceReviewMail $mail): bool => in_array($mail->subjectText, $subjects, true)));
    }

    private function assertProducerToldOnce(string $url, string $message, string $subject): void
    {
        $notice = $this->notices()->sole();
        $this->assertSame($this->producerUser->id, $notice->user_id);
        $this->assertSame($message, $notice->data['message']);
        $this->assertSame($url, $notice->data['url']);
        $this->assertNoticeCount(1);
        Mail::assertQueued(UgcPriceReviewMail::class, function (UgcPriceReviewMail $mail) use ($message, $subject, $url): bool {
            if ($mail->subjectText !== $subject) {
                return false;
            }
            $mail->assertSeeInHtml($url);

            return $mail->hasTo($this->producerUser->email) && $mail->text === $message && $mail->reason === '';
        });
    }

    private function assertFaceHeardNothing(): void
    {
        $this->assertSame(0, Notification::query()->where('user_id', $this->faceUser->id)->count());
        Mail::assertNotQueued(BookingExpiredMail::class);
        Mail::assertNotQueued(UgcPriceReviewMail::class, fn (UgcPriceReviewMail $mail): bool => $mail->hasTo($this->faceUser->email));
    }

    private function assertNoMoneyMoved(): void
    {
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(0, FinancialEvent::query()->count());
    }
}
