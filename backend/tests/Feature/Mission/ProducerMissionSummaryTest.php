<?php

declare(strict_types=1);

namespace Tests\Feature\Mission;

use App\Enums\AttendanceStatus;
use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\FinancialEventType;
use App\Enums\MissionPaymentStatus;
use App\Enums\MissionStatus;
use App\Enums\PriceReviewStatus;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\Face;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\MissionPayment;
use App\Models\MissionPaymentCandidature;
use App\Models\Producer;
use App\Models\Rating;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Lot C1 : `summary` sur GET /producer/missions/{mission} (barre d'étapes en un appel).
 */
class ProducerMissionSummaryTest extends TestCase
{
    use RefreshDatabase;

    private User $producerUser;

    private Producer $producer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->producer = Producer::factory()->create();
        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $this->producer->id,
        ]);
    }

    /** @param array<string, mixed> $attrs */
    private function mission(MissionStatus $status, array $attrs = []): Mission
    {
        return Mission::factory()->create(array_merge([
            'producer_id' => $this->producer->id,
            'status' => $status,
            'nombre_faces_voulu' => 3,
            'date_tournage' => now()->addDays(10)->toDateString(),
        ], $attrs));
    }

    private function ugcMission(MissionStatus $status): Mission
    {
        return $this->mission($status, [
            'type_mission' => 'ugc',
            'commission_ugc' => 5000,
            'date_tournage' => null,
            'date_limite_candidature' => now()->addDays(5)->toDateString(),
        ]);
    }

    private function candidature(Mission $mission, CandidatureStatus $status): Candidature
    {
        return Candidature::factory()->create([
            'mission_id' => $mission->id,
            'face_id' => Face::factory()->create()->id,
            'status' => $status,
        ]);
    }

    private function payment(Mission $mission, MissionPaymentStatus $status, int $faces = 1): MissionPayment
    {
        return MissionPayment::create([
            'mission_id' => $mission->id,
            'producer_id' => $this->producer->id,
            'nombre_faces_retenues' => $faces,
            'budget_par_face' => 100000,
            'montant_sous_total' => 100000 * $faces,
            'commission_producteur' => 10000 * $faces,
            'montant_total_producteur' => 110000 * $faces,
            'commission_faces_total' => 10000 * $faces,
            'montant_total_faces' => 90000 * $faces,
            'status' => $status,
            'paid_at' => $status === MissionPaymentStatus::Paid ? now()->subDay() : null,
        ]);
    }

    private function entry(MissionPayment $payment, Candidature $candidature, EscrowStatus $escrow = EscrowStatus::Locked, AttendanceStatus $attendance = AttendanceStatus::Pending): MissionPaymentCandidature
    {
        return MissionPaymentCandidature::create([
            'mission_payment_id' => $payment->id,
            'candidature_id' => $candidature->id,
            'face_id' => $candidature->face_id,
            'montant_face_recoit' => 90000,
            'escrow_status' => $escrow,
            'attendance_status' => $attendance,
            'locked_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function summary(Mission $mission): array
    {
        return $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/missions/{$mission->uuid}")
            ->assertOk()
            ->json('data.summary');
    }

    public function test_non_owner_producer_gets_403_and_no_summary(): void
    {
        $mission = $this->mission(MissionStatus::Published);
        $otherProducer = Producer::factory()->create();
        $other = User::factory()->create(['userable_type' => Producer::class, 'userable_id' => $otherProducer->id]);

        $this->actingAs($other)->getJson("/api/v1/producer/missions/{$mission->uuid}")->assertForbidden();
    }

    public function test_summary_is_absent_from_the_list_endpoint(): void
    {
        $this->mission(MissionStatus::Published);

        $row = $this->actingAs($this->producerUser)->getJson('/api/v1/producer/missions')->assertOk()->json('data.0');

        $this->assertArrayNotHasKey('summary', $row);
    }

    public function test_candidature_counts_cover_every_status(): void
    {
        $mission = $this->mission(MissionStatus::Published);
        $this->candidature($mission, CandidatureStatus::Pending);
        $this->candidature($mission, CandidatureStatus::Pending);
        $this->candidature($mission, CandidatureStatus::Accepted);
        $this->candidature($mission, CandidatureStatus::Rejected);

        $summary = $this->summary($mission);

        $this->assertSame([
            'pending' => 2, 'accepted' => 1, 'confirmed' => 0, 'in_progress' => 0,
            'completed' => 0, 'rejected' => 1, 'cancelled' => 0, 'expired' => 0,
        ], $summary['candidatures']);
    }

    public function test_selection_and_payment_fields_for_a_paid_mission(): void
    {
        $mission = $this->mission(MissionStatus::Closed);
        $payment = $this->payment($mission, MissionPaymentStatus::Paid, 3);
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Confirmed));
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Accepted));
        $freed = $this->entry($payment, $this->candidature($mission, CandidatureStatus::Expired));
        $freed->update(['freed_at' => now()]);

        $summary = $this->summary($mission);

        $this->assertSame(['faces_wanted' => 3, 'faces_selected' => 3, 'faces_confirmed' => 1, 'freed_places' => 1], $summary['selection']);
        $this->assertSame('paid', $summary['payment']['status']);
        $this->assertNull($summary['payment']['expires_at']);
        $this->assertNotNull($summary['payment']['paid_at']);
        $this->assertSame(330000, $summary['payment']['montant_total_producteur']);
    }

    public function test_pending_payment_exposes_expiry_and_has_no_attendance(): void
    {
        $mission = $this->mission(MissionStatus::PendingPayment);
        $payment = $this->payment($mission, MissionPaymentStatus::Pending);
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Accepted));

        $summary = $this->summary($mission);

        $this->assertSame('pending', $summary['payment']['status']);
        $this->assertSame(
            $payment->created_at->copy()->addHours(\App\Services\MissionPaymentService::SELECTION_PAYMENT_WINDOW_HOURS)->toIso8601String(),
            $summary['payment']['expires_at'],
        );
        $this->assertNull($summary['payment']['paid_at']);
        $this->assertNull($summary['attendance']);
        $this->assertSame(1, $summary['selection']['faces_selected']);
    }

    public function test_mission_without_payment_has_null_payment_fields(): void
    {
        $summary = $this->summary($this->mission(MissionStatus::Published));

        $this->assertSame(['status' => null, 'expires_at' => null, 'paid_at' => null, 'montant_total_producteur' => null], $summary['payment']);
        $this->assertNull($summary['attendance']);
        $this->assertNull($summary['ugc_deliverables']);
    }

    public function test_attendance_counts_exclude_expired_and_unlocked_entries(): void
    {
        $mission = $this->mission(MissionStatus::Closed, ['date_tournage' => now()->subDay()->toDateString()]);
        $payment = $this->payment($mission, MissionPaymentStatus::Paid, 5);
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Confirmed));
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Confirmed), EscrowStatus::Released, AttendanceStatus::Present);
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Confirmed), EscrowStatus::Locked, AttendanceStatus::Absent);
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Confirmed), EscrowStatus::Locked, AttendanceStatus::Disputed);
        // Expirée : exclue du comptage.
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Expired), EscrowStatus::Refunded);
        // Transférée : exclue (ni Locked, Released, Refunded).
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Confirmed), EscrowStatus::Transferred);

        $attendance = $this->summary($mission)['attendance'];

        $this->assertSame(1, $attendance['pending']);
        $this->assertSame(1, $attendance['present']);
        $this->assertSame(1, $attendance['absent']);
        $this->assertSame(1, $attendance['disputed']);
        $this->assertTrue($attendance['can_mark']);
        $this->assertNotNull($attendance['opens_at']);
    }

    public function test_attendance_cannot_be_marked_before_the_shooting_day(): void
    {
        $mission = $this->mission(MissionStatus::Closed);
        $payment = $this->payment($mission, MissionPaymentStatus::Paid);
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Confirmed));

        $attendance = $this->summary($mission)['attendance'];

        $this->assertFalse($attendance['can_mark']);
        $this->assertSame(
            $mission->shootingDayStartsAt()->toIso8601String(),
            $attendance['opens_at'],
        );
    }

    public function test_ugc_deliverables_are_counted_for_ugc_missions(): void
    {
        $mission = $this->ugcMission(MissionStatus::Closed);
        $a = $this->candidature($mission, CandidatureStatus::InProgress);
        $b = $this->candidature($mission, CandidatureStatus::Completed);
        Deliverable::factory()->for($a, 'owner')->create();
        Deliverable::factory()->for($a, 'owner')->avis()->validated()->create();
        Deliverable::factory()->for($b, 'owner')->validated()->create();
        Deliverable::factory()->for($b, 'owner')->avis()->retoucheRequested()->create();
        // Autre mission : ne doit pas être comptée.
        $otherMission = $this->ugcMission(MissionStatus::Closed);
        Deliverable::factory()->for($this->candidature($otherMission, CandidatureStatus::InProgress), 'owner')->create();

        $this->assertSame(
            ['to_review' => 1, 'validated' => 2, 'retouche_requested' => 1],
            $this->summary($mission)['ugc_deliverables'],
        );
    }

    /** Signalement « produit abîmé » ouvert (#314) : la vidéo en attente ne peut pas être validée, elle n'est pas « à valider ». */
    public function test_a_video_paused_by_a_damaged_product_report_is_not_to_review(): void
    {
        $mission = $this->ugcMission(MissionStatus::Closed);
        $paused = $this->candidature($mission, CandidatureStatus::InProgress);
        $paused->shipment()->create(['tunnel_status' => UgcTunnelStatus::UnboxingInReview, 'deadlines_paused_at' => now()]);
        Deliverable::factory()->for($paused, 'owner')->create();
        $running = $this->candidature($mission, CandidatureStatus::InProgress);
        $running->shipment()->create(['tunnel_status' => UgcTunnelStatus::UnboxingInReview]);
        Deliverable::factory()->for($running, 'owner')->create();

        $this->assertSame(
            ['to_review' => 1, 'validated' => 0, 'retouche_requested' => 0],
            $this->summary($mission)['ugc_deliverables'],
        );
    }

    /** UGC payant : publiée sans commission ni MissionPayment, une entry sans parent par Face réglée. */
    private function paidUgcMission(MissionStatus $status = MissionStatus::Published): Mission
    {
        return $this->mission($status, [
            'type_mission' => 'ugc',
            'type_compensation' => 'hybrid',
            'commission_ugc' => null,
            'commission_paid_at' => null,
            'montant_remuneration' => 50000,
            'budget' => 50000,
            'date_tournage' => null,
            'date_limite_candidature' => now()->addDays(5)->toDateString(),
        ]);
    }

    private function ugcPlace(Mission $mission, CandidatureStatus $status, EscrowStatus $escrow): void
    {
        $candidature = $this->candidature($mission, $status);

        MissionPaymentCandidature::create([
            'mission_payment_id' => null,
            'candidature_id' => $candidature->id,
            'face_id' => $candidature->face_id,
            'montant_face_recoit' => 45000,
            'escrow_status' => $escrow,
            'attendance_status' => AttendanceStatus::Pending,
        ]);
    }

    public function test_ugc_places_expose_what_the_producer_paid_on_a_paid_ugc_mission(): void
    {
        $mission = $this->paidUgcMission();
        $this->ugcPlace($mission, CandidatureStatus::Confirmed, EscrowStatus::Locked);
        // Autre mission du même Producteur : jamais comptée ici.
        $this->ugcPlace($this->paidUgcMission(), CandidatureStatus::Confirmed, EscrowStatus::Locked);

        $summary = $this->summary($mission);

        $this->assertSame(
            ['locked' => 1, 'released' => 0, 'refunded' => 0, 'cout_par_face' => 55000, 'total_regle' => 55000],
            $summary['ugc_places'],
        );
        // Le contrat existant ne bouge pas : pas de MissionPayment, donc rien dans `payment`.
        $this->assertNull($summary['payment']['status']);
        $this->assertNull($summary['payment']['montant_total_producteur']);
    }

    public function test_ugc_places_do_not_count_an_unpaid_checkout_and_keep_refunded_places_apart(): void
    {
        $mission = $this->paidUgcMission();
        $this->ugcPlace($mission, CandidatureStatus::Pending, EscrowStatus::Pending);

        $this->assertSame(
            ['locked' => 0, 'released' => 0, 'refunded' => 0, 'cout_par_face' => 55000, 'total_regle' => 0],
            $this->summary($mission)['ugc_places'],
        );

        $this->ugcPlace($mission, CandidatureStatus::Completed, EscrowStatus::Released);
        $this->ugcPlace($mission, CandidatureStatus::Cancelled, EscrowStatus::Refunded);

        $this->assertSame(
            ['locked' => 0, 'released' => 1, 'refunded' => 1, 'cout_par_face' => 55000, 'total_regle' => 110000],
            $this->summary($mission)['ugc_places'],
        );
    }

    public function test_a_confirmed_place_without_a_parcel_is_to_send_while_the_mission_still_recruits(): void
    {
        $mission = $this->paidUgcMission();
        $this->ugcPlace($mission, CandidatureStatus::Accepted, EscrowStatus::Locked);
        $this->assertSame(0, $this->summary($mission)['ugc_shipments_to_send']);

        $this->ugcPlace($mission, CandidatureStatus::Confirmed, EscrowStatus::Locked);
        $this->assertSame(1, $this->summary($mission)['ugc_shipments_to_send']);
        $this->assertTrue(Mission::query()->toProcessForProducer($this->producer->id)->whereKey($mission->id)->exists());

        $mission->candidatures()->where('status', CandidatureStatus::Confirmed)->firstOrFail()->shipment()->create([
            'transporteur' => 'Gozem', 'numero_suivi' => 'GZ-1', 'tunnel_status' => 'shipped', 'shipped_at' => now(), 'destinataire_nom' => 'Face Test',
        ]);
        $this->assertSame(0, $this->summary($mission)['ugc_shipments_to_send']);
    }

    public function test_a_product_only_place_is_to_send_until_the_commission_is_given_back(): void
    {
        $mission = $this->mission(MissionStatus::Closed, ['type_mission' => 'ugc', 'type_compensation' => 'product', 'commission_ugc' => 2500, 'commission_paid_at' => now()]);
        $this->candidature($mission, CandidatureStatus::Confirmed);
        $url = "/api/v1/producer/missions/{$mission->uuid}";
        $this->assertSame(1, $this->summary($mission)['ugc_shipments_to_send']);
        $this->actingAs($this->producerUser)->getJson($url)->assertJsonPath('data.commission_refund', null);

        $mission->update(['commission_refund_requested_at' => now()]);
        $this->assertSame(0, $this->summary($mission)['ugc_shipments_to_send']);
        $this->actingAs($this->producerUser)->getJson($url)->assertJsonPath('data.commission_refund', 'requested');

        $mission->update(['commission_refunded_at' => now()]);
        $this->actingAs($this->producerUser)->getJson($url)->assertJsonPath('data.commission_refund', 'done');
    }

    /** Paiement arrivé trop tard : tout est rendu, rien n'est réglé. Place libérée : WeAct garde sa part, le total reste. */
    public function test_a_payment_given_back_in_full_leaves_the_total_paid(): void
    {
        $mission = $this->paidUgcMission();
        $this->ugcPlace($mission, CandidatureStatus::Cancelled, EscrowStatus::Refunded);
        $this->ugcPlace($mission, CandidatureStatus::Cancelled, EscrowStatus::Refunded);
        [$late, $released] = MissionPaymentCandidature::query()->whereNull('mission_payment_id')->orderBy('id')->get()->all();
        foreach ([[$late, 55000], [$released, $released->montant_face_recoit]] as [$entry, $amount]) {
            FinancialEvent::create([
                'type' => FinancialEventType::Refund,
                'amount' => $amount,
                'status' => 'completed',
                'idempotency_key' => FinancialEvent::missionPlaceKeyPrefix(FinancialEventType::Refund).$entry->id,
            ]);
        }

        $this->assertSame(
            ['locked' => 0, 'released' => 0, 'refunded' => 2, 'cout_par_face' => 55000, 'total_regle' => 55000],
            $this->summary($mission)['ugc_places'],
        );
    }

    public function test_ugc_places_are_null_outside_paid_ugc_missions(): void
    {
        $this->assertNull($this->summary($this->ugcMission(MissionStatus::Published))['ugc_places']);
        $this->assertNull($this->summary($this->mission(MissionStatus::Published))['ugc_places']);
    }

    public function test_completion_blocker_exposes_the_reason(): void
    {
        $blocked = $this->mission(MissionStatus::Closed);
        $summary = $this->summary($blocked);
        $this->assertSame('Le paiement doit être confirmé avant de terminer la mission', $summary['completion_blocker']);

        $ready = $this->mission(MissionStatus::Closed);
        $payment = $this->payment($ready, MissionPaymentStatus::Paid);
        $this->entry($payment, $this->candidature($ready, CandidatureStatus::Confirmed));
        $this->assertNull($this->summary($ready)['completion_blocker']);
    }

    public function test_can_edit_matches_the_frontend_rule(): void
    {
        $this->assertTrue($this->summary($this->mission(MissionStatus::Draft))['can_edit']);
        $this->assertTrue($this->summary($this->mission(MissionStatus::Published))['can_edit']);
        $this->assertFalse($this->summary($this->mission(MissionStatus::Closed))['can_edit']);
        $this->assertFalse($this->summary($this->mission(MissionStatus::PendingPayment))['can_edit']);
        $this->assertFalse($this->summary($this->ugcMission(MissionStatus::Published))['can_edit']);
        $this->assertFalse($this->summary($this->ugcMission(MissionStatus::Draft))['can_edit']);
    }

    public function test_step_recruiting_for_published_and_for_manually_closed_without_payment(): void
    {
        $this->assertSame('recruiting', $this->summary($this->mission(MissionStatus::Published))['step']);
        $this->assertSame('recruiting', $this->summary($this->mission(MissionStatus::Closed))['step']);
    }

    public function test_step_payment(): void
    {
        $this->assertSame('payment', $this->summary($this->mission(MissionStatus::PendingPayment))['step']);
    }

    public function test_step_confirmations_when_a_selected_face_is_still_accepted(): void
    {
        $mission = $this->mission(MissionStatus::Closed);
        $payment = $this->payment($mission, MissionPaymentStatus::Paid, 2);
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Confirmed));
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Accepted));

        $this->assertSame('confirmations', $this->summary($mission)['step']);
    }

    public function test_step_ready_when_everyone_confirmed_before_shooting_day(): void
    {
        $mission = $this->mission(MissionStatus::Closed);
        $payment = $this->payment($mission, MissionPaymentStatus::Paid, 2);
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Confirmed));
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Confirmed));

        $this->assertSame('ready', $this->summary($mission)['step']);
    }

    public function test_step_attendance_on_shooting_day_and_when_pending_validation(): void
    {
        $today = $this->mission(MissionStatus::Closed, ['date_tournage' => now()->toDateString()]);
        $payment = $this->payment($today, MissionPaymentStatus::Paid);
        $this->entry($payment, $this->candidature($today, CandidatureStatus::Confirmed));
        $this->assertSame('attendance', $this->summary($today)['step']);

        $pending = $this->mission(MissionStatus::PendingAttendanceValidation, ['date_tournage' => now()->subDay()->toDateString()]);
        $this->assertSame('attendance', $this->summary($pending)['step']);
    }

    public function test_step_completed(): void
    {
        $this->assertSame('completed', $this->summary($this->mission(MissionStatus::Completed))['step']);
        $this->assertSame('completed', $this->summary($this->ugcMission(MissionStatus::Completed))['step']);
    }

    public function test_ugc_steps(): void
    {
        $this->assertSame('commission', $this->summary($this->ugcMission(MissionStatus::PendingPayment))['step']);
        $this->assertSame('recruiting', $this->summary($this->ugcMission(MissionStatus::Published))['step']);
        // Sans aucune Face engagée, pas de tunnel (#290).
        $this->assertSame('closed', $this->summary($this->ugcMission(MissionStatus::Closed))['step']);
        $closed = $this->ugcMission(MissionStatus::Closed);
        $this->candidature($closed, CandidatureStatus::Confirmed);
        $this->assertSame('tunnel', $this->summary($closed)['step']);

        // Recrutement fini (date limite passée) avec une Face engagée : tunnel.
        $over = $this->ugcMission(MissionStatus::Published);
        $over->update(['date_limite_candidature' => now()->subDays(3)->toDateString()]);
        $this->candidature($over, CandidatureStatus::InProgress);
        $this->assertSame('tunnel', $this->summary($over)['step']);
    }

    /** Mission produit seul sans preuve de prix (#316) : la commission ne se paie pas avant la vérification. */
    public function test_a_held_product_only_ugc_mission_is_at_the_price_review_step(): void
    {
        $pending = $this->ugcMission(MissionStatus::PendingPayment);
        $pending->update(['type_compensation' => 'product', 'price_review_status' => PriceReviewStatus::Pending]);
        $this->assertSame('price_review', $this->summary($pending)['step']);

        $refused = $this->ugcMission(MissionStatus::PendingPayment);
        $refused->update(['type_compensation' => 'product', 'price_review_status' => PriceReviewStatus::Refused]);
        $this->assertSame('price_review', $this->summary($refused)['step']);

        $approved = $this->ugcMission(MissionStatus::PendingPayment);
        $approved->update(['type_compensation' => 'product', 'price_review_status' => PriceReviewStatus::Approved]);
        $this->assertSame('commission', $this->summary($approved)['step']);
    }

    public function test_all_places_refunded_is_true_when_every_selected_face_failed(): void
    {
        $mission = $this->mission(MissionStatus::Closed);
        $payment = $this->payment($mission, MissionPaymentStatus::Paid, 2);
        foreach (range(1, 2) as $i) {
            $this->entry($payment, $this->candidature($mission, CandidatureStatus::Expired), EscrowStatus::Refunded);
        }

        $summary = $this->summary($mission);

        $this->assertTrue($summary['all_places_refunded']);
        // Même source de vérité que le refus de « Terminer » (Mission::completionBlocker).
        $this->assertSame(Mission::NO_FACE_CONFIRMED_MESSAGE, $summary['completion_blocker']);
    }

    public function test_all_places_refunded_is_false_while_one_face_is_still_engaged(): void
    {
        $mission = $this->mission(MissionStatus::Closed);
        $payment = $this->payment($mission, MissionPaymentStatus::Paid, 2);
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Expired), EscrowStatus::Refunded);
        $this->entry($payment, $this->candidature($mission, CandidatureStatus::Confirmed));

        $this->assertFalse($this->summary($mission)['all_places_refunded']);
    }

    public function test_all_places_refunded_is_false_for_a_mission_without_payment_or_still_published(): void
    {
        $this->assertFalse($this->summary($this->mission(MissionStatus::Published))['all_places_refunded']);
        $this->assertFalse($this->summary($this->mission(MissionStatus::Closed))['all_places_refunded']);
        $this->assertFalse($this->summary($this->ugcMission(MissionStatus::Closed))['all_places_refunded']);
    }

    public function test_faces_to_rate_counts_completed_candidatures_without_a_producer_rating(): void
    {
        $mission = $this->mission(MissionStatus::Completed);
        $rated = $this->candidature($mission, CandidatureStatus::Completed);
        $this->candidature($mission, CandidatureStatus::Completed);
        $this->candidature($mission, CandidatureStatus::Completed);
        $this->candidature($mission, CandidatureStatus::Rejected);

        $this->assertSame(3, $this->summary($mission)['faces_to_rate']);

        Rating::create([
            'candidature_id' => $rated->id,
            'rater_id' => $this->producerUser->id,
            'rated_id' => $rated->face_id,
            'rated_type' => Face::class,
            'score' => 5,
        ]);

        $this->assertSame(2, $this->summary($mission)['faces_to_rate']);
    }

    public function test_faces_to_rate_ignores_the_face_side_rating(): void
    {
        $mission = $this->mission(MissionStatus::Completed);
        $candidature = $this->candidature($mission, CandidatureStatus::Completed);
        $faceUser = User::factory()->create(['userable_type' => Face::class, 'userable_id' => $candidature->face_id]);
        Rating::create([
            'candidature_id' => $candidature->id,
            'rater_id' => $faceUser->id,
            'rated_id' => $this->producer->id,
            'rated_type' => Producer::class,
            'score' => 4,
        ]);

        $this->assertSame(1, $this->summary($mission)['faces_to_rate']);
    }

    public function test_faces_to_rate_is_zero_without_completed_candidatures(): void
    {
        $mission = $this->mission(MissionStatus::Published);
        $this->candidature($mission, CandidatureStatus::Confirmed);

        $this->assertSame(0, $this->summary($mission)['faces_to_rate']);
    }

    /**
     * Mesuré : 21 requêtes (≈ 17 avant C1 : auth, mission, ratings Producer, completionBlocker...).
     * Le résumé ajoute 3 requêtes ; completionBlocker et has_paid_payment ne sont plus rejoués.
     * Le bloc date_change (changement de date) en ajoute 1 : la liste des demandes de la mission.
     */
    public function test_show_query_count_is_bounded(): void
    {
        $mission = $this->mission(MissionStatus::Closed, ['date_tournage' => now()->subDay()->toDateString()]);
        $payment = $this->payment($mission, MissionPaymentStatus::Paid, 3);
        for ($i = 0; $i < 3; $i++) {
            $this->entry($payment, $this->candidature($mission, CandidatureStatus::Confirmed));
        }

        $this->actingAs($this->producerUser);
        DB::enableQueryLog();
        $this->getJson("/api/v1/producer/missions/{$mission->uuid}")->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(21, $count, "show a exécuté {$count} requêtes");
    }
}
