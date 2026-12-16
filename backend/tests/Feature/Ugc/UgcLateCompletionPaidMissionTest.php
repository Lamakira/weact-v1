<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\CompensationType;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableValidationStatus;
use App\Enums\EscrowStatus;
use App\Enums\FinancialEventType;
use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Enums\UgcSuspensionReason;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\Deliverable;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\FinancialEvent;
use App\Models\ImageContract;
use App\Models\Mission;
use App\Models\MissionPaymentCandidature;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\Shipment;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\PlatformRevenueService;
use App\Services\Ugc\UgcDeliverableService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Mission UGC payante (hybride) : une Face suspendue pour retard peut finir en retard SANS être
 * payée, comme sur un booking. Le séquestre a déjà été rendu au Producteur par la suspension :
 * la reprise ne doit rien verser, et les deux vidéos doivent pouvoir être envoyées et validées.
 *
 * Tout l'état de départ est construit par le vrai chemin : le cron `ugc:process-deadlines`
 * suspend la Face, rien n'est posé à la main (sauf aux cas 5 et 6, qui testent un refus).
 */
class UgcLateCompletionPaidMissionTest extends TestCase
{
    use RefreshDatabase;

    private const NET = 14250;

    private Producer $producer;

    private User $producerUser;

    private Face $face;

    private User $faceUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
        Mail::fake();
        Storage::fake((string) config('ugc.storage_disk', 'local'));

