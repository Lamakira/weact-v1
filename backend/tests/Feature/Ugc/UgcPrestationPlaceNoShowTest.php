<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\FinancialEventType;
use App\Enums\MissionStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcSuspensionReason;
use App\Enums\UgcTunnelStatus;
use App\Enums\WalletCreditMotif;
use App\Mail\UgcVisitMissedMail;
use App\Mail\WalletCreditedMail;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\FinancialEvent;
use App\Models\Notification;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Account\DeletedNameInNotifications;
use App\Services\PlatformRevenueService;
use App\Services\Ugc\UgcSuspensionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ImageContract\Concerns\BuildsImageContracts;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Mission prestation, la Face ne vient pas (#338) : 48 h après la fin de la période de validité, sans
 * passage confirmé ni litige ouvert, la tâche des délais clôt la place, suspend la Face 7 jours et rend au
 * Producteur tout ce qu'il a payé pour elle. Prestation seule : aucun argent ne bouge (#339 s'en charge).
 *
 * Période du 24 décembre 2026 au 5 janvier 2027. Le Bénin vit à UTC+1 : elle finit le 5 janvier à 23:00 UTC,
 * et la place se clôt le 7 janvier 2027 à 23:00 UTC, soit le 8 janvier à minuit au Bénin.
 */
class UgcPrestationPlaceNoShowTest extends TestCase
{
    use BuildsImageContracts;
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const LAST_SECOND_BEFORE = '2027-01-07 22:59:59';

    private const AT_HOME = ['prestation_location' => 'at_face_home', 'prestation_address' => null];

