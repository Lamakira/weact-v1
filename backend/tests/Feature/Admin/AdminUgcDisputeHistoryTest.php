<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AdminRole;
use App\Enums\DisputeResolutionOutcome;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\UgcDispute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Historique des litiges UGC (#275) : litiges tranchés ou retirés, du plus récent au plus ancien.
 */
class AdminUgcDisputeHistoryTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const URL = '/api/v1/admin/ugc/disputes/history';

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->setUpDisputeParties();
        $this->admin = Admin::factory()->create(['role' => AdminRole::Admin, 'name' => 'Afi Mensah']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function resolved(string $form, array $attributes = [], UgcDisputeType $type = UgcDisputeType::ReceptionContested): UgcDispute
    {
        return $this->makeDispute($this->makeReceivedDeal($form), $type, [
            'status' => UgcDisputeStatus::Resolved,
            'outcome' => DisputeResolutionOutcome::FavorProducer,
            'admin_note' => 'Le coffret reçu est en bois, pas en plastique.',
            'resolved_by_admin_id' => $this->admin->id,
            'refunded_amount' => 36000,
            'resolved_at' => now()->subHour(),
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function withdrawn(string $form, array $attributes = [], UgcDisputeType $type = UgcDisputeType::ReceptionContested): UgcDispute
    {
        return $this->makeDispute($this->makeReceivedDeal($form), $type, [
            'status' => UgcDisputeStatus::Withdrawn,
            'withdrawn_at' => now()->subHour(),
            ...$attributes,
        ]);
    }

    /**
     * @return list<string>
     */
    private function ids(string $query = ''): array
    {
        $this->actingAs($this->admin);

        return array_column($this->getJson(self::URL.$query)->assertOk()->json('data'), 'id');
    }

    public function test_only_an_admin_reads_the_history(): void
    {
        $editor = Admin::factory()->create(['role' => AdminRole::Editor]);

        foreach ([$editor, $this->producerUser, $this->faceUser] as $user) {
            $this->actingAs($user);
            $this->getJson(self::URL)->assertForbidden();
        }
    }

    public function test_resolved_and_withdrawn_disputes_are_listed_but_open_ones_are_not(): void
    {
        $resolved = $this->resolved('paid_booking');
        $withdrawn = $this->withdrawn('product_mission');
        $this->makeDispute($this->makeReceivedDeal('product_booking'));

        $this->assertEqualsCanonicalizing([$resolved->uuid, $withdrawn->uuid], $this->ids());
    }

    public function test_the_history_goes_from_the_latest_closing_to_the_oldest_whatever_the_way_it_closed(): void
    {
        $old = $this->resolved('paid_booking', ['resolved_at' => now()->subDays(5)]);
        $newWithdrawn = $this->withdrawn('product_booking', ['withdrawn_at' => now()->subHour()]);
        $middle = $this->resolved('paid_mission', ['resolved_at' => now()->subDay()]);

        $this->assertSame([$newWithdrawn->uuid, $middle->uuid, $old->uuid], $this->ids());
    }

    public function test_disputes_closed_at_the_same_instant_are_ordered_by_id_descending(): void
    {
        $first = $this->resolved('paid_booking', ['resolved_at' => now()]);
        $second = $this->resolved('product_booking', ['resolved_at' => now()]);

        $this->assertSame([$second->uuid, $first->uuid], $this->ids());
    }

    public function test_a_resolved_row_carries_the_decision_its_reason_the_amount_and_the_author(): void
    {
        $dispute = $this->resolved('paid_booking', ['resolved_at' => '2026-12-16 15:10:00']);

        $this->actingAs($this->admin);
        $row = $this->getJson(self::URL)->assertOk()->json('data.0');

        $this->assertSame([
            'id' => $dispute->uuid,
            'type' => 'reception_contested',
            'type_label' => 'Réception contestée',
            'deal_kind_label' => 'Booking',
            'formula_label' => 'UGC payant',
            'face' => ['id' => $this->face->uuid, 'display_name' => 'Aïcha Dossou'],
            'producer' => ['id' => $this->producer->uuid, 'display_name' => 'Nala Cosmétiques'],
            'status' => 'resolved',
            'status_label' => 'Litige tranché',
            'decision_label' => 'Raison au Producteur',
            'admin_note' => 'Le coffret reçu est en bois, pas en plastique.',
            'refunded_amount' => 36000,
            'closed_at' => '2026-12-16T15:10:00+00:00',
            'closed_by' => ['role' => 'admin', 'name' => 'Afi Mensah'],
        ], $row);
    }

    public function test_a_decision_in_favor_of_the_face_shows_a_refund_of_zero_not_a_missing_amount(): void
    {
        $this->resolved('product_booking', [
            'outcome' => DisputeResolutionOutcome::FavorFace,
            'refunded_amount' => 0,
        ]);

        $this->actingAs($this->admin);
        $row = $this->getJson(self::URL)->assertOk()->json('data.0');

        $this->assertSame('Raison à la Face', $row['decision_label']);
        $this->assertSame(0, $row['refunded_amount']);
        $this->assertSame('UGC produit seul', $row['formula_label']);
    }

    public function test_a_withdrawal_says_who_withdrew_it_without_admin_reason_and_refunds_zero(): void
    {
        $this->withdrawn('paid_booking', [
            'withdrawn_at' => '2026-12-06 12:10:00',
            'admin_note' => 'Note qui ne doit pas sortir.',
            'refunded_amount' => 0,
        ]);

        $this->actingAs($this->admin);
        $row = $this->getJson(self::URL)->assertOk()->json('data.0');

        $this->assertSame('withdrawn', $row['status']);
        $this->assertSame('Litige retiré', $row['status_label']);
        $this->assertSame("Retiré\u{00A0}: contestation abandonnée", $row['decision_label']);
        $this->assertNull($row['admin_note']);
        $this->assertSame(0, $row['refunded_amount']);
        $this->assertSame('2026-12-06T12:10:00+00:00', $row['closed_at']);
        $this->assertSame(['role' => 'producer', 'name' => 'Nala Cosmétiques'], $row['closed_by']);
    }

    /** Par le vrai chemin : la Face signale, l'admin tranche, l'historique le dit. */
    public function test_a_not_received_report_decided_shows_the_outcome_and_the_amount(): void
    {
        $this->reportNotReceived($this->makeShippedDeal('paid_booking'), 'Aucun colis.')->assertCreated();
        $dispute = UgcDispute::query()->sole();
        $this->actingAs($this->admin)->postJson("/api/v1/admin/ugc/disputes/{$dispute->uuid}/resolve", [
            'outcome' => 'favor_face',
            'notes' => 'Le transporteur confirme la perte.',
            'expected_refund' => 36000,
        ])->assertOk();

        $row = $this->getJson(self::URL)->assertOk()->json('data.0');

        $this->assertSame('Produit non reçu', $row['type_label']);
        $this->assertSame('Raison à la Face', $row['decision_label']);
        $this->assertSame(36000, $row['refunded_amount']);
        $this->assertSame('Le transporteur confirme la perte.', $row['admin_note']);
        $this->assertSame('admin', $row['closed_by']['role']);
    }

    public function test_a_not_received_report_withdrawn_is_closed_by_the_face_who_confirmed_reception(): void
    {
        $this->withdrawn('product_mission', type: UgcDisputeType::ProductNotReceived);

        $this->actingAs($this->admin);
        $row = $this->getJson(self::URL)->assertOk()->json('data.0');

        $this->assertSame('Produit non reçu', $row['type_label']);
        $this->assertSame('Mission', $row['deal_kind_label']);
        $this->assertSame("Retiré\u{00A0}: réception confirmée", $row['decision_label']);
        $this->assertSame(['role' => 'face', 'name' => 'Aïcha Dossou'], $row['closed_by']);
    }

    public function test_the_message_of_the_report_never_appears_in_the_history(): void
    {
        $this->resolved('paid_booking');
        $this->withdrawn('paid_mission');

        $this->actingAs($this->admin);
        $response = $this->getJson(self::URL)->assertOk();

        $this->assertStringNotContainsString('tube en plastique', (string) $response->getContent());
        foreach ($response->json('data') as $row) {
            $this->assertArrayNotHasKey('message', $row);
            $this->assertArrayNotHasKey('message_erased', $row);
            $this->assertArrayNotHasKey('options', $row);
        }
    }

    public function test_a_dispute_whose_deal_was_deleted_stays_with_its_decision_and_its_money(): void
    {
        $dispute = $this->resolved('paid_booking', ['refunded_amount' => 36000]);
        Booking::query()->whereKey($dispute->owner_id)->delete();

        $this->actingAs($this->admin);
        $row = $this->getJson(self::URL)->assertOk()->json('data.0');

        $this->assertSame($dispute->uuid, $row['id']);
        $this->assertNull($row['face']);
        $this->assertNull($row['producer']);
        $this->assertNull($row['formula_label']);
        $this->assertNull($row['deal_kind_label']);
        $this->assertSame(36000, $row['refunded_amount']);
        $this->assertSame('Raison au Producteur', $row['decision_label']);
        $this->assertSame(['role' => 'admin', 'name' => 'Afi Mensah'], $row['closed_by']);
    }

    public function test_a_withdrawal_of_a_deleted_deal_names_the_role_only(): void
    {
        $dispute = $this->withdrawn('paid_booking');
        Booking::query()->whereKey($dispute->owner_id)->delete();

        $this->actingAs($this->admin);
        $row = $this->getJson(self::URL)->assertOk()->json('data.0');

        $this->assertSame(['role' => 'producer', 'name' => null], $row['closed_by']);
    }

    public function test_a_decision_by_a_deleted_admin_names_the_role_only(): void
    {
        $this->resolved('paid_booking', ['resolved_by_admin_id' => null]);

        $this->actingAs($this->admin);
        $row = $this->getJson(self::URL)->assertOk()->json('data.0');

        $this->assertSame(['role' => 'admin', 'name' => null], $row['closed_by']);
    }

    public function test_the_history_is_paginated_by_twenty_with_the_usual_meta(): void
    {
        foreach (range(1, 23) as $i) {
            $this->resolved('product_booking', ['resolved_at' => now()->subMinutes($i)]);
        }

        $this->actingAs($this->admin);
        $first = $this->getJson(self::URL)->assertOk();
        $second = $this->getJson(self::URL.'?page=2')->assertOk();

        $this->assertCount(20, $first->json('data'));
        $this->assertCount(3, $second->json('data'));
        $this->assertSame(['current_page' => 1, 'last_page' => 2, 'per_page' => 20, 'total' => 23], $first->json('meta'));
        $this->assertSame(2, $second->json('meta.current_page'));
        $this->assertEmpty(array_intersect(array_column($first->json('data'), 'id'), array_column($second->json('data'), 'id')));
        $this->getJson(self::URL.'?page=0')->assertUnprocessable();
        $this->getJson(self::URL.'?page=abc')->assertUnprocessable();
    }

    public function test_an_empty_history_answers_an_empty_page(): void
    {
        $this->actingAs($this->admin);
        $response = $this->getJson(self::URL)->assertOk();

        $this->assertSame([], $response->json('data'));
        $this->assertSame(0, $response->json('meta.total'));
    }

    public function test_the_number_of_queries_does_not_depend_on_the_number_of_rows(): void
    {
        $forms = ['product_booking', 'paid_booking', 'product_mission', 'paid_mission'];
        foreach ($forms as $form) {
            $this->resolved($form);
        }
        $this->withdrawn('paid_booking');

        $this->actingAs($this->admin);
        $this->getJson(self::URL)->assertOk(); // chauffe les caches de configuration
        $few = $this->countQueries();

        foreach (range(1, 3) as $_) {
            foreach ($forms as $form) {
                $this->resolved($form);
            }
            $this->withdrawn('product_mission', type: UgcDisputeType::ProductNotReceived);
        }
        $many = $this->countQueries();

        $this->assertSame($few, $many);
    }

    private function countQueries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson(self::URL)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    public function test_the_history_route_is_not_captured_by_a_parameter_route(): void
    {
        $this->actingAs($this->admin);

        $this->getJson(self::URL)->assertOk()->assertJsonStructure(['data', 'meta']);
        $this->assertSame(
            'admin.ugc-disputes.history',
            app('router')->getRoutes()->match(app('request')->create(self::URL, 'GET'))->getName(),
        );
    }
}