        $this->producer = Producer::factory()->create();
        $this->producerUser = User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => $this->producer->id,
        ]);
        $this->face = Face::factory()->create(['prenom' => 'Aïcha', 'nom' => 'Bello', 'sexe' => 'femme']);
        $this->faceUser = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $this->face->id,
        ]);
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $this->face->id]);

        $this->mockDeliverableService();
    }

    // ===================================================================
    // Reprise puis fin en retard, sans versement
    // ===================================================================

    public function test_face_resumes_and_finishes_a_paid_mission_without_being_paid(): void
    {
        $candidature = $this->makeSuspendedPaidDeal(UgcSuspensionReason::AvisDeadlineMissed);
        $revenueBefore = app(PlatformRevenueService::class)->fromMissions();

        $this->resume()->assertOk();
        $this->assertSame(UgcTunnelStatus::AvisPending, $this->shipmentOf($candidature)->tunnel_status);

        $this->actingAs($this->faceUser)
            ->getJson("/api/v1/face/missions/{$candidature->mission->uuid}")
            ->assertOk();

        $this->sendVideo($candidature)->assertCreated();
        $this->validateAs($candidature, DeliverableKind::Avis)->assertOk();

        $this->assertFinishedWithoutPayment($candidature);
        $this->assertSame($revenueBefore, app(PlatformRevenueService::class)->fromMissions());
    }

    public function test_face_resumes_at_the_unboxing_and_goes_through_both_videos(): void
    {
        $candidature = $this->makeSuspendedPaidDeal(UgcSuspensionReason::UnboxingDeadlineMissed);

        $this->resume()->assertOk();
        $this->assertSame(UgcTunnelStatus::Received, $this->shipmentOf($candidature)->tunnel_status);

        $this->sendVideo($candidature)->assertCreated();
        $this->validateAs($candidature, DeliverableKind::Unboxing)->assertOk();

        // L'Unboxing validé ne lève pas la suspension, et le cron ne suspend pas de nouveau.
        $this->assertSame(UgcTunnelStatus::AvisPending, $this->shipmentOf($candidature)->tunnel_status);
        $this->assertNull($this->suspension()->reactivated_at);
        $this->artisan('ugc:process-deadlines')->assertSuccessful();
        $this->assertSame(1, UgcSuspension::count());
        $this->assertNull($this->suspension()->reactivated_at);
        $this->assertSame(UgcTunnelStatus::AvisPending, $this->shipmentOf($candidature)->tunnel_status);

        $this->sendVideo($candidature)->assertCreated();
        $this->validateAs($candidature, DeliverableKind::Avis)->assertOk();

        $this->assertFinishedWithoutPayment($candidature);
    }

    public function test_a_retouche_can_be_requested_and_sent_again_after_a_late_resume(): void
    {
        $candidature = $this->makeSuspendedPaidDeal(UgcSuspensionReason::AvisDeadlineMissed);

        $this->resume()->assertOk();
        $this->sendVideo($candidature)->assertCreated();

        $avis = $this->deliverable($candidature, DeliverableKind::Avis);
        $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/deliverables/{$avis->uuid}/request-retouche", [
                'review_note' => 'Montre le produit en début de vidéo.',
            ])
            ->assertOk();
        $this->assertSame(UgcTunnelStatus::AvisPending, $this->shipmentOf($candidature)->tunnel_status);

        $this->sendVideo($candidature)->assertCreated();
        $this->assertSame(
            DeliverableValidationStatus::InReview,
            $this->deliverable($candidature, DeliverableKind::Avis)->validation_status,
        );
    }

    public function test_a_late_video_stays_validatable_after_the_automatic_lift(): void
    {
        $candidature = $this->makeSuspendedPaidDeal(UgcSuspensionReason::AvisDeadlineMissed);

        $this->resume()->assertOk();
        $this->sendVideo($candidature)->assertCreated();

        // Le Producteur tarde : la suspension est levée d'office après 7 jours.
        $this->travel(8)->days();
        $this->artisan('ugc:enforce-suspensions')->assertSuccessful();
        $this->assertNotNull($this->suspension()->reactivated_at);

        $this->validateAs($candidature, DeliverableKind::Avis)->assertOk();

        $this->assertSame(CandidatureStatus::Completed, $candidature->fresh()->status);
        $this->assertNoPaymentToFace($candidature);
    }

    public function test_the_mission_ends_and_the_producer_reads_neither_payment_nor_suspension(): void
    {
        $candidature = $this->makeSuspendedPaidDeal(UgcSuspensionReason::AvisDeadlineMissed);
        $candidature->mission->update(['date_limite_candidature' => now()->subDay()]); // recrutement fini

        $this->resume()->assertOk();
        $this->sendVideo($candidature)->assertCreated();
        $this->assertSame(MissionStatus::Published, $candidature->mission->fresh()->status);
        $this->validateAs($candidature, DeliverableKind::Avis)->assertOk();

        $this->assertSame(MissionStatus::Completed, $candidature->mission->fresh()->status);
        $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$candidature->mission->uuid}")
            ->assertOk()->assertJsonPath('data.summary.all_places_refunded', false);

        $messages = Notification::where('user_id', $this->producerUser->id)->get()
            ->map(fn (Notification $notification): string => (string) ($notification->data['message'] ?? ''));
        $this->assertTrue($messages->isNotEmpty());
        foreach ($messages as $message) {
            $this->assertDoesNotMatchRegularExpression('/suspen|vers[ée]|payée/iu', $message);
        }
    }

    public function test_every_screen_is_told_the_pay_was_returned_before_and_after_finishing(): void
    {
        $candidature = $this->makeSuspendedPaidDeal(UgcSuspensionReason::AvisDeadlineMissed);

        // Avant le clic, sur la page de suspension.
        $this->actingAs($this->faceUser)->getJson('/api/v1/face/ugc/suspension')
            ->assertOk()->assertJsonPath('data.suspension.deal.face_pay_returned', true);

        $this->resume()->assertOk();
        $this->assertFaceScreensSayPayReturned($candidature, true);

        $this->sendVideo($candidature)->assertCreated();
        $this->assertReviewInboxSaysPayReturned(true);

        $this->validateAs($candidature, DeliverableKind::Avis)->assertOk();
        $this->assertFaceScreensSayPayReturned($candidature, true);
    }

    public function test_a_deal_delivered_on_time_never_says_the_pay_was_returned(): void
    {
        $candidature = $this->makePaidDeal(UgcSuspensionReason::AvisDeadlineMissed, recuDaysAgo: 3, unboxingValidatedDaysAgo: 1);

        $this->assertFaceScreensSayPayReturned($candidature, false);
        $this->sendVideo($candidature)->assertCreated();
        $this->assertReviewInboxSaysPayReturned(false);
        $this->validateAs($candidature, DeliverableKind::Avis)->assertOk();
        $this->assertFaceScreensSayPayReturned($candidature, false);
    }

    public function test_a_deal_closed_by_dispute_keeps_its_own_texts(): void
    {
        $candidature = $this->makeSuspendedPaidDeal(UgcSuspensionReason::AvisDeadlineMissed);
        $this->shipmentOf($candidature)->update(['tunnel_status' => UgcTunnelStatus::ClosedByDispute]);

        $this->assertFaceScreensSayPayReturned($candidature, false);
        $this->resume()->assertStatus(422);
    }

    // ===================================================================
    // Refus qui doivent rester
    // ===================================================================

    public function test_resume_is_refused_once_the_place_was_released(): void
    {
        $candidature = $this->makeSuspendedPaidDeal(UgcSuspensionReason::AvisDeadlineMissed);
        $candidature->update(['status' => CandidatureStatus::Cancelled]);

        $this->resume()->assertStatus(422);

        $this->assertSame(UgcTunnelStatus::Suspended, $this->shipmentOf($candidature)->tunnel_status);
    }

    public function test_upload_is_refused_on_a_refunded_place_without_a_suspension(): void
    {
        $candidature = $this->makePaidDeal(UgcSuspensionReason::UnboxingDeadlineMissed, recuDaysAgo: 1);
        $this->entryOf($candidature)->update(['escrow_status' => EscrowStatus::Refunded, 'refunded_at' => now()]);

        $this->sendVideo($candidature)->assertStatus(422);

        $this->assertSame(0, Deliverable::count());
    }

    // ===================================================================
    // Livraison dans les délais : la Face reste payée
    // ===================================================================

    public function test_a_paid_mission_delivered_on_time_still_pays_the_face(): void
    {
        $candidature = $this->makePaidDeal(UgcSuspensionReason::AvisDeadlineMissed, recuDaysAgo: 3, unboxingValidatedDaysAgo: 1);

        $this->sendVideo($candidature)->assertCreated();
        $this->validateAs($candidature, DeliverableKind::Avis)->assertOk();

        $this->assertSame(EscrowStatus::Released, $this->entryOf($candidature)->escrow_status);
        $credits = WalletTransaction::where('user_id', $this->faceUser->id)->where('type', 'credit');
        $this->assertSame(1, $credits->count());
        $this->assertSame(self::NET, (int) $credits->sum('amount'));
        $this->assertSame(CandidatureStatus::Completed, $candidature->fresh()->status);
    }

    // ===================================================================
    // Autorisation d'image
    // ===================================================================

    public function test_the_image_contract_never_takes_effect_without_payment(): void
    {
        $candidature = $this->makePaidDeal(UgcSuspensionReason::AvisDeadlineMissed);
        $contract = $this->makeSignedContract($candidature);
        $this->suspendByCron($candidature, UgcSuspensionReason::AvisDeadlineMissed);

        // Le remboursement de la suspension annule le contrat ; finir en retard ne le ranime pas.
        $this->assertNotNull($contract->fresh()->voided_at);

        $this->resume()->assertOk();
        $this->sendVideo($candidature)->assertCreated();
        $this->validateAs($candidature, DeliverableKind::Avis)->assertOk();

        $this->assertNull($contract->fresh()->effective_at);
    }

    // ===================================================================
    // Fixtures
    // ===================================================================

    /**
     * Mission payante, une place, candidature confirmée, séquestre verrouillé, envoi reçu.
     * Motif Unboxing : reçu il y a 8 jours (Unboxing en retard). Motif Avis : Unboxing validé il y
     * a 15 jours, reçu il y a 18 jours (Avis en retard). Les délais peuvent être ramenés à des
     * valeurs dans les temps.
     */
    private function makePaidDeal(
        UgcSuspensionReason $reason,
        ?int $recuDaysAgo = null,
        int $unboxingValidatedDaysAgo = 15,
    ): Candidature {
        $avis = $reason === UgcSuspensionReason::AvisDeadlineMissed;
        $recuDaysAgo ??= $avis ? 18 : 8;

        /** @var Mission $mission */
        $mission = $this->producer->missions()->create([
            'titre' => 'Appel UGC payant',
            'description' => 'Brief',
            'date_tournage' => null,
            'lieu' => null,
            'duree' => null,
            'profil_recherche' => 'Créatrices',
            'budget' => 15000,
            'date_limite_candidature' => now()->addWeeks(2),
            'nombre_faces_voulu' => 1,
            'type_mission' => MissionType::Ugc->value,
            'genre_voulu' => 'tous',
            'status' => MissionStatus::Published,
            'commission_paid_at' => null,
            'type_compensation' => CompensationType::Hybrid->value,
            'nom_produit' => 'Sneakers',
            'valeur_produit' => 50000,
            'nombre_videos' => 2,
            'montant_remuneration' => 15000,
            'commission_ugc' => null,
        ]);

        $candidature = Candidature::create([
            'face_id' => $this->face->id,
            'mission_id' => $mission->id,
            'status' => CandidatureStatus::Confirmed,
            'accepted_at' => now()->subDays($recuDaysAgo + 2),
        ]);

        MissionPaymentCandidature::create([
            'mission_payment_id' => null,
            'candidature_id' => $candidature->id,
            'face_id' => $this->face->id,
            'montant_face_recoit' => self::NET,
            'escrow_status' => EscrowStatus::Locked,
            'locked_at' => now()->subDays($recuDaysAgo + 2),
            'fedapay_transaction_id' => '99'.$candidature->id,
        ]);

        $shipment = $candidature->shipment()->create([
            'transporteur' => 'Gozem',
            'numero_suivi' => 'GZM-COT-770412',
            'tunnel_status' => $avis ? UgcTunnelStatus::AvisPending : UgcTunnelStatus::Received,
            'shipped_at' => now()->subDays($recuDaysAgo + 1),
            'recu_le' => now()->subDays($recuDaysAgo),
            'destinataire_nom' => 'Aïcha Bello',
            'destinataire_ville' => 'Cotonou',
            'destinataire_pays' => 'Bénin',
        ]);

        if ($avis) {
            $candidature->deliverables()->create([
                'kind' => DeliverableKind::Unboxing,
                'validation_status' => DeliverableValidationStatus::Validated,
                'chrono_started_at' => $shipment->recu_le,
                'deadline_at' => $shipment->recu_le->copy()->addDays(7),
                'submitted_at' => $shipment->recu_le->copy()->addDay(),
                'validated_at' => now()->subDays($unboxingValidatedDaysAgo),
                'video_path' => 'ugc/deliverables/unboxing/seed.mp4',
                'thumbnail_path' => 'ugc/deliverables/unboxing/thumbnails/seed.jpg',
                'duree_seconds' => 42,
            ]);
        }

        return $candidature;
    }

    /** Deal en retard, suspendu par le cron : séquestre rendu au Producteur, état affirmé. */
    private function makeSuspendedPaidDeal(UgcSuspensionReason $reason): Candidature
    {
        $candidature = $this->makePaidDeal($reason);
        $this->suspendByCron($candidature, $reason);

        return $candidature;
    }

    private function suspendByCron(Candidature $candidature, UgcSuspensionReason $reason): void
    {
        $this->artisan('ugc:process-deadlines')->assertSuccessful();

        $entry = $this->entryOf($candidature);
        $this->assertSame(EscrowStatus::Refunded, $entry->escrow_status, 'séquestre rendu par la suspension');
        $this->assertNull($entry->mission_payment_id);
        $this->assertNull($candidature->mission->fresh()->commission_paid_at);
        $this->assertSame(UgcTunnelStatus::Suspended, $this->shipmentOf($candidature)->tunnel_status);
        $this->assertSame(1, UgcSuspension::whereNull('reactivated_at')->count());
        $this->assertSame($reason, $this->suspension()->reason);
        $this->assertProducerRefundedOnce();
    }

    private function mockDeliverableService(): void
    {
        $this->partialMock(UgcDeliverableService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getVideoDuration')->andReturn(42.0);
            $mock->shouldReceive('storeMedia')->andReturnUsing(
                fn (UploadedFile $video, DeliverableKind $kind): array => [
                    'video_path' => "ugc/deliverables/{$kind->value}/test.mp4",
                    'thumbnail_path' => "ugc/deliverables/{$kind->value}/thumbnails/test.jpg",
                    'duree_seconds' => 42,
                ]
            );
        });
    }

    /** Contrat d'image déjà signé par la Face pour la candidature. */
    private function makeSignedContract(Candidature $candidature): ImageContract
    {
        return ImageContract::create([
            'candidature_id' => $candidature->id,
            'template_version' => 'v1',
            'finalite' => 'Campagne réseaux sociaux de la marque',
            'supports' => ['social', 'web'],
            'territoire' => 'benin',
            'duree_annees' => 3,
            'snapshot' => [
                'parties' => [
                    'producer' => ['name' => 'Studio Test', 'is_agency' => false],
                    'face' => ['name' => 'Aïcha Bello', 'ville' => 'Cotonou'],
                ],
                'projet' => ['titre' => 'Appel UGC payant', 'type_contenu' => 'UGC', 'is_ugc' => true, 'lieu' => null, 'date_debut' => null, 'date_fin' => null, 'nom_produit' => 'Sneakers', 'nombre_videos' => 2],
                'contrepartie' => ['kind' => 'hybrid', 'cachet' => 15000, 'montant_face_recoit' => self::NET],
            ],
            'producer_signed_name' => 'Jean Producteur',
            'producer_signed_at' => now()->subDays(20),
            'producer_signed_email_masked' => 'p•••••@example.com',
            'face_signed_name' => 'Aïcha Bello',
            'face_signed_at' => now()->subDays(19),
            'face_signed_email_masked' => 'a•••••@gmail.com',
        ]);
    }

    // ===================================================================
    // Actions HTTP
    // ===================================================================

    private function resume(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->faceUser)->postJson('/api/v1/face/ugc/suspension/resume');
    }

    /** La Face envoie la vidéo attendue par l'état courant du tunnel (Unboxing ou Avis). */
    private function sendVideo(Candidature $candidature): \Illuminate\Testing\TestResponse
    {
        $shipment = $this->shipmentOf($candidature);

        return $this->actingAs($this->faceUser)->postJson(
            "/api/v1/face/shipments/{$shipment->uuid}/deliverables",
            ['video' => UploadedFile::fake()->create('video.mp4', 5 * 1024, 'video/mp4')],
        );
    }

    private function validateAs(Candidature $candidature, DeliverableKind $kind): \Illuminate\Testing\TestResponse
    {
        $deliverable = $this->deliverable($candidature, $kind);

        return $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/deliverables/{$deliverable->uuid}/validate");
    }

    // ===================================================================
    // Lectures et assertions
    // ===================================================================

    private function shipmentOf(Candidature $candidature): Shipment
    {
        return Shipment::where('owner_type', $candidature->getMorphClass())
            ->where('owner_id', $candidature->id)
            ->firstOrFail();
    }

    private function entryOf(Candidature $candidature): MissionPaymentCandidature
    {
        return MissionPaymentCandidature::where('candidature_id', $candidature->id)->firstOrFail();
    }

    private function deliverable(Candidature $candidature, DeliverableKind $kind): Deliverable
    {
        return $candidature->deliverables()->where('kind', $kind->value)->firstOrFail();
    }

    private function suspension(): UgcSuspension
    {
        return UgcSuspension::where('face_id', $this->face->id)->firstOrFail();
    }

    private function assertFaceScreensSayPayReturned(Candidature $candidature, bool $expected): void
    {
        $this->actingAs($this->faceUser)->getJson("/api/v1/face/missions/{$candidature->mission->uuid}")
            ->assertOk()->assertJsonPath('candidature.face_pay_returned', $expected);
        $this->actingAs($this->faceUser)->getJson('/api/v1/face/candidatures')
            ->assertOk()->assertJsonPath('data.0.face_pay_returned', $expected);
    }

    private function assertReviewInboxSaysPayReturned(bool $expected): void
    {
        $this->actingAs($this->producerUser)->getJson('/api/v1/producer/deliverables')
            ->assertOk()->assertJsonPath('data.0.face_pay_returned', $expected);
    }

    /** Le Producteur a reçu le séquestre une seule fois, en un seul crédit. */
    private function assertProducerRefundedOnce(): void
    {
        $credits = WalletTransaction::where('user_id', $this->producerUser->id)->where('type', 'credit');
        $this->assertSame(1, $credits->count(), 'un seul crédit au Producteur');
        $this->assertSame(self::NET, (int) $credits->sum('amount'));
    }

    /** Rien n'a été versé à la Face ni annoncé comme tel. */
    private function assertNoPaymentToFace(Candidature $candidature): void
    {
        $entry = $this->entryOf($candidature);
        $this->assertSame(EscrowStatus::Refunded, $entry->escrow_status);
        $this->assertNull($entry->released_at);
        $this->assertSame(0, WalletTransaction::where('user_id', $this->faceUser->id)->where('type', 'credit')->count());
        $this->assertProducerRefundedOnce();
        $this->assertSame(0, FinancialEvent::where('type', FinancialEventType::EscrowRelease)->count());
        $this->assertFalse(
            Notification::where('user_id', $this->faceUser->id)->where('type', 'mission_completed')->exists(),
            'aucune notification de versement à la Face',
        );
    }

    private function assertFinishedWithoutPayment(Candidature $candidature): void
    {
        $this->assertSame(CandidatureStatus::Completed, $candidature->fresh()->status);
        $this->assertSame(UgcTunnelStatus::Completed, $this->shipmentOf($candidature)->tunnel_status);
        $this->assertNotNull($this->suspension()->reactivated_at);
        $this->assertNoPaymentToFace($candidature);
    }
}