    private const THRESHOLD = '2027-01-07 23:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 10:00:00');
        Storage::fake('local');
        Storage::fake('public');
        Queue::fake();
        Mail::fake();
        $this->setUpDisputeParties();
    }

    // ---------------------------------------------------------------- La place est close

    #[DataProvider('prestationPlaceForms')]
    public function test_a_place_without_a_visit_is_closed_48_hours_after_the_period(string $form): void
    {
        $place = $this->makePrestationPlace($form, $this->producer, $this->face);
        $contract = $this->makeCandidatureContract($place);

        $this->travelTo(self::LAST_SECOND_BEFORE);
        $this->processDeadlines();
        $this->assertNothingHappened($place);

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertSame(UgcTunnelStatus::AwaitingVisit, $place->shipment()->sole()->tunnel_status);
        $this->assertNotNull($contract->fresh()->voided_at);
        $this->assertNull($contract->fresh()->effective_at);

        $suspension = UgcSuspension::query()->sole();
        $this->assertSame($this->face->id, $suspension->face_id);
        $this->assertSame($place->shipment()->sole()->id, $suspension->shipment_id);
        $this->assertSame(UgcSuspensionReason::VisitNotConfirmed, $suspension->reason);
        $this->assertSame('2027-01-07 23:00:00', $suspension->suspended_at->format('Y-m-d H:i:s'));

        // Levée automatique 7 jours après, par la règle existante ; la place reste close.
        $this->travelTo('2027-01-14 23:00:00');
        $this->artisan('ugc:enforce-suspensions')->assertSuccessful();
        $this->assertSame('2027-01-14 23:00:00', $suspension->fresh()->reactivated_at?->format('Y-m-d H:i:s'));
        $this->processDeadlines();
        $this->assertSame(1, UgcSuspension::query()->count());
    }

    /** Payé 44 000 : séquestre de 36 000 et 8 000 pour WeAct. Tout est rendu, une seule fois. */
    public function test_a_paid_place_gives_back_everything_the_producer_paid(): void
    {
        $place = $this->makePrestationPlace('paid_prestation', $this->producer, $this->face);
        $this->assertSame(8000, app(PlatformRevenueService::class)->fromMissions());

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $credit = WalletTransaction::query()->sole();
        $this->assertSame(
            [$this->producerUser->id, 44000, "Remboursement sur votre portefeuille WeAct\u{00A0}: la Face n'est pas venue"],
            [$credit->user_id, (int) $credit->amount, $credit->description],
        );
        $this->assertSame(44000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, (int) $this->faceUser->fresh()->balance);
        $this->assertSame([44000], FinancialEvent::query()->where('type', FinancialEventType::Refund->value)
            ->pluck('amount')->map(fn ($amount) => (int) $amount)->all());
        $this->assertSame(0, app(PlatformRevenueService::class)->fromMissions());
        $this->assertSame(EscrowStatus::Refunded, $place->paymentEntry()->sole()->escrow_status);

        $before = $this->everything();
        $this->processDeadlines();
        $this->assertSame($before, $this->everything());
    }

    /** La commission de publication ne se règle pas ici : elle dépend de toute la mission (#339). */
    public function test_a_prestation_only_place_moves_no_money(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertNull($place->mission->fresh()->commission_refund_requested_at);
        $this->assertNull($place->mission->fresh()->commission_refunded_at);
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(0, FinancialEvent::query()->count());
    }

    // ---------------------------------------------------------------- Ce qui n'est pas une absence

    #[DataProvider('prestationPlaceForms')]
    public function test_an_open_dispute_holds_the_place_until_it_ends(string $form): void
    {
        $place = $this->makePrestationPlace($form, $this->producer, $this->face);
        $this->travelTo(self::THRESHOLD);
        $dispute = $this->makeDispute($place, UgcDisputeType::PrestationNotProvided);

        $this->processDeadlines();
        $this->assertNothingHappened($place);

        $dispute->update(['status' => UgcDisputeStatus::Withdrawn, 'withdrawn_at' => now()]);
        $this->processDeadlines();
        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
    }

    public function test_a_confirmed_visit_keeps_the_place(): void
    {
        $place = $this->makeVisitedPrestationPlace('paid_prestation', $this->producer, $this->face, ['recu_le' => '2027-01-05 12:00:00']);

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertNothingHappened($place);
    }

    /** @return array<string, array{0: \Closure(self, Candidature): mixed}> */
    public static function whatWinsOnceThePlaceIsSelected(): array
    {
        return [
            'passage confirmé' => [fn (self $t, Candidature $place) => $place->shipment()->update(['tunnel_status' => UgcTunnelStatus::Received, 'recu_le' => '2027-01-05 12:00:00'])],
            'litige ouvert' => [fn (self $t, Candidature $place) => $t->makeDispute($place, UgcDisputeType::PrestationNotProvided)],
            'place renoncée' => [fn (self $t, Candidature $place) => Candidature::query()->whereKey($place->id)->update(['status' => CandidatureStatus::Cancelled])],
        ];
    }

    /** Arrivé entre la sélection de la tâche et le verrou : la règle est relue. */
    #[DataProvider('whatWinsOnceThePlaceIsSelected')]
    public function test_what_happened_after_the_selection_wins(\Closure $happens): void
    {
        $place = $this->makePrestationPlace('paid_prestation', $this->producer, $this->face);
        $this->travelTo(self::THRESHOLD);
        $selected = app(UgcSuspensionService::class)->noShowPrestationShipments()->sole();
        $this->assertTrue($selected->owner->is($place));
        $happens($this, $place);
        $before = $this->everything();

        $this->assertFalse(app(UgcSuspensionService::class)->closeNoShowPrestation($selected));

        $this->assertSame($before, $this->everything());
        $this->assertSame(0, UgcSuspension::query()->count());
    }

    /** @return array<string, array{0: CandidatureStatus}> */
    public static function placesTheFaceDoesNotHold(): array
    {
        return [
            'renoncée ou libérée' => [CandidatureStatus::Cancelled],
            'jamais confirmée' => [CandidatureStatus::Accepted],
            'terminée' => [CandidatureStatus::Completed],
        ];
    }

    #[DataProvider('placesTheFaceDoesNotHold')]
    public function test_a_place_the_face_does_not_hold_never_suspends_her(CandidatureStatus $status): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $place->update(['status' => $status]);

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertSame($status, $place->fresh()->status);
        $this->assertSame(0, UgcSuspension::query()->count());
    }

    /** Même forme impossible que pour un booking : la règle ne lit que les prestations. */
    public function test_a_product_place_is_never_concerned(): void
    {
        $place = $this->makePrestationPlace('paid_prestation', $this->producer, $this->face, [], ['ugc_nature' => 'product']);

        $this->travelTo('2027-02-01 10:00:00');
        $this->processDeadlines();

        $this->assertNothingHappened($place);
    }

    /**
     * Compte supprimé sans que sa place ait pu être libérée : elle l'est ici, sans absence ni suspension.
     */
    #[DataProvider('deletedParties')]
    public function test_a_deleted_account_is_never_an_absence(string $party): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $deleted = $party === 'face' ? $this->faceUser : $this->producerUser;
        $deleted->update(['email' => User::anonymizedEmailFor($deleted->id)]);

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertSame(0, UgcSuspension::query()->count());
        $messages = Notification::query()->pluck('data')->map(fn (array $data) => $data['message'])->implode(' | ');
        $this->assertStringNotContainsStringIgnoringCase('suspend', $messages);
        $this->assertStringNotContainsString('passage', $messages);
        $this->assertStringContainsString($party === 'face' ? "n'est plus disponible" : "Aucune sanction ne s'applique à votre compte.", $messages);

        $before = $this->everything();
        $this->processDeadlines();
        $this->assertSame($before, $this->everything());
    }

    /**
     * Mission payante, compte supprimé : la règle de la suppression, pas celle de l'absence. Le séquestre de
     * 36 000 revient au Producteur, WeAct garde ses 8 000, personne n'est suspendu.
     */
    #[DataProvider('deletedParties')]
    public function test_a_deleted_account_gives_back_the_escrow_only_on_a_paid_mission(string $party): void
    {
        $place = $this->makePrestationPlace('paid_prestation', $this->producer, $this->face);
        $deleted = $party === 'face' ? $this->faceUser : $this->producerUser;
        $deleted->update(['email' => User::anonymizedEmailFor($deleted->id)]);

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertSame(0, UgcSuspension::query()->count());
        $this->assertSame(36000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, (int) $this->faceUser->fresh()->balance);
        $this->assertSame([36000], FinancialEvent::query()->where('type', FinancialEventType::Refund->value)
            ->pluck('amount')->map(fn ($amount) => (int) $amount)->all());
        $this->assertSame(8000, app(PlatformRevenueService::class)->fromMissions());

        $before = $this->everything();
        $this->processDeadlines();
        $this->assertSame($before, $this->everything());
    }

    /** @return array<string, array{0: string}> */
    public static function deletedParties(): array
    {
        return ['Face' => ['face'], 'Producteur' => ['producer']];
    }

    // ---------------------------------------------------------------- Plusieurs places

    public function test_a_place_that_fails_does_not_stop_the_others(): void
    {
        $failing = $this->makePrestationPlace('paid_prestation', $this->producer, $this->face);
        $other = $this->addPrestationPlace($failing->mission, $this->otherFace());
        $broken = true;
        UgcSuspension::creating(function (UgcSuspension $suspension) use (&$broken): void {
            if ($broken && $suspension->face_id === $this->face->id) {
                throw new \RuntimeException('Panne');
            }
        });

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertSame(CandidatureStatus::Confirmed, $failing->fresh()->status);
        $this->assertSame(CandidatureStatus::Cancelled, $other->fresh()->status);
        $this->assertSame(44000, (int) $this->producerUser->fresh()->balance);

        // Réparée, elle se clôt au passage suivant ; l'autre n'est pas créditée une deuxième fois.
        $broken = false;
        $this->processDeadlines();
        $this->assertSame(CandidatureStatus::Cancelled, $failing->fresh()->status);
        $this->assertSame(88000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(2, UgcSuspension::query()->count());
    }

    /**
     * Le séquestre ne peut pas être rendu (compte Producteur introuvable) : rien ne change, la Face n'est pas
     * suspendue et l'équipe est alertée. Réparé, le passage suivant rend les 44 000, une seule fois.
     */
    public function test_a_place_whose_money_cannot_be_returned_is_neither_closed_nor_sanctioned(): void
    {
        $place = $this->makePrestationPlace('paid_prestation', $this->producer, $this->face);
        $before = $this->everything();
        Log::spy();
        $this->producerUser->update(['userable_id' => 0]);

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertSame($before, $this->everything());
        $this->assertSame(EscrowStatus::Locked, $place->paymentEntry()->sole()->escrow_status);
        $this->assertSame(0, UgcSuspension::query()->count());
        Log::shouldHaveReceived('critical')->once();

        $this->producerUser->update(['userable_id' => $this->producer->id]);
        $this->processDeadlines();
        $this->processDeadlines();

        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
        $this->assertSame([44000], WalletTransaction::query()->pluck('amount')->map(intval(...))->all());
        $this->assertSame(44000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(0, app(PlatformRevenueService::class)->fromMissions());
        $this->assertSame(1, UgcSuspension::query()->count());
    }

    /** Même règle pour une vidéo en retard : pas de suspension tant que le séquestre reste bloqué. */
    public function test_a_late_video_never_suspends_her_while_the_escrow_stays_locked(): void
    {
        $place = $this->makeVisitedPrestationPlace('paid_prestation', $this->producer, $this->face);
        Log::spy();
        $this->producerUser->update(['userable_id' => 0]);

        $this->travelTo('2027-01-20 10:00:00');
        $this->processDeadlines();

        $this->assertSame(UgcTunnelStatus::Received, $place->shipment()->sole()->tunnel_status);
        $this->assertSame(EscrowStatus::Locked, $place->paymentEntry()->sole()->escrow_status);
        $this->assertSame(0, UgcSuspension::query()->count());
        Log::shouldHaveReceived('critical')->once();

        $this->producerUser->update(['userable_id' => $this->producer->id]);
        $this->processDeadlines();
        $this->processDeadlines();

        $this->assertSame(UgcTunnelStatus::Suspended, $place->shipment()->sole()->tunnel_status);
        $this->assertSame([36000], WalletTransaction::query()->pluck('amount')->map(intval(...))->all());
        $this->assertSame(1, UgcSuspension::query()->count());
    }

    /** Une seule suspension active par Face, même pour deux places manquées le même jour. */
    public function test_a_face_missing_two_places_is_suspended_once(): void
    {
        $first = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $second = $this->makePrestationPlace('paid_prestation', $this->producer, $this->face);

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertSame([CandidatureStatus::Cancelled, CandidatureStatus::Cancelled], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertSame(1, UgcSuspension::query()->count());
        $this->assertSame(44000, (int) $this->producerUser->fresh()->balance);
    }

    /** Comme pour toute suspension UGC. */
    public function test_her_pending_ugc_applications_are_withdrawn(): void
    {
        $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $pending = Candidature::factory()->create([
            'mission_id' => $this->makePrestationMission('prestation_only', $this->producer, [
                'date_limite_candidature' => '2027-01-20', 'validity_starts_on' => '2027-01-12', 'validity_ends_on' => '2027-01-30',
            ])->id,
            'face_id' => $this->face->id,
            'status' => CandidatureStatus::Pending,
        ]);

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertSame(CandidatureStatus::Cancelled, $pending->fresh()->status);
    }

    // ---------------------------------------------------------------- Les deux parties sont prévenues

    /** Le Producteur lit un message neutre ; aucun remboursement n'est annoncé quand rien n'a été rendu. */
    public function test_the_producer_reads_a_neutral_notice_without_any_refund_on_a_prestation_only_mission(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $text = "Aïcha Dossou n'a pas confirmé de passage avant la fin de la période. Sa place est fermée.";
        $notice = Notification::query()->where('user_id', $this->producerUser->id)->sole();
        $this->assertSame('ugc_place_closed_no_visit', $notice->type);
        $this->assertSame($text, $notice->data['message']);
        $this->assertSame("/producer/missions/{$place->mission->uuid}?tab=candidatures", $notice->data['url']);
        $this->assertStringNotContainsStringIgnoringCase('susp', (string) json_encode($notice->data));

        Mail::assertNotQueued(WalletCreditedMail::class);
        Mail::assertQueued(UgcVisitMissedMail::class, function (UgcVisitMissedMail $mail) use ($text): bool {
            if (! $mail->hasTo($this->producerUser->email)) {
                return false;
            }
            $mail->assertHasSubject('Une place est fermée sur « Appel UGC : soin visage éclat »');
            $mail->assertSeeInHtml($text);
            $mail->assertDontSeeInHtml('susp');
            $mail->assertDontSeeInHtml('portefeuille');

            return true;
        });
    }

    public function test_the_producer_of_a_paid_mission_reads_the_amount_given_back(): void
    {
        $this->makePrestationPlace('paid_prestation', $this->producer, $this->face);

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $notice = Notification::query()->where('user_id', $this->producerUser->id)->sole();
        $this->assertSame(
            "Aïcha Dossou n'a pas confirmé de passage avant la fin de la période. Sa place est fermée. Les 44\u{202F}000\u{00A0}F\u{00A0}CFA payés pour elle sont crédités sur votre portefeuille WeAct.",
            $notice->data['message'],
        );
        $this->assertStringNotContainsStringIgnoringCase('susp', (string) json_encode($notice->data));

        // Un seul e-mail : celui du crédit, qui dit aussi que la place est fermée.
        Mail::assertQueued(WalletCreditedMail::class, 1);
        Mail::assertQueued(WalletCreditedMail::class, fn (WalletCreditedMail $mail): bool => $mail->hasTo($this->producerUser->email)
            && $mail->amount === 44000
            && $mail->newBalance === 44000
            && $mail->motif === WalletCreditMotif::UgcFaceDidNotCome
            && $mail->outcomeNote === "Aïcha Dossou n'a pas confirmé de passage avant la fin de la période. Sa place est fermée.");
        Mail::assertNotQueued(UgcVisitMissedMail::class, fn (UgcVisitMissedMail $mail): bool => $mail->hasTo($this->producerUser->email));
    }

    /** Suspendue le 8 janvier au Bénin, jusqu'au 15. */
    #[DataProvider('prestationPlaceForms')]
    public function test_the_face_learns_her_suspension_and_its_reason(string $form): void
    {
        $this->makePrestationPlace($form, $this->producer, $this->face);

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $text = "Votre accès aux missions UGC est suspendu jusqu'au 15 janvier 2027. Vous n'avez pas confirmé de passage chez Nala Cosmétiques avant le 5 janvier, fin de la période de validité. Votre place est fermée. Vous pouvez faire appel depuis votre page de suspension.";
        $notice = Notification::query()->where('user_id', $this->faceUser->id)->sole();
        $this->assertSame('ugc_account_suspended', $notice->type);
        $this->assertSame($text, $notice->data['message']);
        $this->assertSame('/face/ugc/suspension', $notice->data['url']);
        Mail::assertQueued(UgcVisitMissedMail::class, function (UgcVisitMissedMail $mail) use ($text): bool {
            if (! $mail->hasTo($this->faceUser->email)) {
                return false;
            }
            $mail->assertHasSubject('Votre accès aux missions UGC est suspendu');
            $mail->assertSeeInHtml($text);
            $mail->assertSeeInHtml('/face/ugc/suspension');

            return true;
        });
    }

    /** Déjà suspendue pour un autre deal : elle apprend que sa place est fermée, sans nouvel avis de suspension. */
    public function test_a_face_already_suspended_only_learns_that_the_place_is_closed(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $earlier = UgcSuspension::create([
            'face_id' => $this->face->id,
            'shipment_id' => null,
            'reason' => UgcSuspensionReason::UnboxingDeadlineMissed,
            'appeal_status' => 'none',
            'suspended_at' => '2027-01-03 10:00:00',
        ]);

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertSame([$earlier->id], UgcSuspension::query()->pluck('id')->all());
        $notice = Notification::query()->where('user_id', $this->faceUser->id)->sole();
        $this->assertSame('mission_candidature_slot_released', $notice->type);
        $this->assertSame(
            "Vous n'avez pas confirmé de passage chez Nala Cosmétiques avant le 5 janvier, fin de la période de validité. Votre place est fermée.",
            $notice->data['message'],
        );
        $this->assertSame("/face/missions/{$place->mission->uuid}", $notice->data['url']);
        Mail::assertQueued(UgcVisitMissedMail::class, fn (UgcVisitMissedMail $mail): bool => $mail->hasTo($this->faceUser->email)
            && $mail->hasSubject('Votre place est fermée'));
    }

    /** Sans nom affichable, les phrases nomment le rôle. */
    public function test_the_notices_name_the_role_when_a_party_has_no_name(): void
    {
        $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $this->eraseDisputePartyNames();

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertStringStartsWith("La Face n'a pas confirmé de passage", Notification::query()->where('user_id', $this->producerUser->id)->sole()->data['message']);
        $this->assertStringContainsString("Vous n'avez pas confirmé de passage chez le Producteur avant le 5 janvier", Notification::query()->where('user_id', $this->faceUser->id)->sole()->data['message']);
    }

    /** Supprimée ensuite, une personne n'est plus nommée dans l'avis reçu par l'autre. */
    #[DataProvider('deletedParties')]
    public function test_the_notices_lose_the_name_of_an_account_deleted_later(string $party): void
    {
        $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();
        [$gone, $reader, $expected] = $party === 'face'
            ? [$this->faceUser, $this->producerUser, "Utilisateur supprimé n'a pas confirmé de passage avant la fin de la période. Sa place est fermée."]
            : [$this->producerUser, $this->faceUser, "Votre accès aux missions UGC est suspendu jusqu'au 15 janvier 2027. Vous n'avez pas confirmé de passage chez Utilisateur supprimé avant le 5 janvier, fin de la période de validité. Votre place est fermée. Vous pouvez faire appel depuis votre page de suspension."];

        app(DeletedNameInNotifications::class)->replace($gone);

        $this->assertSame($expected, Notification::query()->where('user_id', $reader->id)->sole()->data['message']);
    }

    /** À domicile, c'est le Producteur qui se déplace : personne ne lit que la Face devait venir chez lui. */
    public function test_at_home_nobody_reads_that_the_face_did_not_come(): void
    {
        $this->makePrestationPlace('paid_prestation', $this->producer, $this->face, mission: self::AT_HOME);

        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $told = fn (): string => Notification::query()->where('user_id', $this->faceUser->id)->sole()->data['message'];
        $text = "Vous n'avez pas confirmé le passage de Nala Cosmétiques avant le 5 janvier, fin de la période de validité. Votre place est fermée.";
        $this->assertStringContainsString($text, $told());
        Mail::assertQueued(UgcVisitMissedMail::class, function (UgcVisitMissedMail $mail) use ($text): bool {
            $mail->assertSeeInHtml($text);

            return $mail->hasTo($this->faceUser->email);
        });
        $label = "Remboursement sur votre portefeuille WeAct\u{00A0}: aucun passage n'a été confirmé";
        $this->assertSame([$label], WalletTransaction::query()->where('user_id', $this->producerUser->id)->pluck('description')->all());
        Mail::assertQueued(WalletCreditedMail::class, fn (WalletCreditedMail $mail): bool => $mail->motif->label() === $label);
        $this->actingAs($this->faceUser)->getJson('/api/v1/face/ugc/suspension')->assertJsonPath('data.suspension.deal.prestation_location', 'at_face_home');

        // Son compte supprimé ensuite, le Producteur n'est plus nommé.
        app(DeletedNameInNotifications::class)->replace($this->producerUser);
        $this->assertStringContainsString('le passage de Utilisateur supprimé avant le 5 janvier', $told());
    }

    /** Un nom qui commence par une voyelle, ou aucun nom : la phrase s'accorde. */
    public function test_at_home_the_sentence_agrees_with_the_name(): void
    {
        $this->producer->update(['agency_name' => 'Institut Lumière']);
        $this->makePrestationPlace('prestation_only', $this->producer, $this->face, mission: self::AT_HOME);
        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $this->assertStringContainsString("pas confirmé le passage d'Institut Lumière avant", Notification::query()->where('user_id', $this->faceUser->id)->sole()->data['message']);
    }

    /** Période finie le 1er : « 1er janvier », pas « 1 janvier ». */
    public function test_the_first_of_the_month_is_written_in_french(): void
    {
        $this->makePrestationPlace('prestation_only', $this->producer, $this->face, mission: ['validity_ends_on' => '2027-01-01', 'date_limite_candidature' => '2026-12-25']);
        $this->travelTo('2027-01-03 23:00:00');
        $this->processDeadlines();

        $message = Notification::query()->where('user_id', $this->faceUser->id)->sole()->data['message'];
        $this->assertStringContainsString('avant le 1er janvier, fin de la période', $message);
        $this->assertStringContainsString("suspendu jusqu'au 11 janvier 2027", $message);
    }

    /** La page de suspension a de quoi nommer le Producteur et la période ; aucune reprise en retard. */
    public function test_the_suspension_page_describes_the_missed_place(): void
    {
        $place = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $this->travelTo(self::THRESHOLD);
        $this->processDeadlines();

        $this->actingAs($this->faceUser)->getJson('/api/v1/face/ugc/suspension')
            ->assertOk()
            ->assertJsonPath('data.suspension.reason', 'visit_not_confirmed')
            ->assertJsonPath('data.suspension.reactivation_deadline', '2027-01-14T23:00:00+00:00')
            ->assertJsonPath('data.suspension.deal.owner_kind', 'candidature')
            ->assertJsonPath('data.suspension.deal.owner_uuid', $place->mission->uuid)
            ->assertJsonPath('data.suspension.deal.producer_name', 'Nala Cosmétiques')
            ->assertJsonPath('data.suspension.deal.validity_ends_on', '2027-01-05')
            ->assertJsonPath('data.suspension.deal.prestation_location', 'on_site');

        $this->actingAs($this->faceUser)->postJson('/api/v1/face/ugc/suspension/resume')->assertStatus(422);
        $this->assertSame(CandidatureStatus::Cancelled, $place->fresh()->status);
    }

    // ---------------------------------------------------------------- Fin de la mission

    /** Plus personne ne viendra : la mission ne reste pas publiée pour toujours, et n'est jamais « terminée ». */
    #[DataProvider('prestationPlaceForms')]
    public function test_a_mission_where_nobody_came_is_closed_never_completed(string $form): void
    {
        $place = $this->makePrestationPlace($form, $this->producer, $this->face);
        $this->addPrestationPlace($place->mission, $this->otherFace());

        $this->travelTo(self::LAST_SECOND_BEFORE);
        $this->endMissions();
        $this->assertSame(MissionStatus::Published, $place->mission->fresh()->status);

        $this->travelTo(self::THRESHOLD);
        $this->endMissions();

        $mission = $place->mission->fresh();
        $this->assertSame(MissionStatus::Closed, $mission->status);
        $this->assertNull($mission->closed_by_producer_at);
        $this->assertSame($form === 'paid_prestation' ? 88000 : 0, (int) $this->producerUser->fresh()->balance);

        $before = $this->everything();
        $this->endMissions();
        $this->assertSame($before, $this->everything());
        $this->assertSame(MissionStatus::Closed, $mission->fresh()->status);
    }

    /** Une mission pleine est déjà clôturée : une place perdue après la date limite ne la rouvre pas. */
    public function test_a_closed_mission_is_not_reopened(): void
    {
        $place = $this->makePrestationPlace('paid_prestation', $this->producer, $this->face, [], ['status' => MissionStatus::Closed]);

        $this->travelTo(self::THRESHOLD);
        $this->endMissions();

        $this->assertSame(MissionStatus::Closed, $place->mission->fresh()->status);
    }

    public function test_a_mission_where_another_face_finished_is_completed(): void
    {
        $absent = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $done = $this->addPrestationPlace($absent->mission, $this->otherFace(), ['tunnel_status' => UgcTunnelStatus::Completed, 'recu_le' => '2026-12-26 09:20:00']);
        $done->update(['status' => CandidatureStatus::Completed]);

        $this->travelTo(self::LAST_SECOND_BEFORE);
        $this->endMissions();
        $this->assertSame(MissionStatus::Published, $absent->mission->fresh()->status);

        $this->travelTo(self::THRESHOLD);
        $this->endMissions();
        $this->assertSame(MissionStatus::Completed, $absent->mission->fresh()->status);
    }

    public function test_a_mission_with_a_deal_in_progress_goes_on(): void
    {
        $absent = $this->makePrestationPlace('prestation_only', $this->producer, $this->face);
        $this->addPrestationPlace($absent->mission, $this->otherFace(), ['tunnel_status' => UgcTunnelStatus::UnboxingInReview, 'recu_le' => '2027-01-05 09:20:00']);

        $this->travelTo(self::THRESHOLD);
        $this->endMissions();

        $this->assertSame(CandidatureStatus::Cancelled, $absent->fresh()->status);
        $this->assertSame(MissionStatus::Published, $absent->mission->fresh()->status);
    }

    // ---------------------------------------------------------------- Aides

    /** Délais, puis fin des missions. La commission de publication a sa propre tâche (#339). */
    private function endMissions(): void
    {
        $this->processDeadlines();
        $this->artisan('missions:complete-finished-ugc')->assertSuccessful();
    }

    private function otherFace(): Face
    {
        $face = Face::factory()->create(['prenom' => 'Inès', 'nom' => 'Agbo']);
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id, 'balance' => 0]);

        return $face;
    }

    private function processDeadlines(): void
    {
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
    }

    private function assertNothingHappened(Candidature $place): void
    {
        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);
        $this->assertSame(0, UgcSuspension::query()->count());
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
    }

    /** @return array<string, mixed> */
    private function everything(): array
    {
        return [
            'soldes' => User::query()->orderBy('id')->pluck('balance', 'id')->all(),
            'mouvements' => WalletTransaction::query()->count(),
            'journal' => FinancialEvent::query()->count(),
            'places' => Candidature::query()->orderBy('id')->get()->map(fn (Candidature $c) => $c->status->value)->all(),
            'suspensions' => UgcSuspension::query()->count(),
            'avis' => Notification::query()->count(),
        ];
    }
}
