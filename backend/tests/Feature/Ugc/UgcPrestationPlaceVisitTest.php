<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use App\Enums\PriceValueAnswer;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Mail\UgcPrestationVisitConfirmedMail;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\ImageContract;
use App\Models\Notification;
use App\Models\ReliabilityReport;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPrestationPlaces;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DispatchesFedapayWebhooks;
use Tests\Feature\Ugc\Concerns\WalksPrestationPlaces;
use Tests\TestCase;

/**
 * Confirmation de passage sur une place de mission prestation (#336) : la même que pour un booking
 * prestation (UgcPrestationVisitTest), sur une place retenue, payée et confirmée par les routes.
 *
 * Place confirmée le 22 décembre 2026 à 10:00 UTC. Période du 24 décembre au 5 janvier (heure du Bénin,
 * UTC+1) : elle s'ouvre le 2026-12-23 23:00:00 UTC et finit le 2027-01-05 23:00:00 UTC.
 */
class UgcPrestationPlaceVisitTest extends TestCase
{
    use BuildsPrestationPlaces;
    use BuildsUgcDisputes;
    use DispatchesFedapayWebhooks;
    use RefreshDatabase;
    use WalksPrestationPlaces;

    /** 26 décembre 2026, 10:20 au Bénin. */
    private const VISIT_AT = '2026-12-26 09:20:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 10:00:00');
        Storage::fake('local');
        Storage::fake('public');
        Mail::fake();
        $this->setUpDisputeParties();
        $this->subscribeFace();
    }

    // ===================================================================
    // Pendant la période de validité
    // ===================================================================

    #[DataProvider('prestationPlaceForms')]
    public function test_the_face_confirms_her_visit_and_her_on_site_video_is_due_3_days_later(string $form): void
    {
        $place = $this->confirmedPlace($form);
        $this->travelTo(self::VISIT_AT);

        $this->confirmVisit($place, photos: [
            UploadedFile::fake()->image('cabine.jpg', 800, 600),
            UploadedFile::fake()->image('accueil.png', 800, 600),
        ])
            ->assertOk()
            ->assertJsonPath('data.tunnel_status', 'received')
            ->assertJsonPath('data.tunnel_status_label', 'Passage confirmé')
            ->assertJsonPath('data.recu_le', '2026-12-26T09:20:00+00:00')
            ->assertJsonPath('data.unboxing_deadline_at', '2026-12-29T09:20:00+00:00')
            ->assertJsonPath('data.avis_deadline_at', null)
            ->assertJsonCount(2, 'data.reception_photos')
            ->assertJsonPath('message', "Passage confirmé\u{00A0}: la vidéo sur place est à livrer sous 3\u{00A0}jours.")
            // Les litiges d'une place prestation arrivent avec #340 : aucun droit n'est annoncé, pas même un bloc vide.
            ->assertJsonMissingPath('ugc_dispute');

        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);
    }

    public function test_the_period_opens_at_midnight_in_benin_and_closes_at_the_end_of_its_last_day(): void
    {
        $place = $this->confirmedPlace();

        // 23 décembre 23:59:59 au Bénin : la veille du premier jour.
        $this->travelTo('2026-12-23 22:59:59');
        $this->confirmVisit($place)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VISIT_TOO_EARLY')
            ->assertJsonPath('error.message', 'Vous pourrez confirmer votre passage à partir du 24 décembre 2026, premier jour de la période de validité.');

        // 6 janvier 00:00:00 au Bénin.
        $this->travelTo('2027-01-05 23:00:00');
        $this->confirmVisit($place)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VISIT_TOO_LATE')
            ->assertJsonPath('error.message', "La période de validité s'est terminée le 5 janvier 2027\u{00A0}: le passage ne peut plus être confirmé.");
        $this->assertStillAwaitingVisit($place);

        // 5 janvier 23:59:59 au Bénin : dernier instant de la période.
        $this->travelTo('2027-01-05 22:59:59');
        $this->confirmVisit($place)->assertOk();
    }

    public function test_the_visit_is_confirmed_from_the_first_minute_of_the_period(): void
    {
        $place = $this->confirmedPlace();

        // 24 décembre 00:00:00 au Bénin.
        $this->travelTo('2026-12-23 23:00:00');
        $this->confirmVisit($place)->assertOk()->assertJsonPath('data.tunnel_status', 'received');
    }

    /** Une mission complète ou fermée aux candidatures garde ses places en cours. */
    #[DataProvider('closedMissionStatuses')]
    public function test_the_visit_is_confirmed_on_a_mission_that_takes_no_more_faces(MissionStatus $status): void
    {
        $place = $this->confirmedPlace();
        $place->mission->update(['status' => $status]);
        $this->travelTo(self::VISIT_AT);

        $this->confirmVisit($place)->assertOk();
    }

    /** @return array<string, array{0: MissionStatus}> */
    public static function closedMissionStatuses(): array
    {
        return ['mission fermée' => [MissionStatus::Closed], 'mission terminée' => [MissionStatus::Completed]];
    }

    // ===================================================================
    // Photos et question de valeur
    // ===================================================================

    public function test_a_visit_needs_1_or_2_photos(): void
    {
        $place = $this->confirmedPlace();
        $this->travelTo(self::VISIT_AT);

        $this->confirmVisit($place, photos: [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['visit_photos' => 'Ajoutez au moins une photo de votre passage.']);
        $this->confirmVisit($place, photos: array_fill(0, 3, UploadedFile::fake()->image('cabine.jpg', 800, 600)))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['visit_photos' => 'Vous ne pouvez joindre que 2 photos de votre passage.']);
        $this->assertStillAwaitingVisit($place);
    }

    public function test_the_value_question_is_asked_when_the_mission_needed_a_price_proof(): void
    {
        $place = $this->confirmedPlace(mission: ['price_proof_required' => true]);
        $this->travelTo(self::VISIT_AT);

        $this->confirmVisit($place)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value_answer' => 'Dites si la valeur annoncée correspond à la prestation reçue.']);
        $this->assertStillAwaitingVisit($place);

        $this->confirmVisit($place, 'no')->assertOk()->assertJsonPath('data.tunnel_status', 'received');

        $report = ReliabilityReport::query()->sole();
        $this->assertSame(Candidature::class, $report->owner_type);
        $this->assertSame($place->id, $report->owner_id);
        $this->assertSame($this->producerUser->id, $report->producer_user_id);
        $this->assertSame(60000, (int) $report->declared_value);
    }

    public function test_yes_creates_no_report(): void
    {
        $place = $this->confirmedPlace(mission: ['price_proof_required' => true]);
        $this->travelTo(self::VISIT_AT);

        $this->confirmVisit($place, 'yes')->assertOk();

        $this->assertSame(PriceValueAnswer::Yes, $this->shipmentOf($place)->value_answer);
        $this->assertDatabaseCount('reliability_reports', 0);
    }

    // ===================================================================
    // Une seule fois, sur une place confirmée, non close et sans litige ouvert
    // ===================================================================

    public function test_a_second_confirmation_is_refused_and_changes_nothing(): void
    {
        $place = $this->confirmedPlace();
        $this->travelTo(self::VISIT_AT);
        $this->confirmVisit($place)->assertOk();

        $this->travelTo('2026-12-27 12:00:00');
        $this->confirmVisit($place)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'ALREADY_VISITED')
            ->assertJsonPath('error.message', 'Votre passage est déjà confirmé.');

        $shipment = $this->shipmentOf($place);
        $this->assertSame(self::VISIT_AT, $shipment->recu_le?->format('Y-m-d H:i:s'));
        $this->assertSame(1, $shipment->receptionPhotos()->count());
        $this->assertSame(1, Notification::where('type', 'ugc_visit_confirmed')->count());
        Mail::assertQueued(UgcPrestationVisitConfirmedMail::class, 1);
    }

    /** Libérer une place la verrouille : le passage prend le même verrou, l'envoi d'abord (ordre D8). */
    public function test_the_place_is_read_again_under_lock_after_its_follow_up(): void
    {
        $place = $this->confirmedPlace();
        $this->travelTo(self::VISIT_AT);
        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            if (str_contains($query->sql, 'for update') && preg_match('/from `(shipments|candidatures)`/', $query->sql, $table) === 1) {
                $locks[] = $table[1];
            }
        });

        $this->confirmVisit($place)->assertOk();

        $this->assertSame(['shipments', 'candidatures'], $locks);
    }

    #[DataProvider('closedPlaces')]
    public function test_a_closed_place_refuses_the_visit(CandidatureStatus $status, UgcTunnelStatus $tunnel, string $message): void
    {
        $place = $this->confirmedPlace();
        $place->update(['status' => $status]);
        $this->shipmentOf($place)->update(['tunnel_status' => $tunnel]);
        $this->travelTo(self::VISIT_AT);

        $this->confirmVisit($place)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.message', $message);
        $this->assertNull($this->shipmentOf($place)->recu_le);
        $this->assertDatabaseMissing('notifications', ['type' => 'ugc_visit_confirmed']);
    }

    /** @return array<string, array{0: CandidatureStatus, 1: UgcTunnelStatus, 2: string}> */
    public static function closedPlaces(): array
    {
        return [
            'place libérée' => [CandidatureStatus::Cancelled, UgcTunnelStatus::AwaitingVisit, "Le passage ne peut pas être confirmé dans l'état actuel de ce deal."],
            'place close par litige' => [CandidatureStatus::Cancelled, UgcTunnelStatus::ClosedByDispute, "Ce deal est clos par un litige\u{00A0}: le passage ne peut plus être confirmé."],
        ];
    }

    public function test_an_open_dispute_blocks_the_visit(): void
    {
        $place = $this->confirmedPlace();
        $this->travelTo(self::VISIT_AT);
        $this->makeDispute($place, UgcDisputeType::PrestationNotProvided);

        $this->confirmVisit($place)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.blocked_reason', 'ugc_dispute_already_open');
        $this->assertStillAwaitingVisit($place);
    }

    public function test_only_the_face_of_the_place_confirms_the_visit(): void
    {
        $place = $this->confirmedPlace();
        $this->travelTo(self::VISIT_AT);
        $other = User::factory()->create(['userable_type' => Face::class, 'userable_id' => Face::factory()->create()->id]);

        $this->confirmVisit($place, as: $other)->assertForbidden();
        $this->confirmVisit($place, as: $this->producerUser)->assertForbidden();
        $this->assertStillAwaitingVisit($place);
    }

    private function assertStillAwaitingVisit(Candidature $place): void
    {
        $shipment = $this->shipmentOf($place);
        $this->assertSame(UgcTunnelStatus::AwaitingVisit, $shipment->tunnel_status);
        $this->assertNull($shipment->recu_le);
        $this->assertNull($shipment->value_answer);
        $this->assertSame(0, $shipment->receptionPhotos()->count());
        $this->assertDatabaseMissing('notifications', ['type' => 'ugc_visit_confirmed']);
    }

    // ===================================================================
    // Une place passée ne se libère plus, ne s'abandonne plus, n'a pas de produit à contester
    // ===================================================================

    #[DataProvider('prestationPlaceForms')]
    public function test_a_visited_place_is_neither_released_nor_renounced(string $form): void
    {
        // Passage le premier jour, avant la date limite pour renoncer (29 décembre).
        $place = $this->confirmedPlace($form);
        $this->travelTo('2026-12-24 09:00:00');
        $this->facePage($place)->assertJsonPath('candidature.renounce.without_penalty', true);
        $this->confirmVisit($place)->assertOk();

        $this->facePage($place)->assertJsonPath('candidature.renounce', null);
        $this->producerPlace($place)->assertJsonPath('data.0.release', null);
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/release")
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.message', "Cette Face a déjà confirmé son passage\u{00A0}: sa place ne peut plus être libérée.");

        $this->assertSame(CandidatureStatus::Confirmed, $place->fresh()->status);
        $this->assertSame(0, (int) $this->producerUser->fresh()->balance);
    }

    public function test_a_visit_is_not_a_product_reception_to_dispute(): void
    {
        $place = $this->confirmedPlace();
        $this->travelTo(self::VISIT_AT);
        $this->confirmVisit($place)->assertOk();

        $this->reportDamagedProduct($place)->assertUnprocessable()->assertJsonPath('error.blocked_reason', 'no_product');
        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/disputes", [
            'reason' => 'photos_do_not_show_product',
            'message' => 'Les photos ne montrent pas la cabine du spa.',
        ])->assertUnprocessable()->assertJsonPath('error.blocked_reason', 'no_product');
        $this->reportNotReceived($place, 'Je n’ai rien reçu.')->assertUnprocessable();

        $this->assertDatabaseCount('ugc_disputes', 0);
        // Aucun droit de litige annoncé tant que #340 n'est pas là : aucun bouton à l'écran.
        $this->facePage($place)->assertJsonMissingPath('candidature.ugc_dispute');
        $this->producerPlace($place)->assertJsonMissingPath('data.0.ugc_dispute');
    }

    private function facePage(Candidature $place): TestResponse
    {
        return $this->actingAs($this->faceUser)->getJson("/api/v1/face/missions/{$place->mission->uuid}")->assertOk();
    }

    private function producerPlace(Candidature $place): TestResponse
    {
        return $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/missions/{$place->mission->uuid}/candidatures")
            ->assertOk()
            ->assertJsonPath('data.0.id', $place->uuid);
    }

    // ===================================================================
    // Le Producteur est prévenu, avec les photos
    // ===================================================================

    public function test_the_producer_is_told_of_the_visit_in_app_and_by_email_and_sees_the_photos(): void
    {
        $place = $this->confirmedPlace(mission: ['price_proof_required' => true]);
        $this->travelTo(self::VISIT_AT);
        $this->confirmVisit($place, 'no', [
            UploadedFile::fake()->image('cabine.jpg', 800, 600),
            UploadedFile::fake()->image('accueil.jpg', 800, 600),
        ])->assertOk();

        $notification = Notification::where('user_id', $this->producerUser->id)->where('type', 'ugc_visit_confirmed')->sole();
        $this->assertSame(
            "Aïcha Dossou a confirmé son passage pour « Soin visage éclat 60 min ». 2 photos jointes. La vidéo sur place est attendue sous 3\u{00A0}jours.",
            data_get($notification->data, 'message'),
        );
        $this->assertSame("/producer/missions/{$place->mission->uuid}?tab=candidatures", data_get($notification->data, 'url'));
        $this->assertDatabaseMissing('notifications', ['type' => 'ugc_product_received']);

        Mail::assertQueued(UgcPrestationVisitConfirmedMail::class, function (UgcPrestationVisitConfirmedMail $mail) use ($place): bool {
            $html = html_entity_decode($mail->render());
            $this->assertTrue($mail->hasTo($this->producerUser->email));
            $this->assertSame('Aïcha Dossou a confirmé son passage', $mail->envelope()->subject);
            $this->assertStringContainsString('Soin visage éclat 60 min', $html);
            $this->assertStringContainsString('2 photos', $html);
            $this->assertStringContainsString("/producer/missions/{$place->mission->uuid}", $html);
            $this->assertStringNotContainsString('/bookings/', $html);

            return true;
        });

        $list = $this->producerPlace($place)
            ->assertJsonPath('data.0.shipment.tunnel_status_label', 'Passage confirmé')
            ->assertJsonPath('data.0.shipment.recu_le', '2026-12-26T09:20:00+00:00')
            ->assertJsonPath('data.0.shipment.unboxing_deadline_at', '2026-12-29T09:20:00+00:00')
            ->assertJsonCount(2, 'data.0.shipment.reception_photos');
        // Le Producteur ne sait jamais ce que la Face a répondu à la question de valeur.
        $this->assertStringNotContainsString('value_answer', $list->getContent());
        $this->facePage($place)->assertJsonCount(2, 'candidature.shipment.reception_photos');
    }

    // ===================================================================
    // Contrat d'image
    // ===================================================================

    public function test_the_image_contract_of_a_prestation_only_place_takes_effect_at_the_visit(): void
    {
        $place = $this->confirmedPlace();
        $contract = $this->signedContract($place);
        $this->assertNull($contract->fresh()->effective_at);

        $this->travelTo(self::VISIT_AT);
        $this->confirmVisit($place)->assertOk();

        $this->assertSame(self::VISIT_AT, $contract->fresh()->effective_at?->format('Y-m-d H:i:s'));
    }

    public function test_the_image_contract_of_a_paid_place_waits_for_the_payment(): void
    {
        $place = $this->confirmedPlace('paid_prestation');
        $contract = $this->signedContract($place);

        $this->travelTo(self::VISIT_AT);
        $this->confirmVisit($place)->assertOk();

        $this->assertNull($contract->fresh()->effective_at);
    }

    /** Contrat signé des deux côtés, tel que la confirmation de la place l'écrit. */
    private function signedContract(Candidature $place): ImageContract
    {
        return ImageContract::create([
            'candidature_id' => $place->id,
            'template_version' => 'v1',
            'finalite' => 'Promouvoir le soin',
            'supports' => ['social'],
            'territoire' => 'benin',
            'duree_annees' => 1,
            'snapshot' => ['parties' => [], 'projet' => [], 'contrepartie' => []],
            'producer_signed_name' => 'Nala Cosmétiques',
            'producer_signed_at' => now(),
            'producer_signed_email_masked' => 'n•••••@example.com',
            'face_signed_name' => 'Aïcha Dossou',
            'face_signed_at' => now(),
            'face_signed_email_masked' => 'a•••••@example.com',
        ]);
    }
}
