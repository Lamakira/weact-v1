<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\UgcDisputeType;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Notification;
use App\Services\Ugc\UgcDisputeEligibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Un seul litige ouvert à la fois par deal : le délai de 72 h de chaque partie est prolongé du temps pendant
 * lequel le litige de l'autre était ouvert. Réception ou passage le 20 décembre 2026 à 10:00 UTC : délai normal
 * jusqu'au 23 à 10:00.
 */
class UgcDisputeExtendedWindowTest extends TestCase
{
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    private const RECEIVED_AT = '2026-12-20 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-28 10:00:00');
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
    }

    /**
     * Règle, forme du deal, type de l'autre litige.
     *
     * @return array<string, array{0: string, 1: string, 2: UgcDisputeType}>
     */
    public static function windows(): array
    {
        return [
            'produit abîmé, booking' => ['damage', 'paid_booking', UgcDisputeType::ReceptionContested],
            'produit abîmé, mission' => ['damage', 'product_mission', UgcDisputeType::ReceptionContested],
            'contestation, booking' => ['contest', 'product_booking', UgcDisputeType::ProductDamaged],
            'contestation, mission' => ['contest', 'paid_mission', UgcDisputeType::ProductDamaged],
            'fausse confirmation' => ['falseVisit', 'paid_prestation', UgcDisputeType::PrestationNotProvided],
        ];
    }

    /** Ouvert du 21 à 10:00 au 25 à 10:00, soit 4 jours : l'échéance passe du 23 au 27. */
    #[DataProvider('windows')]
    public function test_a_closed_dispute_extends_the_window_by_its_duration(string $rule, string $form, UgcDisputeType $other): void
    {
        $deal = $this->receivedDeal($form);
        $this->makeDispute($deal, $other, ['opened_at' => '2026-12-21 10:00:00', 'status' => 'withdrawn', 'withdrawn_at' => '2026-12-25 10:00:00']);

        $this->assertWindow($deal, $rule, '2026-12-27 10:00:00', '2026-12-27T10:00:00+00:00', null);
        $this->assertWindow($deal, $rule, '2026-12-27 10:00:01', '2026-12-27T10:00:00+00:00', 'window_expired');
    }

    /** Ouvert le 22 à 10:00 et toujours ouvert le 30 à 10:00 : 8 jours, l'échéance est le 31 à 10:00. */
    #[DataProvider('windows')]
    public function test_an_open_dispute_counts_until_now(string $rule, string $form, UgcDisputeType $other): void
    {
        $deal = $this->receivedDeal($form);
        $this->makeDispute($deal, $other, ['opened_at' => '2026-12-22 10:00:00']);

        $this->assertWindow($deal, $rule, '2026-12-30 10:00:00', '2026-12-31T10:00:00+00:00', 'ugc_dispute_already_open');
    }

    #[DataProvider('windows')]
    public function test_a_dispute_opened_after_the_deadline_extends_nothing(string $rule, string $form, UgcDisputeType $other): void
    {
        $deal = $this->receivedDeal($form);
        $this->makeDispute($deal, $other, ['opened_at' => '2026-12-23 10:00:01', 'status' => 'withdrawn', 'withdrawn_at' => '2026-12-26 10:00:00']);

        $this->assertWindow($deal, $rule, '2026-12-24 10:00:00', '2026-12-23T10:00:00+00:00', 'window_expired');
    }

    /** « Produit non reçu », ouvert le 18 et fermé par la réception du 20 : le délai ne court que depuis elle. */
    public function test_the_time_before_the_reception_is_not_added(): void
    {
        $deal = $this->receivedDeal('paid_booking');
        $this->makeDispute($deal, UgcDisputeType::ProductNotReceived, ['opened_at' => '2026-12-18 10:00:00', 'status' => 'withdrawn', 'withdrawn_at' => self::RECEIVED_AT]);

        $this->assertWindow($deal, 'contest', '2026-12-22 10:00:00', '2026-12-23T10:00:00+00:00', null);
        $this->assertWindow($deal, 'damage', '2026-12-22 10:00:00', '2026-12-23T10:00:00+00:00', null);
    }

    /** L'ouverture suit la même échéance que celle affichée. */
    public function test_the_producer_can_contest_after_losing_three_days_to_a_damage_report(): void
    {
        $deal = $this->receivedDeal('paid_booking');
        $this->makeDispute($deal, UgcDisputeType::ProductDamaged, ['opened_at' => '2026-12-21 10:00:00', 'status' => 'resolved', 'outcome' => 'favor_producer', 'resolved_at' => '2026-12-25 10:00:00']);
        $this->travelTo('2026-12-27 10:00:00');

        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/bookings/{$deal->uuid}/disputes", ['reason' => 'different_product', 'message' => 'Autre marque.'])
            ->assertCreated();
    }

    /**
     * Contestation du 21 au 28 : la Face est suspendue le 27 (7 jours sans vidéo, le délai continue pendant une
     * contestation), puis signale un produit abîmé. Les textes ne disent pas que le deal reprend.
     */
    public function test_a_damage_report_on_a_suspended_deal_does_not_promise_that_the_deal_resumes(): void
    {
        $deal = $this->receivedDeal('paid_booking');
        $this->makeDispute($deal, attributes: ['opened_at' => '2026-12-21 10:00:00', 'status' => 'resolved', 'outcome' => 'favor_face', 'resolved_at' => '2026-12-28 09:00:00']);
        $this->suspendFace($deal);
        $this->assertWindow($deal, 'damage', '2026-12-28 10:00:00', '2026-12-30T09:00:00+00:00', null);
        $dispute = $this->makeDispute($deal, UgcDisputeType::ProductDamaged);

        $option = $this->readable($this->option('favor_producer', $dispute));
        $this->assertSame([
            ['check', null, 'Le deal reste suspendu'],
            ['wallet', null, 'Aucun mouvement d\'argent avec cette décision'],
        ], $option['summary']);
        $this->assertSame([
            ['check', null, 'Le deal reste suspendu : la suspension en cours n\'est pas levée.'],
            ['wallet', null, 'Aucun mouvement d\'argent avec cette décision.'],
            ['clock', null, 'Si Aïcha Dossou ne reprend pas le deal avant la fin de sa fenêtre de reprise, le booking sera clos et la commission de 8 000 F CFA sera rendue à Nala Cosmétiques.'],
        ], $option['confirm']['consequences']);
        $this->assertSame('Enregistrer la décision', $option['confirm']['submit_label']);

        $this->resolve($dispute)->assertOk();

        $this->assertSame('suspended', $deal->shipment()->first()->tunnel_status->value);
        $messages = Notification::query()->where('type', 'ugc_dispute_resolved')->pluck('data')->pluck('message')->implode(' | ');
        $this->assertStringContainsString('Le deal reste suspendu.', $messages);
        $this->assertStringNotContainsString('reprend', $messages);
    }

    private function receivedDeal(string $form): Booking|Candidature
    {
        return $form === 'paid_prestation'
            ? $this->makeVisitedPrestation($form, ['recu_le' => self::RECEIVED_AT])
            : $this->makeReceivedDeal($form, ['recu_le' => self::RECEIVED_AT]);
    }

    private function assertWindow(Booking|Candidature $deal, string $rule, string $now, string $deadline, ?string $blocked): void
    {
        $this->travelTo($now);

        $check = app(UgcDisputeEligibility::class)->{$rule}($deal->fresh()->load('shipment', 'ugcDisputes'));

        $this->assertSame(
            [$blocked === null, $deadline, $blocked],
            [$check['allowed'], $check['deadline_at']?->toIso8601String(), $check['blocked_reason']],
        );
    }
}
