<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\UgcTunnelStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\FinancialEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Question de valeur à la réception (#317) : « La valeur annoncée correspond-elle ? ». Obligatoire
 * sur un deal du nouveau régime (`price_proof_required` du booking, ou de la mission pour une
 * place), sans effet sur un ancien deal. Un « Non » crée un signalement de fiabilité, qui ne touche
 * jamais à l'argent du deal ni à son tunnel, et que le Producteur ne voit pas.
 */
class UgcValueQuestionTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Storage::fake('local');
        $this->setUpDisputeParties();
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_new_deal_cannot_be_received_without_an_answer(string $form): void
    {
        $deal = $this->makeNewRegimeShippedDeal($form);

        $this->confirm($deal)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['value_answer' => 'Dites si la valeur annoncée correspond au produit reçu.']);

        $shipment = $deal->shipment()->first();
        $this->assertSame(UgcTunnelStatus::Shipped, $shipment->tunnel_status);
        $this->assertNull($shipment->recu_le);
        $this->assertSame(0, $shipment->receptionPhotos()->count());
    }

    public function test_an_unknown_answer_is_refused(): void
    {
        $deal = $this->makeNewRegimeShippedDeal('product_booking');

        $this->confirm($deal, 'peut-être')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['value_answer' => 'Choisissez « Oui », « Non » ou « Je ne sais pas ».']);
    }

    #[DataProvider('ugcDealForms')]
    public function test_an_old_deal_is_received_without_an_answer(string $form): void
    {
        $deal = $this->makeShippedDeal($form);

        $this->confirm($deal)->assertOk();

        $shipment = $deal->shipment()->first();
        $this->assertSame(UgcTunnelStatus::Received, $shipment->tunnel_status);
        $this->assertNull($shipment->value_answer);
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_no_on_an_old_deal_records_nothing(string $form): void
    {
        $deal = $this->makeShippedDeal($form);

        $this->confirm($deal, 'no')->assertOk();

        $this->assertNull($deal->shipment()->first()->value_answer);
        $this->assertDatabaseCount('reliability_reports', 0);
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_no_creates_a_reliability_report_and_the_deal_goes_on(string $form): void
    {
        $deal = $this->makeNewRegimeShippedDeal($form);
        $before = $this->moneySnapshot($deal);

        $this->confirm($deal, 'no')->assertOk();

        $shipment = $deal->shipment()->first();
        $this->assertSame(UgcTunnelStatus::Received, $shipment->tunnel_status);
        $this->assertTrue(now()->equalTo($shipment->recu_le));
        $this->assertSame('no', $shipment->value_answer->value);
        $this->assertDatabaseCount('reliability_reports', 1);
        $this->assertDatabaseHas('reliability_reports', [
            'shipment_id' => $shipment->id,
            'owner_type' => $deal::class,
            'owner_id' => $deal->id,
            'producer_user_id' => $this->producerUser->id,
            'declared_value' => 60000,
            'status' => 'open',
            'decided_at' => null,
            'decided_by' => null,
            'admin_note' => null,
        ]);
        $this->assertSame($before, $this->moneySnapshot($deal));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function answersThatCreateNothing(): array
    {
        return [
            'booking, oui' => ['product_booking', 'yes'],
            'booking, je ne sais pas' => ['paid_booking', 'unknown'],
            'mission, oui' => ['paid_mission', 'yes'],
            'mission, je ne sais pas' => ['product_mission', 'unknown'],
        ];
    }

    #[DataProvider('answersThatCreateNothing')]
    public function test_yes_and_unknown_create_no_report(string $form, string $answer): void
    {
        $deal = $this->makeNewRegimeShippedDeal($form);
        $before = $this->moneySnapshot($deal);

        $this->confirm($deal, $answer)->assertOk();

        $shipment = $deal->shipment()->first();
        $this->assertSame(UgcTunnelStatus::Received, $shipment->tunnel_status);
        $this->assertSame($answer, $shipment->value_answer->value);
        $this->assertDatabaseCount('reliability_reports', 0);
        $this->assertSame($before, $this->moneySnapshot($deal));
    }

    public function test_a_second_confirmation_does_not_change_the_answer_nor_add_a_report(): void
    {
        $deal = $this->makeNewRegimeShippedDeal('product_booking');
        $this->confirm($deal, 'no')->assertOk();

        $this->confirm($deal, 'yes')->assertStatus(422)->assertJsonPath('error.code', 'ALREADY_RECEIVED');

        $this->assertSame('no', $deal->shipment()->first()->value_answer->value);
        $this->assertDatabaseCount('reliability_reports', 1);
    }

    public function test_a_second_click_without_an_answer_is_told_the_reception_is_already_recorded(): void
    {
        $deal = $this->makeNewRegimeShippedDeal('paid_mission');
        $this->confirm($deal, 'unknown')->assertOk();

        $this->confirm($deal)->assertStatus(422)->assertJsonPath('error.code', 'ALREADY_RECEIVED');
    }

    public function test_the_producer_never_sees_the_answer_on_his_booking(): void
    {
        $deal = $this->makeNewRegimeShippedDeal('paid_booking');
        $this->confirm($deal, 'no')->assertOk();

        $body = $this->actingAs($this->producerUser)
            ->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonPath('data.shipment.tunnel_status', 'received')
            ->getContent();

        $this->assertProducerSeesNoAnswer((string) $body);
    }

    public function test_the_producer_never_sees_the_answer_on_his_mission_places(): void
    {
        /** @var Candidature $deal */
        $deal = $this->makeNewRegimeShippedDeal('paid_mission');
        $this->confirm($deal, 'no')->assertOk();

        $body = $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/missions/{$deal->mission->uuid}/candidatures")
            ->assertOk()
            ->assertJsonPath('data.0.shipment.tunnel_status', 'received')
            ->getContent();

        $this->assertProducerSeesNoAnswer((string) $body);
    }

    /** Les écrans de la Face posent la question d'après ces deux champs, lus sur le deal. */
    public function test_the_face_reads_the_new_regime_and_the_declared_value_on_her_booking(): void
    {
        $deal = $this->makeNewRegimeShippedDeal('product_booking');

        $this->actingAs($this->faceUser)
            ->getJson("/api/v1/bookings/{$deal->uuid}")
            ->assertOk()
            ->assertJsonPath('data.price_proof_required', true)
            ->assertJsonPath('data.valeur_produit', 60000);
    }

    public function test_the_face_reads_the_new_regime_and_the_declared_value_on_her_mission(): void
    {
        /** @var Candidature $deal */
        $deal = $this->makeNewRegimeShippedDeal('paid_mission');

        $this->actingAs($this->faceUser)
            ->getJson("/api/v1/face/missions/{$deal->mission->uuid}")
            ->assertOk()
            ->assertJsonPath('data.price_proof_required', true)
            ->assertJsonPath('data.valeur_produit', 60000)
            ->assertJsonPath('candidature.id', $deal->uuid);
    }

    private function assertProducerSeesNoAnswer(string $body): void
    {
        $this->assertStringNotContainsString('value_answer', $body);
        $this->assertStringNotContainsString('reliability', $body);
        $this->assertStringNotContainsString('fiabilit', $body);
    }

    private function makeNewRegimeShippedDeal(string $form): Booking|Candidature
    {
        $deal = $this->makeShippedDeal($form);

        if ($deal instanceof Booking) {
            $deal->update(['price_proof_required' => true]);
        } else {
            $deal->mission->update(['price_proof_required' => true]);
        }

        return $deal;
    }

    private function confirm(Booking|Candidature $deal, ?string $answer = null): TestResponse
    {
        return $this->actingAs($this->faceUser)->post(
            "/api/v1/face/shipments/{$deal->shipment()->first()->uuid}/confirm-receipt",
            [
                'reception_photos' => [UploadedFile::fake()->image('coffret.jpg')],
                ...($answer === null ? [] : ['value_answer' => $answer]),
            ],
            ['Accept' => 'application/json'],
        );
    }

    /**
     * Ce qu'un signalement ne doit jamais toucher : soldes, séquestre, commission et écritures.
     *
     * @return array<string, mixed>
     */
    private function moneySnapshot(Booking|Candidature $deal): array
    {
        $deal->refresh();

        // Dates et enums en texte : on compare des valeurs, pas des objets.
        return json_decode((string) json_encode([
            'producer_balance' => (int) $this->producerUser->fresh()->balance,
            'face_balance' => (int) $this->faceUser->fresh()->balance,
            'escrow' => $deal instanceof Booking
                ? $deal->escrowTransaction()->first()?->only(['amount', 'status'])
                : $deal->paymentEntry()->first()?->only(['montant_face_recoit', 'escrow_status']),
            'commission' => $deal instanceof Booking
                ? $deal->only(['commission_ugc', 'commission_paid_at', 'commission_refunded_at', 'status'])
                : $deal->mission->only(['commission_ugc', 'commission_paid_at', 'status']),
            'financial_events' => FinancialEvent::query()->count(),
        ]), true);
    }
}
