<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\MissionStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Events\ProductReceived;
use App\Events\UgcDisputeResolved;
use App\Events\UgcDisputeWithdrawn;
use App\Mail\UgcDisputeMail;
use App\Mail\UgcProductReceivedFaceMail;
use App\Mail\UgcProductReceivedMail;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Notification;
use App\Models\ProductPhoto;
use App\Models\UgcDispute;
use App\Models\UgcSuspension;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Produit non reçu (#271) : la Face confirme finalement la réception. Son signalement se ferme en
 * « retiré », et la course avec la décision de l'admin n'a qu'un gagnant.
 */
class UgcNotReceivedLateConfirmationTest extends TestCase
{
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Storage::fake('local');
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
    }

    #[DataProvider('ugcDealForms')]
    public function test_confirming_the_reception_withdraws_the_report(string $form): void
    {
        Event::fake([UgcDisputeWithdrawn::class, UgcDisputeResolved::class, ProductReceived::class]);
        $deal = $this->makeShippedDeal($form);
        $dispute = $this->report($deal);

        $this->confirm($deal)->assertOk();

        $this->assertDatabaseHas('ugc_disputes', [
            'id' => $dispute->id,
            'status' => 'withdrawn',
            'withdrawn_at' => now(),
            'resolved_at' => null,
            'outcome' => null,
            'refunded_amount' => null,
        ]);
        $shipment = $deal->shipment()->first();
        $this->assertSame(UgcTunnelStatus::Received, $shipment->tunnel_status);
        $this->assertTrue(now()->equalTo($shipment->recu_le));
        $this->assertSame(1, $shipment->receptionPhotos()->count());
        Event::assertDispatchedTimes(UgcDisputeWithdrawn::class, 1);
        Event::assertDispatched(UgcDisputeWithdrawn::class, fn (UgcDisputeWithdrawn $e): bool => $e->dispute->is($dispute));
        Event::assertNotDispatched(UgcDisputeResolved::class);
        Event::assertDispatchedTimes(ProductReceived::class, 1);
        $this->assertSame([], $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')->assertOk()->json('data'));
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function wrongPhotoCounts(): array
    {
        return ['aucune photo' => [0], 'trois photos' => [3]];
    }

    #[DataProvider('wrongPhotoCounts')]
    public function test_the_photos_stay_required_and_the_report_stays_open_without_them(int $photos): void
    {
        $deal = $this->makeShippedDeal('paid_booking');
        $dispute = $this->report($deal);

        $this->confirm($deal, $photos)->assertUnprocessable()->assertJsonValidationErrors(['reception_photos']);

        $this->assertNothingConfirmed($deal, $dispute);
    }

    /** Le Producteur garde son droit : ses 72 h partent de cette confirmation, pas du signalement. */
    #[DataProvider('ugcDealForms')]
    public function test_the_producer_can_contest_for_72_hours_from_the_confirmation(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $this->report($deal);
        $this->travel(5)->days();
        $this->confirm($deal)->assertOk();
        $segment = $deal instanceof Booking ? 'bookings' : 'candidatures';
        $contest = fn (): TestResponse => $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/{$segment}/{$deal->uuid}/disputes", ['reason' => 'other', 'message' => 'Bocal cassé.']);

        $this->travel(72 * 3600 + 1)->seconds();
        $contest()->assertUnprocessable()->assertJsonPath('error.blocked_reason', 'window_expired');

        $this->travel(-1)->seconds();
        $contest()->assertCreated();
    }

    /** Le message de fermeture dit aussi de vérifier les photos : pas de second message « produit reçu ». */
    #[DataProvider('ugcDealForms')]
    public function test_the_producer_is_told_once_that_the_product_arrived(string $form): void
    {
        Mail::fake();
        $reported = $this->makeShippedDeal($form);
        $this->report($reported);
        $this->confirm($reported)->assertOk();

        $this->assertSame(['ugc_dispute_withdrawn'], $this->producerNotifications());
        Mail::assertQueued(UgcDisputeMail::class, 1);
        Mail::assertNotQueued(UgcProductReceivedMail::class);
        Mail::assertQueued(UgcProductReceivedFaceMail::class, 1);

        $this->confirm($this->makeShippedDeal($form))->assertOk();
        $this->assertSame(['ugc_dispute_withdrawn', 'ugc_product_received'], $this->producerNotifications());
        Mail::assertQueued(UgcProductReceivedMail::class, 1);
    }

    public function test_another_open_dispute_is_not_withdrawn(): void
    {
        $other = $this->report($this->makeShippedDeal('paid_booking'));
        $deal = $this->makeShippedDeal('paid_booking');

        $this->confirm($deal)->assertOk();

        $this->assertSame(UgcDisputeStatus::Open, $other->fresh()->status);
    }

    // --- Rien à moitié ---

    /**
     * @return array<string, array{0: class-string<Model>}>
     */
    public static function failingWrites(): array
    {
        return ['photo' => [ProductPhoto::class], 'litige' => [UgcDispute::class]];
    }

    /**
     * @param  class-string<Model>  $failing
     */
    #[DataProvider('failingWrites')]
    public function test_a_failed_write_leaves_the_report_open_and_the_product_not_received(string $failing): void
    {
        $deal = $this->makeShippedDeal('paid_booking');
        $dispute = $this->report($deal);
        Event::fake([UgcDisputeWithdrawn::class, ProductReceived::class]);
        $broken = true;
        $failing::saving(function () use (&$broken): void {
            if ($broken) {
                throw new \RuntimeException('Base indisponible');
            }
        });

        $this->confirm($deal)->assertInternalServerError();

        $this->assertNothingConfirmed($deal, $dispute);
        Event::assertNotDispatched(UgcDisputeWithdrawn::class);
        Event::assertNotDispatched(ProductReceived::class);

        $broken = false;
        $this->confirm($deal)->assertOk();
        $this->assertSame(UgcDisputeStatus::Withdrawn, $dispute->fresh()->status);
    }

    public function test_a_failing_listener_cancels_neither_the_confirmation_nor_its_messages(): void
    {
        $deal = $this->makeShippedDeal('paid_booking');
        $dispute = $this->report($deal);
        Event::fake([ProductReceived::class]);
        Event::listen(UgcDisputeWithdrawn::class, function () use ($dispute): void {
            $this->assertSame(UgcDisputeStatus::Withdrawn, $dispute->fresh()->status);
            throw new \RuntimeException('Serveur d\'envoi indisponible');
        });

        $this->confirm($deal)->assertOk();

        $this->assertSame(UgcDisputeStatus::Withdrawn, $dispute->fresh()->status);
        Event::assertDispatchedTimes(ProductReceived::class, 1);
    }

    // --- Course avec la décision de l'admin ---

    #[DataProvider('ugcDealForms')]
    public function test_the_admin_arriving_after_the_confirmation_is_told_so(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $dispute = $this->report($deal);
        $refund = $this->option('favor_face')['refund_amount'];
        $this->confirm($deal)->assertOk();
        $before = $this->moneyAndStates($deal);

        foreach (['favor_producer' => 0, 'favor_face' => $refund] as $outcome => $expected) {
            $this->resolve($dispute, $expected, $outcome)
                ->assertConflict()
                ->assertJsonPath('error.code', 'CONFLICT')
                ->assertJsonPath('error.message', "La Face a confirmé la réception du produit\u{00A0}: ce litige est fermé. Votre décision n'a pas été enregistrée.")
                ->assertJsonPath('error.dispute.status', 'withdrawn');
        }

        $this->assertSame($before, $this->moneyAndStates($deal));
        $this->assertBalances(producer: 0, face: 0);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function decisionsBeforeTheConfirmation(): array
    {
        $recorded = 'Un administrateur a déjà enregistré la réception de ce produit. Vos photos n\'ont pas été ajoutées.';
        $closed = "Ce deal est clos par un litige\u{00A0}: la réception ne peut plus être confirmée.";

        return [
            'booking, raison au Producteur' => ['paid_booking', 'favor_producer', 'ALREADY_RECEIVED', $recorded],
            'mission, raison au Producteur' => ['product_mission', 'favor_producer', 'ALREADY_RECEIVED', $recorded],
            'booking, raison à la Face' => ['product_booking', 'favor_face', 'INVALID_STATUS', $closed],
            'mission, raison à la Face' => ['paid_mission', 'favor_face', 'INVALID_STATUS', $closed],
        ];
    }

    #[DataProvider('decisionsBeforeTheConfirmation')]
    public function test_the_face_arriving_after_the_decision_is_told_so(string $form, string $outcome, string $code, string $message): void
    {
        $deal = $this->makeShippedDeal($form);
        $dispute = $this->decide($deal, UgcDisputeType::ProductNotReceived, $outcome);
        $before = $this->moneyAndStates($deal);

        $this->confirm($deal)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', $code)
            ->assertJsonPath('error.message', $message);

        $this->assertSame($before, $this->moneyAndStates($deal));
        $this->assertSame(UgcDisputeStatus::Resolved, $dispute->fresh()->status);
        $this->assertDatabaseCount('product_photos', 0);
    }

    /** Le même verrou, pris en premier des deux côtés : envoi, puis litige. */
    public function test_the_confirmation_and_the_decision_lock_the_shipment_then_the_dispute(): void
    {
        $confirmed = $this->makeShippedDeal('paid_booking');
        $this->report($confirmed);
        $decided = $this->makeShippedDeal('paid_booking');
        $dispute = $this->report($decided);

        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            if (str_contains($query->sql, 'for update') && preg_match('/from `(\w+)`/', $query->sql, $table) === 1) {
                $locks[] = $table[1];
            }
        });
        $this->confirm($confirmed)->assertOk();
        $this->assertSame(['shipments', 'ugc_disputes'], array_slice($locks, 0, 2));

        $locks = [];
        $this->resolve($dispute, 0)->assertOk();
        $this->assertSame(['shipments', 'ugc_disputes', 'bookings'], array_slice($locks, 0, 3));
    }

    // --- Sans litige ---

    /** Le délai de 7 jours ouvre un droit, il ne déclenche rien. */
    #[DataProvider('ugcDealForms')]
    public function test_without_a_report_a_shipment_stays_shipped_whatever_the_time(string $form): void
    {
        $deal = $this->makeShippedDeal($form, ['shipped_at' => now()]);
        $before = $this->moneyAndStates($deal);

        foreach ([7, 1, 60] as $days) {
            $this->travel($days)->days();
            foreach ([
                'ugc:process-deadlines',
                'ugc:enforce-suspensions',
                'ugc:expire-unaccepted-deals',
                'ugc:expire-unreconfirmed-candidatures',
                'bookings:backfill-cancelled-wallet-refunds',
                'bookings:settle-disputes',
            ] as $command) {
                $this->artisan($command)->assertSuccessful();
            }
        }

        $this->assertSame($before, $this->moneyAndStates($deal));
        $this->assertDatabaseCount('ugc_disputes', 0);
        $this->assertDatabaseCount('ugc_suspensions', 0);
        $this->confirm($deal)->assertOk();
    }

    /** Signalement ouvert : le deal attend l'admin, aucune commande ne le règle à sa place. */
    #[DataProvider('ugcDealForms')]
    public function test_an_open_report_waits_for_the_admin_whatever_the_time(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $dispute = $this->report($deal);
        $before = $this->moneyAndStates($deal);

        $this->travel(60)->days();
        foreach (['ugc:process-deadlines', 'ugc:enforce-suspensions', 'ugc:expire-unaccepted-deals', 'ugc:expire-unreconfirmed-candidatures', 'missions:complete-finished-ugc'] as $command) {
            $this->artisan($command)->assertSuccessful();
        }

        $this->assertSame($before, $this->moneyAndStates($deal));
        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertSame(0, UgcSuspension::query()->count());
    }

    /** Aucun geste des deux parties ne ferme un deal dont le signalement attend une décision. */
    #[DataProvider('ugcDealForms')]
    public function test_no_gesture_of_the_parties_ends_a_deal_under_report(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        if ($deal instanceof Candidature) {
            $deal->mission->update(['nombre_faces_voulu' => 1, 'status' => MissionStatus::Closed]);
        }
        $dispute = $this->report($deal);
        $before = $this->moneyAndStates($deal);

        $gestures = $deal instanceof Booking
            ? [
                [$this->producerUser, 'post', "/api/v1/bookings/{$deal->uuid}/cancel", 403],
                [$this->faceUser, 'post', "/api/v1/bookings/{$deal->uuid}/cancel", 403],
                [$this->faceUser, 'post', "/api/v1/bookings/{$deal->uuid}/refuse", 403],
                [$this->producerUser, 'post', "/api/v1/bookings/{$deal->uuid}/confirm", 403],
                [$this->faceUser, 'post', "/api/v1/bookings/{$deal->uuid}/confirm", 403],
            ]
            : [
                [$this->producerUser, 'delete', "/api/v1/producer/missions/{$deal->mission->uuid}", 422],
                [$this->producerUser, 'post', "/api/v1/producer/missions/{$deal->mission->uuid}/complete", 422],
                [$this->producerUser, 'post', "/api/v1/producer/candidatures/{$deal->uuid}/release", 400],
                [$this->producerUser, 'post', "/api/v1/producer/candidatures/{$deal->uuid}/reject", 400],
                [$this->faceUser, 'post', "/api/v1/face/candidatures/{$deal->uuid}/cancel", 400],
            ];
        foreach ($gestures as [$user, $method, $url, $status]) {
            $response = $this->actingAs($user)->json($method, $url, [
                'cancellation_reason' => 'other',
                'custom_cancellation_reason' => 'Le colis est perdu depuis une semaine.',
            ]);
            $this->assertSame($status, $response->status(), "{$method} {$url}");
        }

        $this->assertSame($before, $this->moneyAndStates($deal));
        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
    }

    /**
     * @return list<string>
     */
    private function producerNotifications(): array
    {
        return Notification::query()->where('user_id', $this->producerUser->id)->orderBy('id')->pluck('type')->all();
    }

    private function report(Booking|Candidature $deal): UgcDispute
    {
        return $this->makeDispute($deal, UgcDisputeType::ProductNotReceived);
    }

    private function confirm(Booking|Candidature $deal, int $photos = 1): TestResponse
    {
        return $this->actingAs($this->faceUser)->post(
            "/api/v1/face/shipments/{$deal->shipment()->first()->uuid}/confirm-receipt",
            ['reception_photos' => array_map(fn (int $i) => UploadedFile::fake()->image("photo-{$i}.jpg"), $photos === 0 ? [] : range(1, $photos))],
            ['Accept' => 'application/json'],
        );
    }

    private function assertNothingConfirmed(Booking|Candidature $deal, UgcDispute $dispute): void
    {
        $shipment = $deal->shipment()->first();
        $this->assertSame(UgcTunnelStatus::Shipped, $shipment->tunnel_status);
        $this->assertNull($shipment->recu_le);
        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertNull($dispute->fresh()->withdrawn_at);
        $this->assertDatabaseCount('product_photos', 0);
    }
}
