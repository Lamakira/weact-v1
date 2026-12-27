<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Jobs\SendWebPush;
use App\Mail\CandidatureAcceptedMail;
use App\Mail\UgcDealAcceptedMail;
use App\Models\Candidature;
use App\Models\FaceSubscription;
use App\Models\Mission;
use App\Models\MissionPaymentCandidature;
use App\Models\Notification;
use App\Services\FedapayService;
use App\Support\PrestationRenounceText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DispatchesFedapayWebhooks;
use Tests\TestCase;

/**
 * Le Producteur retient une Face sur une mission prestation (#335) : jamais après la période, ni par un
 * paiement arrivé trop tard, et les messages ne parlent d'aucun produit à envoyer.
 *
 * Temps figé au 22 décembre 2026, 10:00 UTC. La période finit le 2027-01-05 23:00:00 UTC (minuit au Bénin).
 */
class UgcPrestationPlaceAcceptTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use DispatchesFedapayWebhooks;
    use RefreshDatabase;

    private const LAST_SECOND = '2027-01-05 22:59:59';

    private const PERIOD_OVER = '2027-01-05 23:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 10:00:00');
        Queue::fake();
        Mail::fake();
        $this->setUpDisputeParties();
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id, 'expires_at' => '2027-12-22 10:00:00']);
    }

    private function applied(Mission $mission): Candidature
    {
        return Candidature::create([
            'face_id' => $this->face->id,
            'mission_id' => $mission->id,
            'status' => CandidatureStatus::Pending,
        ])->refresh();
    }

    /** Paiement de la place ouvert chez FedaPay, pas encore réglé. */
    private function paymentOpened(Candidature $candidature, string $transaction): MissionPaymentCandidature
    {
        return MissionPaymentCandidature::create([
            'mission_payment_id' => null,
            'candidature_id' => $candidature->id,
            'face_id' => $candidature->face_id,
            'montant_face_recoit' => 36000,
            'escrow_status' => EscrowStatus::Pending,
            'fedapay_transaction_id' => $transaction,
        ]);
    }

    private function accept(Candidature $candidature): TestResponse
    {
        return $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$candidature->uuid}/accept");
    }

    // ===================================================================
    // Période finie
    // ===================================================================

    public function test_a_face_is_retained_until_the_last_minute_of_the_period_and_never_after(): void
    {
        $candidature = $this->applied($this->makePrestationMission('prestation_only', $this->producer));

        $this->travelTo(self::PERIOD_OVER);
        $this->assertRefusedAsOver($this->accept($candidature));
        $this->assertSame(CandidatureStatus::Pending, $candidature->fresh()->status);

        $this->travelTo(self::LAST_SECOND);
        $this->accept($candidature)->assertOk()->assertJsonPath('data.status', 'accepted');
    }

    public function test_a_paid_place_opens_no_payment_after_the_period(): void
    {
        $candidature = $this->applied($this->makePrestationMission('paid_prestation', $this->producer));
        $this->mock(FedapayService::class, function ($mock): void {
            $mock->shouldNotReceive('initiatePaymentForUgcMissionCandidature');
        });

        $this->travelTo(self::PERIOD_OVER);
        $this->assertRefusedAsOver($this->accept($candidature));

        $this->assertSame(0, MissionPaymentCandidature::query()->count());
    }

    /** Un paiement ouvert avant la fin ne se rouvre pas après : sa page de paiement n'est plus donnée. */
    public function test_a_payment_already_opened_is_not_opened_again_after_the_period(): void
    {
        $candidature = $this->applied($this->makePrestationMission('paid_prestation', $this->producer));
        $this->paymentOpened($candidature, '9301');
        $this->mock(FedapayService::class, function ($mock): void {
            $mock->shouldNotReceive('retrieveTransaction');
            $mock->shouldNotReceive('regenerateTokenFromTransaction');
        });

        $this->travelTo(self::PERIOD_OVER);
        $this->assertRefusedAsOver($this->accept($candidature));
    }

    public function test_a_payment_settled_after_the_period_is_given_back_in_full(): void
    {
        $candidature = $this->applied($this->makePrestationMission('paid_prestation', $this->producer));
        $entry = $this->paymentOpened($candidature, '9302');

        $this->travelTo(self::PERIOD_OVER);
        $this->dispatchWebhook('transaction.approved', 9302, 'ref_tard', amount: 44000);
        $this->dispatchWebhook('transaction.approved', 9302, 'ref_tard', amount: 44000);

        // 44 000 payés, 44 000 rendus, une seule fois ; la Face n'a rien su.
        $this->assertSame(44000, (int) $this->producerUser->fresh()->balance);
        $this->assertSame(EscrowStatus::Refunded, $entry->fresh()->escrow_status);
        $this->assertSame(CandidatureStatus::Pending, $candidature->fresh()->status);
        $this->assertDatabaseMissing('notifications', ['user_id' => $this->faceUser->id]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->producerUser->id,
            'type' => 'mission_candidature_refunded',
            'data->message' => 'Votre paiement de '.\App\Support\Money::format(44000)." pour la mission « Appel UGC : soin visage éclat » est arrivé après la fin de la période de validité\u{00A0}: il est rendu en entier sur votre portefeuille WeAct.",
        ]);
    }

    public function test_a_payment_settled_on_the_last_day_retains_the_face(): void
    {
        $candidature = $this->applied($this->makePrestationMission('paid_prestation', $this->producer));
        $this->paymentOpened($candidature, '9303');

        $this->travelTo(self::LAST_SECOND);
        $this->dispatchWebhook('transaction.approved', 9303, 'ref_ok', amount: 44000);

        $this->assertSame(CandidatureStatus::Accepted, $candidature->fresh()->status);
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
    }

    // ===================================================================
    // Les messages ne parlent d'aucun produit
    // ===================================================================

    #[DataProvider('prestationPlaceForms')]
    public function test_the_email_to_the_retained_face_names_the_prestation_and_hides_the_address(string $form): void
    {
        $candidature = $this->applied($this->makePrestationMission($form, $this->producer));

        if ($form === 'paid_prestation') {
            $this->paymentOpened($candidature, '9304');
            $this->dispatchWebhook('transaction.approved', 9304, 'ref_ok', amount: 44000);
        } else {
            $this->accept($candidature)->assertOk();
        }

        Mail::assertQueued(CandidatureAcceptedMail::class, function (CandidatureAcceptedMail $mail): bool {
            $html = html_entity_decode($mail->render());
            $this->assertStringContainsString('prestation', $html);
            $this->assertStringContainsString('Soin visage éclat 60 min', $html);
            $this->assertStringContainsString("l'adresse exacte", $html);
            $this->assertStringNotContainsString('produit', $html);
            $this->assertStringNotContainsString('expédition', $html);
            $this->assertStringNotContainsString('Rue 12.104', $html);

            return true;
        });
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}> formule, instant, lieu, message, phrase de l'e-mail
     */
    public static function placesToConfirm(): array
    {
        $inTime = "Candidature acceptée\u{00A0}: confirmez votre place avant le 24 décembre à 11:00. Vous pouvez renoncer sans sanction jusqu'au 29 décembre.";
        $inTimeMail = "Vous pouvez renoncer sans sanction jusqu'au 29 décembre. Après cette date, sans passage confirmé, votre accès aux missions UGC est suspendu 7\u{00A0}jours.";
        $late = "Confirmez votre place avant le 1er janvier à 11:00. Vous ne pourrez plus y renoncer sans sanction\u{00A0}: sans passage, UGC suspendu 7\u{00A0}jours.";

        return [
            'prestation seule, dans les temps' => ['prestation_only', '2026-12-22 10:00:00', 'on_site', $inTime, $inTimeMail],
            'payante, dans les temps' => ['paid_prestation', '2026-12-22 10:00:00', 'on_site', $inTime, $inTimeMail],
            'prestation seule, date passée' => ['prestation_only', '2026-12-30 10:00:00', 'on_site', $late,
                "La date pour renoncer sans sanction était le 29 décembre. Si vous confirmez et ne venez pas avant le 5 janvier, votre accès aux missions UGC est suspendu 7\u{00A0}jours."],
            'payante, date passée, à domicile' => ['paid_prestation', '2026-12-30 10:00:00', 'at_face_home', $late,
                "La date pour renoncer sans sanction était le 29 décembre. Si vous confirmez votre place et qu'aucun passage n'est confirmé avant le 5 janvier, votre accès aux missions UGC est suspendu 7\u{00A0}jours."],
        ];
    }

    /** Notification, push et e-mail : l'échéance pour confirmer, et jusqu'à quand renoncer (ou l'avertissement). */
    #[DataProvider('placesToConfirm')]
    public function test_the_retained_face_reads_both_dates_everywhere(string $form, string $now, string $location, string $message, string $email): void
    {
        config(['webpush.vapid.public_key' => 'k', 'webpush.vapid.private_key' => 'k']);
        $this->faceUser->updatePushSubscription('https://updates.push.services.mozilla.com/face', 'k', 'a');
        $candidature = $this->applied($this->makePrestationMission($form, $this->producer, ['prestation_location' => $location]));

        $this->travelTo($now);
        if ($form === 'paid_prestation') {
            $this->paymentOpened($candidature, '9310');
            $this->dispatchWebhook('transaction.approved', 9310, 'ref_ok', amount: 44000);
        } else {
            $this->accept($candidature)->assertOk();
        }

        $notice = Notification::query()->where('user_id', $this->faceUser->id)->where('type', 'candidature_accepted')->sole();
        $this->assertSame($message, $notice->data['message']);
        $this->assertStringNotContainsString('Rue 12.104', (string) json_encode($notice->data));
        Queue::assertPushed(SendWebPush::class, fn (SendWebPush $push): bool => $push->userId === $this->faceUser->id && $push->payload['body'] === $message);

        Mail::assertQueued(CandidatureAcceptedMail::class, function (CandidatureAcceptedMail $mail) use ($email): bool {
            $html = html_entity_decode($mail->render());
            $this->assertSame("Votre candidature a été acceptée\u{00A0}: confirmez votre place", $mail->envelope()->subject);
            $this->assertStringContainsString($email, $html);
            $this->assertStringContainsString('pour confirmer votre place, sinon elle sera libérée.', $html);
            $this->assertStringNotContainsString('participation', $html);
            $this->assertStringNotContainsString('Rue 12.104', $html);

            return true;
        });
    }

    /** Un push s'arrête à 140 caractères : même avec les mois les plus longs, aucune des deux dates n'est coupée. */
    public function test_the_message_fits_in_a_push_whatever_the_dates(): void
    {
        $mission = $this->makePrestationMission('prestation_only', $this->producer, [
            'validity_starts_on' => '2027-09-10', 'validity_ends_on' => '2027-09-30', 'date_limite_candidature' => '2027-09-23',
        ]);
        $candidature = $this->applied($mission);
        foreach (['2027-09-21 10:00:00' => true, '2027-09-26 10:00:00' => false] as $now => $inTime) {
            $this->travelTo($now);
            $candidature->update(['status' => CandidatureStatus::Accepted, 'accepted_at' => now()]);
            $message = (string) PrestationRenounceText::toConfirm($candidature);

            $this->assertSame($inTime, str_contains($message, "jusqu'au 23 septembre"));
            $this->assertLessThanOrEqual(139, mb_strlen($message), $message);
        }
    }

    #[DataProvider('prestationPlaceForms')]
    public function test_the_producer_is_told_to_fix_a_slot_and_never_to_ship(string $form): void
    {
        $mission = $this->makePrestationMission($form, $this->producer);
        $candidature = $this->applied($mission);
        $candidature->update(['status' => CandidatureStatus::Accepted, 'accepted_at' => now()]);
        if ($form === 'paid_prestation') {
            $this->paymentOpened($candidature, '9305')->update(['escrow_status' => EscrowStatus::Locked, 'locked_at' => now()]);
        }

        $this->actingAs($this->faceUser)->postJson("/api/v1/face/candidatures/{$candidature->uuid}/reconfirm")->assertOk();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->producerUser->id,
            'type' => 'ugc_deal_accepted',
            'data->message' => "Aïcha a accepté votre mission UGC « Appel UGC : soin visage éclat »\u{00A0}: fixez son créneau dans la conversation.",
        ]);
        Mail::assertQueued(UgcDealAcceptedMail::class, function (UgcDealAcceptedMail $mail): bool {
            $html = html_entity_decode($mail->render());
            $this->assertStringContainsString('créneau de son passage', $html);
            $this->assertStringNotContainsString('expédi', $html);

            return true;
        });
    }

    private function assertRefusedAsOver(TestResponse $response): void
    {
        $response->assertUnprocessable()
            ->assertJsonPath('error.code', 'PRESTATION_PERIOD_OVER')
            ->assertJsonPath('error.details.status.0', "La période de validité de cette prestation est terminée\u{00A0}: cette mission n'accepte plus de Face.");
    }
}
