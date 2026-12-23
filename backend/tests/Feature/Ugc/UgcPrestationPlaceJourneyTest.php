<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\FinancialEventType;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\FinancialEvent;
use App\Models\Notification;
use App\Models\UgcSuspension;
use App\Services\PlatformRevenueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DispatchesFedapayWebhooks;
use Tests\Feature\Ugc\Concerns\WalksPrestationPlaces;
use Tests\TestCase;

/**
 * Une place de mission prestation du passage à la fin (#336) : vidéos, délais, retard, argent, et ce que
 * les deux parties lisent en chemin. Tout passe par les routes et les tâches planifiées, temps figé ; les
 * files et les e-mails s'exécutent pour de vrai.
 *
 * Passage le 26 décembre 2026 à 09:20 UTC : vidéo sur place due le 29 à 09:20 (3 jours), avis dû 7 jours
 * après la validation de la vidéo sur place. Place payante : 44 000 payés, 36 000 pour la Face, 8 000 pour WeAct.
 */
class UgcPrestationPlaceJourneyTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use DispatchesFedapayWebhooks;
    use RefreshDatabase;
    use WalksPrestationPlaces;

    /** Mots d'une mission produit ou d'un booking, étrangers à une place prestation. */
    private const string FOREIGN_WORDS = '/produit|unboxing|booking|colis|expédi/iu';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 10:00:00');
        Storage::fake('local');
        Storage::fake('public');
        $this->fakeVideoStorage();
        $this->setUpDisputeParties();
        $this->subscribeFace();
    }

    private function visitedPlace(string $form): Candidature
    {
        $place = $this->confirmedPlace($form);
        $this->travelTo('2026-12-26 09:20:00');
        $this->confirmVisit($place)->assertOk();

        return $place;
    }

    private function runDeadlinesAt(string $moment): void
    {
        $this->travelTo($moment);
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
    }

    /** @return array{producer: int, face: int} */
    private function balances(): array
    {
        return [
            'producer' => (int) $this->producerUser->fresh()->balance,
            'face' => (int) $this->faceUser->fresh()->balance,
        ];
    }

    // ===================================================================
    // Vidéos et argent
    // ===================================================================

    public function test_a_paid_place_pays_the_face_once_when_both_videos_are_validated(): void
    {
        $revenue = app(PlatformRevenueService::class);
        $place = $this->visitedPlace('paid_prestation');
        $contract = $this->signedContract($place);
        // Réglé par le Producteur : 36 000 bloqués pour la Face, rien de versé.
        $this->assertSame(36000, (int) $place->paymentEntry->montant_face_recoit);
        $this->assertSame(EscrowStatus::Locked, $place->paymentEntry->escrow_status);
        $this->assertSame(['producer' => 0, 'face' => 0], $this->balances());

        $this->travelTo('2026-12-27 08:00:00');
        $onSite = $this->sendVideo($place)->assertCreated()
            ->assertJsonPath('data.kind_label', 'Vidéo sur place')
            ->assertJsonPath('data.deadline_at', '2026-12-29T09:20:00+00:00')
            ->json('data.id');
        $this->reviewVideo($onSite)->assertOk();
        $this->assertSame(['producer' => 0, 'face' => 0], $this->balances(), 'rien n’est versé avant l’avis');
        $this->assertNull($contract->fresh()->effective_at);

        $this->travelTo('2026-12-30 10:00:00');
        $avis = $this->sendVideo($place)->assertCreated()
            ->assertJsonPath('data.kind', 'avis')
            // 27 décembre 08:00 UTC + 7 jours.
            ->assertJsonPath('data.deadline_at', '2027-01-03T08:00:00+00:00')
            ->json('data.id');
        $this->reviewVideo($avis)->assertOk();

        $this->assertSame(CandidatureStatus::Completed, $place->fresh()->status);
        $this->assertSame(UgcTunnelStatus::Completed, $this->shipmentOf($place)->tunnel_status);
        $this->assertSame(EscrowStatus::Released, $place->paymentEntry->fresh()->escrow_status);
        // Les droits sur l'image commencent au versement.
        $this->assertSame('2026-12-30 10:00:00', $contract->fresh()->effective_at?->format('Y-m-d H:i:s'));

        // Deuxième clic, puis tâches planifiées bien après toutes les échéances : rien ne bouge.
        $this->reviewVideo($avis);
        $this->runDeadlinesAt('2027-01-20 10:00:00');

        $this->assertSame(['producer' => 0, 'face' => 36000], $this->balances());
        $this->assertDatabaseCount('ugc_suspensions', 0);
        $release = FinancialEvent::query()->where('type', FinancialEventType::EscrowRelease)->sole();
        $this->assertSame(36000, (int) $release->amount);
        // 44 000 payés, 36 000 versés.
        $this->assertSame(8000, $revenue->fromMissions());
    }

    public function test_a_prestation_only_place_completes_without_any_money(): void
    {
        $place = $this->visitedPlace('prestation_only');

        $this->reviewVideo($this->sendVideo($place)->assertCreated()->json('data.id'))->assertOk();
        $this->reviewVideo($this->sendVideo($place)->assertCreated()->json('data.id'))->assertOk();

        $this->assertSame(CandidatureStatus::Completed, $place->fresh()->status);
        $this->assertSame(['producer' => 0, 'face' => 0], $this->balances());
        $this->assertSame(3000, app(PlatformRevenueService::class)->fromMissions());
    }

    // ===================================================================
    // Rappels, retard, suspension, reprise tardive : mêmes réglages qu'un booking prestation
    // ===================================================================

    #[DataProvider('prestationPlaceForms')]
    public function test_the_on_site_video_is_reminded_then_suspended_on_a_3_day_clock(string $form): void
    {
        $place = $this->visitedPlace($form);

        // +29 h, +44 h, +62 h sur 72 h : les trois rappels.
        foreach (['2026-12-27 14:20:00' => 1, '2026-12-28 05:20:00' => 2, '2026-12-28 23:20:00' => 3] as $moment => $level) {
            $this->runDeadlinesAt($moment);
            $this->assertSame($level, $this->shipmentOf($place)->last_notified_threshold);
        }
        $this->runDeadlinesAt('2026-12-29 09:19:59');
        $this->assertSame(UgcTunnelStatus::Received, $this->shipmentOf($place)->tunnel_status);

        // 3 jours pile après le passage.
        $this->runDeadlinesAt('2026-12-29 09:20:00');
        $this->assertSame(UgcTunnelStatus::Suspended, $this->shipmentOf($place)->tunnel_status);
        $this->assertSame('unboxing_deadline_missed', UgcSuspension::query()->sole()->reason->value);
        // Place payante : la part de la Face revient au Producteur, comme sur toute mission UGC.
        $this->assertSame(['producer' => $form === 'paid_prestation' ? 36000 : 0, 'face' => 0], $this->balances());
    }

    public function test_the_review_is_suspended_7_days_after_the_validated_on_site_video(): void
    {
        $place = $this->visitedPlace('prestation_only');
        $this->travelTo('2026-12-27 08:00:00');
        $this->reviewVideo($this->sendVideo($place)->assertCreated()->json('data.id'))->assertOk();

        $this->runDeadlinesAt('2026-12-30 08:00:00');
        $this->assertSame(1, $this->shipmentOf($place)->last_notified_threshold);
        $this->runDeadlinesAt('2027-01-03 07:59:59');
        $this->assertSame(UgcTunnelStatus::AvisPending, $this->shipmentOf($place)->tunnel_status);

        $this->runDeadlinesAt('2027-01-03 08:00:00');
        $this->assertSame(UgcTunnelStatus::Suspended, $this->shipmentOf($place)->tunnel_status);
        $this->assertSame('avis_deadline_missed', UgcSuspension::query()->sole()->reason->value);
    }

    public function test_a_suspended_face_finishes_a_paid_place_late_without_being_paid(): void
    {
        $place = $this->visitedPlace('paid_prestation');
        $this->runDeadlinesAt('2026-12-29 09:20:00');

        $this->finishLate($place);

        $this->assertSame(CandidatureStatus::Completed, $place->fresh()->status);
        $this->assertNotNull(UgcSuspension::query()->sole()->reactivated_at);
        $this->assertSame(['producer' => 36000, 'face' => 0], $this->balances());
        $this->assertSame(0, FinancialEvent::query()->where('type', FinancialEventType::EscrowRelease)->count());
        $this->assertSame(8000, app(PlatformRevenueService::class)->fromMissions());
    }

    /** Suspendue le 29 décembre, elle reprend le 30 et envoie les deux vidéos. */
    private function finishLate(Candidature $place): void
    {
        $this->travelTo('2026-12-30 10:00:00');
        $this->actingAs($this->faceUser)->postJson('/api/v1/face/ugc/suspension/resume')->assertOk();
        $this->assertSame(UgcTunnelStatus::Received, $this->shipmentOf($place)->tunnel_status);
        $this->reviewVideo($this->sendVideo($place)->assertCreated()->json('data.id'))->assertOk();
        $this->reviewVideo($this->sendVideo($place)->assertCreated()->json('data.id'))->assertOk();
    }

    // ===================================================================
    // Aucun mot de produit ni de booking, de la confirmation de la place à la fin
    // ===================================================================

    #[DataProvider('prestationPlaceForms')]
    public function test_nothing_read_on_the_way_speaks_of_a_product_or_a_booking(string $form): void
    {
        $place = $this->visitedPlace($form);
        // Les trois rappels de la vidéo sur place.
        foreach (['2026-12-27 14:20:00', '2026-12-28 05:20:00', '2026-12-28 23:20:00'] as $moment) {
            $this->runDeadlinesAt($moment);
        }
        $note = ['review_note' => 'On ne voit pas la cabine au début de la vidéo.'];
        $this->reviewVideo($this->sendVideo($place)->assertCreated()->json('data.id'), 'request-retouche', $note)->assertOk();
        $this->reviewVideo($this->sendVideo($place)->assertCreated()->json('data.id'), 'reject', $note)->assertOk();
        $this->reviewVideo($this->sendVideo($place)->assertCreated()->json('data.id'))->assertOk();
        // Ceux de l'avis, dû 7 jours après : +3, +5 et +6 jours et demi.
        foreach (['2026-12-31 23:20:00' => 1, '2027-01-02 23:20:00' => 2, '2027-01-04 11:20:00' => 3] as $moment => $level) {
            $this->runDeadlinesAt($moment);
            $this->assertSame($level, $this->shipmentOf($place)->last_notified_threshold);
        }
        $this->reviewVideo($this->sendVideo($place)->assertCreated()->json('data.id'))->assertOk();

        $this->assertReadTypes([
            'ugc_deal_accepted', 'ugc_visit_confirmed', 'ugc_deliverable_deadline_approaching', 'ugc_deliverable_uploaded',
            'ugc_deliverable_retouche_requested', 'ugc_deliverable_rejected', 'ugc_deliverable_validated',
        ]);
        $this->assertSame(6, Notification::query()->where('type', 'ugc_deliverable_deadline_approaching')->count());
        $this->assertReadEmails([
            'Votre deal UGC est accepté : fixez le passage de la Face',
            'Aïcha Dossou a confirmé son passage',
            'Pensez à déposer votre vidéo UGC ⏳',
            'Une nouvelle vidéo UGC à valider',
            'Retouche demandée sur votre livrable',
            'Votre livrable a été refusé',
            'Votre livrable est validé ✅',
            ...($form === 'paid_prestation' ? ['La mission « Appel UGC : soin visage éclat » est terminée : votre portefeuille a été crédité'] : []),
        ]);
        $this->assertNothingSpeaksOfAProductOrABooking();
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_nothing_read_after_a_missed_deadline_speaks_of_a_product_or_a_booking(string $form): void
    {
        $place = $this->visitedPlace($form);
        $this->runDeadlinesAt('2026-12-29 09:20:00');
        $this->assertSuspensionScreenSpeaksOfThePrestation();
        $this->finishLate($place);

        $this->assertReadTypes(['ugc_video_not_delivered', 'ugc_account_suspended', 'ugc_account_reactivated']);
        $this->assertNothingSpeaksOfAProductOrABooking();
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_a_place_never_resumed_is_freed_after_7_days_and_no_money_moves_twice(string $form): void
    {
        $place = $this->visitedPlace($form);
        $this->runDeadlinesAt('2026-12-29 09:20:00');
        $returned = $this->balances();

        $this->travelTo('2027-01-05 09:20:01');
        $this->artisan('ugc:enforce-suspensions')->assertSuccessful();
        $this->artisan('ugc:enforce-suspensions')->assertSuccessful();

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertNotNull(UgcSuspension::query()->sole()->reactivated_at);
        $this->assertSame(['producer' => $form === 'paid_prestation' ? 36000 : 0, 'face' => 0], $returned);
        $this->assertSame($returned, $this->balances());
        $this->assertNothingSpeaksOfAProductOrABooking();
    }

    private function assertSuspensionScreenSpeaksOfThePrestation(): void
    {
        $screen = $this->actingAs($this->faceUser)->getJson('/api/v1/face/ugc/suspension')->assertOk()->json();
        $texts = array_filter(Arr::flatten($screen), is_string(...));
        $codes = ['unboxing_deadline_missed', 'unboxing'];
        foreach (array_diff($texts, $codes) as $text) {
            $this->assertDoesNotMatchRegularExpression(self::FOREIGN_WORDS, $text);
        }
    }

    /** @param  list<string>  $subjects */
    private function assertReadEmails(array $subjects): void
    {
        $sent = $this->sentEmails()->map(fn (Email $email): ?string => $email->getSubject())->unique()->all();
        $this->assertSame([], array_values(array_diff($subjects, $sent)), 'e-mails jamais envoyés');
    }

    /** @return Collection<int, Email> */
    private function sentEmails(): Collection
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn (SentMessage $sent) => $sent->getOriginalMessage());
    }

    /** @param  list<string>  $types */
    private function assertReadTypes(array $types): void
    {
        $this->assertSame([], array_values(array_diff($types, Notification::query()->pluck('type')->unique()->all())), 'notifications jamais envoyées');
    }

    private function assertNothingSpeaksOfAProductOrABooking(): void
    {
        $read = [];
        foreach (Notification::query()->get() as $notification) {
            $read[] = "notification {$notification->type} : ".data_get($notification->data, 'message').' '.data_get($notification->data, 'title').' '.data_get($notification->data, 'url');
        }
        foreach ($this->sentEmails() as $email) {
            $html = html_entity_decode((string) $email->getHtmlBody());
            $read[] = "e-mail {$email->getSubject()} : ".strip_tags((string) preg_replace('/<style.*?<\/style>/s', '', $html));
            $this->assertStringNotContainsString('/bookings/', $html, (string) $email->getSubject());
        }

        foreach ($read as $text) {
            $this->assertDoesNotMatchRegularExpression(self::FOREIGN_WORDS, $text);
        }
    }
}
