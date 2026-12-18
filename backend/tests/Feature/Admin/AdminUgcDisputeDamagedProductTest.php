<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Mail\UgcDisputeMail;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\FinancialEvent;
use App\Models\Notification;
use App\Models\UgcDispute;
use App\Models\WalletTransaction;
use App\Services\PlatformRevenueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Produit abîmé ou différent (#314), décision de l'admin.
 *
 * Raison à la Face : deal clos sans sanction, WeAct garde sa commission dans les deux formules, la
 * part de la Face d'un UGC payant revient au Producteur, la vidéo validée est retirée. Raison au
 * Producteur : le deal reprend, aucun argent ne bouge. Montants de référence : BuildsUgcDisputes
 * (payant : 44 000 payés, 36 000 de séquestre ; booking produit seul : 3 000 de commission).
 */
class AdminUgcDisputeDamagedProductTest extends TestCase
{
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2026-12-19 10:05:00');
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
    }

    // --- Raison à la Face : argent ---

    /**
     * @return array<string, array{0: string, 1: int, 2: string}>
     */
    public static function closures(): array
    {
        return [
            'booking produit seul : aucun argent ne bouge' => ['product_booking', 0, 'cancelled_by_producer'],
            'booking payant : la part de la Face revient au Producteur' => ['paid_booking', 36000, 'cancelled_by_producer'],
            'mission produit seul : aucun argent ne bouge' => ['product_mission', 0, 'cancelled'],
            'mission payante : la part de la Face revient au Producteur' => ['paid_mission', 36000, 'cancelled'],
        ];
    }

    #[DataProvider('closures')]
    public function test_the_face_is_right_the_deal_is_closed_and_weact_keeps_its_commission(string $form, int $refund, string $status): void
    {
        $deal = $this->reportedDeal($form);
        $dispute = $this->dispute();

        $this->resolve($dispute, $refund, 'favor_face')
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.outcome_label', 'La Face a raison');

        $this->assertDecided($dispute, refunded: $refund, outcome: 'favor_face');
        $this->assertBalances(producer: $refund, face: 0);
        $fresh = $deal->fresh();
        $this->assertSame($status, $fresh->status->value);
        $this->assertSame(UgcTunnelStatus::ClosedByDispute, $fresh->shipment->tunnel_status);
        $this->assertDatabaseCount('ugc_suspensions', 0);

        $holder = $deal instanceof Booking ? $deal->fresh() : $deal->mission()->firstOrFail();
        $this->assertNull($holder->commission_refunded_at);

        if ($refund === 0) {
            $this->assertDatabaseCount('wallet_transactions', 0);
            $this->assertDatabaseCount('financial_events', 0);
        } else {
            $credit = WalletTransaction::query()->sole();
            $this->assertSame([$this->producerUser->id, 'credit', 36000], [$credit->user_id, $credit->type, $credit->amount]);
            $event = FinancialEvent::query()->sole();
            $this->assertSame(['refund', 36000, $dispute->id], [$event->type->value, $event->amount, $event->metadata['ugc_dispute_id']]);
        }
    }

    /**
     * Revenus admin après la clôture : booking produit seul, la commission de 3 000 reste ; booking
     * payant, 44 000 payés moins 36 000 rendus.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function bookingRevenues(): array
    {
        return [
            'booking produit seul' => ['product_booking', 3000],
            'booking payant' => ['paid_booking', 8000],
        ];
    }

    #[DataProvider('bookingRevenues')]
    public function test_the_admin_revenue_keeps_the_commission(string $form, int $revenue): void
    {
        $this->reportedDeal($form);
        $this->resolve($this->dispute(), $form === 'paid_booking' ? 36000 : 0, 'favor_face')->assertOk();

        $this->assertSame($revenue, app(PlatformRevenueService::class)->fromBookings());
    }

    #[DataProvider('ugcDealForms')]
    public function test_a_replayed_decision_moves_nothing_more(string $form): void
    {
        $this->reportedDeal($form);
        $dispute = $this->dispute();
        $refund = in_array($form, ['paid_booking', 'paid_mission'], true) ? 36000 : 0;
        $this->resolve($dispute, $refund, 'favor_face')->assertOk();
        $balance = (int) $this->producerUser->fresh()->balance;

        $this->resolve($dispute, $refund, 'favor_face')->assertConflict();

        $this->assertSame($balance, (int) $this->producerUser->fresh()->balance);
        $this->assertDatabaseCount('wallet_transactions', $refund === 0 ? 0 : 1);
        $this->assertDatabaseCount('financial_events', $refund === 0 ? 0 : 1);
    }

    // --- Raison à la Face : vidéo ---

    public function test_the_validated_video_is_withdrawn_and_the_admin_is_warned_before(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $video = $deal->deliverables()->create([
            'kind' => DeliverableKind::Unboxing,
            'validation_status' => DeliverableValidationStatus::Validated,
            'chrono_started_at' => now()->subDay(),
            'deadline_at' => now()->addDays(6),
            'submitted_at' => now()->subHours(20),
            'validated_at' => '2026-12-18 15:00:00',
            'video_path' => 'ugc/videos/unboxing.mp4',
            'duree_seconds' => 42,
        ]);
        $this->reportDamagedProduct($deal)->assertCreated();

        $this->assertSame(
            'Cette décision retire une vidéo',
            $this->option('favor_face')['confirm']['warning']['title'],
        );
        $this->assertArrayNotHasKey('warning', $this->option('favor_producer')['confirm']);

        $this->resolve($this->dispute(), 36000, 'favor_face')->assertOk();

        $this->assertSame('2026-12-19 10:05:00', $video->fresh()->withdrawn_at?->toDateTimeString());
    }

    // --- Raison à la Face : ce que lit l'admin (maquette A5) ---

    public function test_the_consequences_of_a_paid_booking(): void
    {
        $this->reportedDeal('paid_booking');

        $this->assertSame([
            'outcome' => 'favor_face',
            'title' => 'La Face a raison',
            'action_label' => 'Donner raison à la Face',
            'closes_deal' => true,
            'refund_amount' => 36000,
            'blocked_reason' => null,
            'summary' => [
                ['closed', null, 'Deal clos par litige'],
                ['wallet', '36 000 F CFA', 'rendus à Nala Cosmétiques'],
                ['fee', null, 'WeAct garde 8 000 F CFA'],
            ],
            'confirm' => [
                'title' => 'Donner raison à Aïcha Dossou ?',
                'consequences' => [
                    ['closed', null, "Le deal est clos. Aïcha Dossou n'est pas sanctionnée."],
                    ['wallet', '36 000 F CFA', 'sont crédités sur le portefeuille de Nala Cosmétiques.'],
                    ['fee', null, 'WeAct garde 8 000 F CFA : 4 000 F CFA de frais et 4 000 F CFA de part de palier.'],
                ],
                'submit_label' => 'Clore et rendre 36 000 F CFA',
            ],
        ], $this->readable($this->option('favor_face')));
    }

    public function test_the_consequences_of_a_product_only_booking_say_that_the_commission_is_kept(): void
    {
        $this->reportedDeal('product_booking');

        $option = $this->readable($this->option('favor_face'));

        $this->assertSame([
            ['closed', null, "Le deal est clos. Aïcha Dossou n'est pas sanctionnée."],
            ['wallet', '0 F CFA', 'à rendre : WeAct garde la commission de 3 000 F CFA.'],
        ], $option['confirm']['consequences']);
        $this->assertSame('Clore sans remboursement', $option['confirm']['submit_label']);
    }

    // --- Raison au Producteur ---

    /** Signalé le 19 décembre à 10:05, réception le 18 à 10:05 : il restait 6 jours pour l'Unboxing. */
    public function test_the_producer_is_right_the_deal_resumes_and_no_money_moves(): void
    {
        $deal = $this->reportedDeal('paid_booking');

        $this->assertSame([
            'outcome' => 'favor_producer',
            'title' => 'Le Producteur a raison',
            'action_label' => 'Donner raison au Producteur',
            'closes_deal' => false,
            'refund_amount' => 0,
            'blocked_reason' => null,
            'summary' => [
                ['check', null, 'Le deal reprend'],
                ['clock', null, '6 jours pour sa vidéo Unboxing'],
                ['wallet', null, 'Aucun mouvement d\'argent'],
            ],
            'confirm' => [
                'title' => 'Donner raison à Nala Cosmétiques ?',
                'consequences' => [
                    ['check', null, 'Le deal reprend.'],
                    ['clock', null, 'Aïcha Dossou repart du temps qui lui restait au signalement : 6 jours pour sa vidéo Unboxing.'],
                    ['wallet', null, 'Aucun mouvement d\'argent.'],
                ],
                'submit_label' => 'Reprendre le deal',
            ],
        ], $this->readable($this->option('favor_producer')));

        $this->travelTo('2026-12-20 16:05:00');
        $this->resolve($this->dispute(), 0, 'favor_producer')->assertOk();

        $this->assertBalances(producer: 0, face: 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('financial_events', 0);
        $this->assertSame('accepted', $deal->fresh()->status->value);
        $this->assertSame(UgcTunnelStatus::Received, $deal->shipment()->first()->tunnel_status);
        $this->assertSame('locked', $deal->escrowTransaction()->first()->status);
    }

    /** Reprise le 20 décembre à 16:05 après 1 j 6 h de litige : Unboxing dû le 26 décembre à 16:05 (17:05 à Cotonou). */
    public function test_both_parties_read_when_the_video_is_now_due(): void
    {
        $this->reportedDeal('paid_booking');
        $this->travelTo('2026-12-20 16:05:00');
        $this->resolve($this->dispute(), 0, 'favor_producer')->assertOk();

        $this->assertStringContainsString(
            'Le deal reprend avec le temps qui vous restait : envoyez votre vidéo Unboxing avant le 26 décembre 2026 à 17:05.',
            $this->resolvedMessage($this->faceUser->id),
        );
        $this->assertStringContainsString(
            'Le deal reprend : Aïcha Dossou a jusqu\'au 26 décembre 2026 à 17:05 pour envoyer sa vidéo Unboxing.',
            $this->resolvedMessage($this->producerUser->id),
        );
    }

    // --- Ce que voient l'admin et le Producteur ---

    public function test_the_admin_sees_the_photo_the_message_and_the_producer_product_photos(): void
    {
        $this->reportedDeal('paid_booking');

        $item = $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')->assertOk()->json('data.0');

        $this->assertSame('product_damaged', $item['type']);
        $this->assertSame('Produit abîmé ou différent', $item['type_label']);
        $this->assertSame('face', $item['opened_by']);
        $this->assertSame('Le produit est abîmé', $item['reason_label']);
        $this->assertSame('Un des deux pots est arrivé fendu.', $item['message']);
        $this->assertCount(1, $item['damage_photos']);
        $this->assertStringContainsString('/product-photos/', $item['damage_photos'][0]['photo_url']);
        $this->assertArrayHasKey('product_photos', $item);
        $this->get($item['damage_photos'][0]['photo_url'])->assertOk();
        // Délais arrêtés : aucune échéance ne court, la fiche le dit au lieu d'une date périmée.
        $this->assertTrue($item['shipment']['deadlines_paused']);
        $this->assertNull($item['shipment']['face_deadline_at']);
    }

    public function test_the_producer_is_told_the_reason_and_never_the_message(): void
    {
        Mail::fake();
        $this->reportedDeal('paid_booking');

        $notice = Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'ugc_dispute_opened')->sole();
        $text = str_replace("\u{00A0}", ' ', json_encode($notice->data, JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertStringContainsString('Aïcha Dossou signale un problème sur « Coffret karité ».', $text);
        $this->assertStringContainsString('Le produit est abîmé', $text);
        $this->assertStringContainsString('Ses délais sont arrêtés pendant ce temps.', $text);
        $this->assertStringNotContainsString('fendu', $text);
        Mail::assertQueued(UgcDisputeMail::class, fn (UgcDisputeMail $mail): bool => ! str_contains(serialize($mail), 'fendu'));
        $this->assertDatabaseMissing('notifications', ['user_id' => $this->faceUser->id, 'type' => 'ugc_dispute_opened']);
    }

    public function test_the_producer_is_told_when_the_face_withdraws(): void
    {
        $this->reportedDeal('paid_booking');
        $this->actingAs($this->faceUser)->postJson("/api/v1/face/disputes/{$this->dispute()->uuid}/withdraw")->assertOk();

        $notice = Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'ugc_dispute_withdrawn')->sole();
        $this->assertStringContainsString('Le litige est fermé et le deal continue.', str_replace("\u{00A0}", ' ', (string) $notice->data['message']));

        $history = $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes/history')->assertOk()->json('data.0');
        $this->assertStringContainsString('signalement abandonné', str_replace("\u{00A0}", ' ', json_encode($history, JSON_UNESCAPED_UNICODE) ?: ''));
    }

    private function reportedDeal(string $form): Booking|Candidature
    {
        $deal = $this->makeReceivedDeal($form, ['recu_le' => '2026-12-18 10:05:00']);
        $this->reportDamagedProduct($deal)->assertCreated();

        return $deal;
    }

    private function dispute(): UgcDispute
    {
        return UgcDispute::query()->where('type', UgcDisputeType::ProductDamaged)->sole();
    }

    private function resolvedMessage(int $userId): string
    {
        return str_replace(["\u{00A0}", "\u{202F}"], ' ', (string) Notification::query()
            ->where('user_id', $userId)->where('type', 'ugc_dispute_resolved')->sole()->data['message']);
    }
}
