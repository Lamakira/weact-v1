<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Mail\AdminUgcDisputeOpenedMail;
use App\Models\Booking;
use App\Models\Candidature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * E-mail aux adresses d'alerte admin à l'ouverture d'un litige UGC (#266).
 */
class UgcDisputeAdminEmailTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const MESSAGE = 'Le coffret reçu est en plastique rose.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDisputeParties();
        config([
            'alerts.critical.recipients' => ['afi@weact.test', 'yao@weact.test'],
            'app.frontend_url' => 'https://weact.test',
        ]);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function formulas(): array
    {
        return [
            'booking produit seul' => ['product_booking', 'UGC produit seul, booking'],
            'booking payant' => ['paid_booking', 'UGC payant, booking'],
            'mission produit seul' => ['product_mission', 'UGC produit seul, mission'],
            'mission payante' => ['paid_mission', 'UGC payant, mission'],
        ];
    }

    #[DataProvider('formulas')]
    public function test_every_alert_address_receives_the_dispute_without_its_message(string $form, string $formula): void
    {
        Mail::fake();
        $deal = $this->makeReceivedDeal($form);

        $this->contest($deal)->assertCreated();
        $id = $deal->ugcDisputes()->sole()->uuid;

        Mail::assertQueued(AdminUgcDisputeOpenedMail::class, 2);
        foreach (['afi@weact.test', 'yao@weact.test'] as $address) {
            Mail::assertQueued(AdminUgcDisputeOpenedMail::class, fn (AdminUgcDisputeOpenedMail $mail): bool => $mail->hasTo($address));
        }
        Mail::assertQueued(AdminUgcDisputeOpenedMail::class, function (AdminUgcDisputeOpenedMail $mail) use ($formula, $id): bool {
            $mail->assertHasSubject("Litige UGC à trancher\u{00A0}: Réception contestée");
            $mail->assertSeeInHtml('Aïcha Dossou');
            $mail->assertSeeInHtml('Nala Cosmétiques');
            $mail->assertSeeInHtml($formula);
            $mail->assertSeeInHtml("https://weact.test/admin/ugc/disputes?litige={$id}");
            $mail->assertDontSeeInHtml('plastique rose');
            // Le message ne voyage pas non plus dans la file d'attente.
            $this->assertStringNotContainsString('plastique rose', serialize($mail));

            return true;
        });
    }

    #[DataProvider('formulas')]
    public function test_a_product_not_received_is_sent_the_same_way(string $form, string $formula): void
    {
        Mail::fake();

        $this->reportNotReceived($this->makeShippedDeal($form), 'Le colis en plastique rose est introuvable.')->assertCreated();

        Mail::assertQueued(AdminUgcDisputeOpenedMail::class, 2);
        Mail::assertQueued(AdminUgcDisputeOpenedMail::class, function (AdminUgcDisputeOpenedMail $mail) use ($formula): bool {
            $mail->assertHasSubject("Litige UGC à trancher\u{00A0}: Produit non reçu");
            $mail->assertSeeInHtml($formula);
            $mail->assertDontSeeInHtml('plastique rose');
            $this->assertSame('Aïcha Dossou', $mail->openedByName);

            return true;
        });
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_party_without_a_name_is_called_by_its_role(string $form): void
    {
        Mail::fake();
        $this->eraseDisputePartyNames();

        $this->contest($this->makeReceivedDeal($form))->assertCreated();
        $this->reportNotReceived($this->makeShippedDeal($form), 'Le colis est introuvable.')->assertCreated();

        foreach (['Réception contestée' => 'Le Producteur', 'Produit non reçu' => 'La Face'] as $type => $openedBy) {
            Mail::assertQueued(AdminUgcDisputeOpenedMail::class, fn (AdminUgcDisputeOpenedMail $mail): bool => $mail->typeLabel === $type
                && $mail->openedByName === $openedBy
                && $mail->producerName === 'Le Producteur'
                && $mail->faceName === 'La Face');
        }
    }

    public function test_without_alert_address_nothing_is_sent_and_the_dispute_is_opened(): void
    {
        config(['alerts.critical.recipients' => []]);
        Mail::fake();

        $this->contest($this->makeReceivedDeal('paid_booking'))->assertCreated();

        Mail::assertNotQueued(AdminUgcDisputeOpenedMail::class);
        $this->assertDatabaseCount('ugc_disputes', 1);
    }

    public function test_a_mail_failure_does_not_cancel_the_dispute(): void
    {
        // Deux adresses d'alerte, puis la Face : chaque envoi est tenté malgré l'échec des autres.
        Mail::shouldReceive('to')->times(3)->andThrow(new \RuntimeException('file indisponible'));

        $this->contest($this->makeReceivedDeal('paid_booking'))->assertCreated();

        $this->assertDatabaseCount('ugc_disputes', 1);
    }

    private function contest(Booking|Candidature $deal): TestResponse
    {
        $kind = $deal instanceof Booking ? 'bookings' : 'candidatures';

        return $this->actingAs($this->producerUser)->postJson("/api/v1/producer/{$kind}/{$deal->uuid}/disputes", [
            'reason' => 'different_product',
            'message' => self::MESSAGE,
        ]);
    }
}
