<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\DisputeResolutionOutcome;
use App\Enums\MissionStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\UgcDispute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Les messages de litige sont des données personnelles de leur auteur (#267) : exportés pour
 * lui seul, effacés à la suppression du compte, sur tous les chemins de suppression.
 */
class UgcDisputeMessagePrivacyTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const PRODUCER_MESSAGE = 'Les photos montrent un tube en plastique d’une autre marque.';

    private const FACE_MESSAGE = 'Le transporteur ne répond plus depuis trois jours.';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        $this->freezeSecond();
        $this->setUpDisputeParties();
    }

    /**
     * Deal produit seul avec un litige de chaque partie (types différents, donc deux lignes).
     *
     * @return array{0: Booking|Candidature, 1: UgcDispute, 2: UgcDispute}
     */
    private function dealWithBothDisputes(string $form = 'product_booking'): array
    {
        $deal = $this->makeReceivedDeal($form);
        $byProducer = $this->makeDispute($deal, UgcDisputeType::ReceptionContested);
        $byFace = $this->makeDispute($deal, UgcDisputeType::ProductNotReceived);

        return [$deal, $byProducer, $byFace];
    }

    /** Un litige ouvert retient les deux comptes (UgcDisputeAccountDeletionTest). */
    private function close(Booking|Candidature $deal): void
    {
        $deal->ugcDisputes()->update(['status' => UgcDisputeStatus::Withdrawn, 'withdrawn_at' => now()]);
    }

    /** Un deal terminé : aucune garde d'argent ne bloque alors la suppression du compte. */
    private function finish(Booking|Candidature $deal): void
    {
        if ($deal instanceof Booking) {
            $deal->update(['status' => BookingStatus::Completed]);

            return;
        }

        $deal->update(['status' => CandidatureStatus::Completed]);
        $deal->mission->update(['status' => MissionStatus::Completed]);
    }

    // --- Export ---

    public function test_the_face_export_holds_the_disputes_the_face_wrote_and_none_of_the_producers(): void
    {
        [$deal, , $byFace] = $this->dealWithBothDisputes();
        $byFace->update(['status' => UgcDisputeStatus::Resolved, 'outcome' => DisputeResolutionOutcome::FavorFace,
            'admin_note' => 'Colis retrouvé chez le transporteur.', 'resolved_at' => now()->addDay()]);

        $response = $this->actingAs($this->faceUser)->getJson('/api/v1/user/data-export')->assertOk();

        $disputes = $response->json('data.ugc_disputes');
        $this->assertCount(1, $disputes);
        $this->assertSame([
            'type' => 'product_not_received',
            'reason' => null,
            'message' => self::FACE_MESSAGE,
            'status' => 'resolved',
            'opened_at' => $byFace->opened_at->toIso8601String(),
            'withdrawn_at' => null,
            'resolved_at' => $byFace->fresh()->resolved_at->toIso8601String(),
            'outcome' => 'favor_face',
            'admin_note' => 'Colis retrouvé chez le transporteur.',
        ], $disputes[0]);
        $this->assertStringNotContainsString('tube en plastique', $response->getContent());
    }

    public function test_the_producer_export_holds_the_disputes_the_producer_wrote_and_none_of_the_faces(): void
    {
        $this->dealWithBothDisputes();

        $response = $this->actingAs($this->producerUser)->getJson('/api/v1/user/data-export')->assertOk();

        $disputes = $response->json('data.ugc_disputes');
        $this->assertCount(1, $disputes);
        $this->assertSame('reception_contested', $disputes[0]['type']);
        $this->assertSame('different_product', $disputes[0]['reason']);
        $this->assertSame(self::PRODUCER_MESSAGE, $disputes[0]['message']);
        $this->assertStringNotContainsString('transporteur ne répond plus', $response->getContent());
    }

    public function test_the_export_never_shows_a_dispute_of_a_deal_where_the_person_is_not_a_party(): void
    {
        $this->dealWithBothDisputes('product_mission');
        $stranger = \App\Models\User::factory()->create([
            'userable_type' => \App\Models\Face::class,
            'userable_id' => \App\Models\Face::factory()->create()->id,
        ]);

        $response = $this->actingAs($stranger)->getJson('/api/v1/user/data-export')->assertOk();

        $this->assertSame([], $response->json('data.ugc_disputes'));
        $this->assertStringNotContainsString('tube en plastique', $response->getContent());
    }

    // --- Suppression du compte par la personne ---

    public function test_deleting_a_face_account_erases_its_messages_and_keeps_the_trace_and_the_producers_message(): void
    {
        [$deal, $byProducer, $byFace] = $this->dealWithBothDisputes();
        $this->close($deal);
        $byFace->update(['status' => UgcDisputeStatus::Resolved, 'outcome' => DisputeResolutionOutcome::FavorFace,
            'admin_note' => 'Colis retrouvé.', 'refunded_amount' => 0, 'resolved_at' => now()]);

        $this->actingAs($this->faceUser)
            ->deleteJson('/api/v1/user/account', ['password' => 'password'])
            ->assertOk();

        $byFace->refresh();
        $this->assertNull($byFace->message);
        $this->assertSame(UgcDisputeStatus::Resolved, $byFace->status);
        $this->assertSame(DisputeResolutionOutcome::FavorFace, $byFace->outcome);
        $this->assertSame('Colis retrouvé.', $byFace->admin_note);
        $this->assertSame(0, $byFace->refunded_amount);
        $this->assertSame(self::PRODUCER_MESSAGE, $byProducer->fresh()->message);
    }

    public function test_deleting_a_producer_account_erases_its_messages_and_keeps_those_of_the_face(): void
    {
        [$deal, $byProducer, $byFace] = $this->dealWithBothDisputes();
        $this->finish($deal);
        $this->close($deal);

        $this->actingAs($this->producerUser)
            ->deleteJson('/api/v1/user/account', ['password' => 'password'])
            ->assertOk();

        $this->assertNull($byProducer->fresh()->message);
        $this->assertSame(UgcDisputeStatus::Withdrawn, $byProducer->fresh()->status);
        $this->assertSame(self::FACE_MESSAGE, $byFace->fresh()->message);
    }

    // --- Suppression par l'admin ---

    public function test_an_admin_deleting_a_face_erases_its_messages_before_the_author_key_is_lost(): void
    {
        [$deal, $byProducer, $byFace] = $this->dealWithBothDisputes();
        $this->finish($deal);
        $this->close($deal);
        $token = Admin::factory()->create()->createToken('admin-token', ['2fa'])->plainTextToken;

        $this->withToken($token)->deleteJson("/api/v1/admin/faces/{$this->face->uuid}")->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $this->faceUser->id]);
        $this->assertNull($byFace->fresh()->opened_by_user_id);
        $this->assertNull($byFace->fresh()->message);
        // Le deal est purgé avec la Face : la ligne orpheline ne garde aucun message.
        $this->assertNull($byProducer->fresh()->message);
        $this->assertSame(UgcDisputeStatus::Withdrawn, $byFace->fresh()->status);
    }

    public function test_an_admin_deleting_a_producer_erases_its_messages_and_those_of_the_orphaned_deal(): void
    {
        [$bookingDeal, $bookingByProducer, $bookingByFace] = $this->dealWithBothDisputes('product_booking');
        [$missionDeal, $missionByProducer, $missionByFace] = $this->dealWithBothDisputes('product_mission');
        $this->finish($bookingDeal);
        $this->finish($missionDeal);
        $this->close($bookingDeal);
        $this->close($missionDeal);
        $token = Admin::factory()->create()->createToken('admin-token', ['2fa'])->plainTextToken;

        $this->withToken($token)->deleteJson("/api/v1/admin/producers/{$this->producer->uuid}")->assertOk();

        foreach ([$bookingByProducer, $bookingByFace, $missionByProducer, $missionByFace] as $dispute) {
            $this->assertNull($dispute->fresh()->message, "Message gardé : {$dispute->uuid}");
        }
        $this->assertSame(4, UgcDispute::query()->where('status', UgcDisputeStatus::Withdrawn)->count());
    }

    public function test_deleting_a_mission_leaves_its_disputes_without_any_message(): void
    {
        [$deal, $byProducer, $byFace] = $this->dealWithBothDisputes('product_mission');
        // Une mission ne se supprime pas tant qu'un litige est ouvert.
        $this->close($deal);

        $this->actingAs($this->producerUser)
            ->deleteJson("/api/v1/producer/missions/{$deal->mission->uuid}")
            ->assertOk();

        $this->assertDatabaseMissing('missions', ['id' => $deal->mission_id]);
        $this->assertNull($byProducer->fresh()->message);
        $this->assertNull($byFace->fresh()->message);
        $this->assertSame(UgcDisputeStatus::Withdrawn, $byFace->fresh()->status);
    }

    // --- Page admin ---

    public function test_an_admin_deciding_too_late_sees_the_message_erased_and_the_deleted_author(): void
    {
        [$deal, $byProducer, $byFace] = $this->dealWithBothDisputes();
        $this->close($deal);
        $this->actingAs($this->faceUser)
            ->deleteJson('/api/v1/user/account', ['password' => 'password'])
            ->assertOk();

        $erased = $this->decideTooLate($byFace);
        $this->assertNull($erased['message']);
        $this->assertTrue($erased['message_erased']);
        $this->assertSame('Supprimé Utilisateur', $erased['opened_by_name']);

        $kept = $this->decideTooLate($byProducer);
        $this->assertSame(self::PRODUCER_MESSAGE, $kept['message']);
        $this->assertFalse($kept['message_erased']);
    }

    /**
     * Le litige fermé entre-temps, tel que la page admin le reçoit.
     *
     * @return array<string, mixed>
     */
    private function decideTooLate(UgcDispute $dispute): array
    {
        return $this->actingAs(Admin::factory()->create())
            ->postJson("/api/v1/admin/ugc/disputes/{$dispute->uuid}/resolve", [
                'outcome' => 'favor_face',
                'notes' => 'Les photos montrent bien le coffret.',
                'expected_refund' => 0,
            ])
            ->assertStatus(409)
            ->json('error.dispute');
    }
}
