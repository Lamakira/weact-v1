<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\User;
use App\Services\FedapayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\Feature\ImageContract\Concerns\BuildsImageContracts;
use Tests\Feature\Ugc\Concerns\BuildsDeletableUgcMissions;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DispatchesFedapayWebhooks;
use Tests\TestCase;

/**
 * Un compte supprimé ne reçoit plus rien, ni dans l'app ni à son adresse neutralisée, alors que
 * ses bookings, candidatures et missions continuent de vivre. Les messages d'un deal UGC engagé
 * sont dans UgcDeletedAccountMessagesTest.
 *
 * Chaque situation est jouée deux fois : compte supprimé par l'API (une suppression refusée fait
 * échouer le test, la situation n'existerait pas), puis compte actif, qui reçoit toujours tout.
 * Ce que la suppression ferme ou empêche est dans DeletedAccountLeftoversTest.
 * Pas de Mail::fake() : il intercepte l'envoi avant la règle. On lit le transport `array`.
 */
class DeletedAccountMessagesTest extends TestCase
{
    use BuildsDeletableUgcMissions;
    use BuildsImageContracts;
    use BuildsUgcDisputes;
    use DispatchesFedapayWebhooks;
    use RefreshDatabase;

    /**
     * La suppression ferme ces bookings et candidatures. Joués sur un compte neutralisé sans passer
     * par elle : ce qui serait resté ouvert ne doit pas non plus lui écrire.
     */
    private const CLOSED_BY_THE_DELETION = [
        'faceBookingRequestExpires',
        'producerBookingRequestExpires',
        'producerCancelsBooking',
        'faceCancelsBooking',
        'producerRejectsClassicCandidature',
        'producerRejectsUgcCandidature',
        'producerClosesMission',
        'producerDeletesMission',
        'candidatureExpiresUnanswered',
        'producerReleasesUgcPlace',
    ];

    /** Ne peut plus arriver à un compte supprimé : accepter ou payer sa place, republier sa mission, créditer son portefeuille. */
    private const IMPOSSIBLE_ONCE_DELETED = [
        'producerAcceptsUgcCandidature',
        'producerPaysUgcPlace',
        'producerGetsCandidatureDigest',
        'commissionPaidAfterExpiry',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        $this->freezeSecond();
        $this->setUpDisputeParties();
        Log::spy();
    }

    /**
     * Situation, type de la notification, e-mail en plus ou non.
     *
     * @return array<string, array{0: string, 1: string|null, 2: bool}>
     */
    public static function situations(): array
    {
        return [
            'Face, demande de booking expirée' => ['faceBookingRequestExpires', 'booking_expired', true],
            'Producteur, demande de booking expirée' => ['producerBookingRequestExpires', 'booking_expired', true],
            'Face, booking annulé par le Producteur' => ['producerCancelsBooking', 'booking_cancelled', true],
            'Producteur, booking annulé par la Face' => ['faceCancelsBooking', 'booking_cancelled', true],
            'Face, candidature classique refusée' => ['producerRejectsClassicCandidature', 'candidature_rejected', false],
            'Face, candidature UGC refusée' => ['producerRejectsUgcCandidature', 'candidature_rejected', true],
            'Face, candidature UGC acceptée' => ['producerAcceptsUgcCandidature', 'candidature_accepted', true],
            'Face, place UGC payée' => ['producerPaysUgcPlace', 'candidature_accepted', true],
            'Face, place UGC libérée' => ['producerReleasesUgcPlace', 'mission_candidature_slot_released', false],
            'Face, mission clôturée' => ['producerClosesMission', 'mission_closed_pending_candidature', false],
            'Face, mission supprimée' => ['producerDeletesMission', 'mission_deleted_candidature_cancelled', false],
            'Face, candidature expirée sans réponse' => ['candidatureExpiresUnanswered', 'candidature_expired_no_response', true],
            'Producteur, rappel de réponse aux candidatures' => ['producerMustAnswerCandidatures', 'mission_candidatures_response_reminder', true],
            'Producteur, récapitulatif des candidatures' => ['producerGetsCandidatureDigest', null, true],
            'Producteur, candidature retirée par une suspension' => ['suspendedFaceIsWithdrawn', 'candidature_withdrawn_unavailable', false],
            'Producteur, commission UGC remboursée' => ['commissionPaidAfterExpiry', 'ugc_commission_refunded', true],
            'Producteur, copie du contrat d\'image' => ['faceSignsImageContract', null, true],
            'Face, mise à jour des conditions' => ['legalTermsAreUpdated', 'legal_terms_updated', false],
        ];
    }

    /** @return array<string, array{0: string, 1: string|null, 2: bool}> */
    public static function situationsOfADeletedAccount(): array
    {
        return array_filter(self::situations(), fn (array $case): bool => ! in_array($case[0], self::IMPOSSIBLE_ONCE_DELETED, true));
    }

    #[DataProvider('situationsOfADeletedAccount')]
    public function test_a_deleted_account_gets_nothing(string $situation): void
    {
        [$user, $trigger] = $this->{$situation}();
        $formerEmail = $user->email;
        in_array($situation, self::CLOSED_BY_THE_DELETION, true) ? $this->anonymize($user) : $this->deleteAccountOf($user);
        $this->assertSame([], $this->typesSentTo($user));

        $this->runTrigger($trigger);

        $this->assertSame([], $this->typesSentTo($user));
        $this->assertSame([], array_values(array_intersect($this->emailedAddresses(), [$formerEmail, $user->fresh()->email])));
        $this->assertNoFailureWasSwallowed();
    }

    #[DataProvider('situations')]
    public function test_an_active_account_still_gets_its_messages(string $situation, ?string $type, bool $emailed): void
    {
        [$user, $trigger] = $this->{$situation}();

        $this->runTrigger($trigger);

        if ($type !== null) {
            $this->assertContains($type, $this->typesSentTo($user));
        }
        $this->assertSame($emailed, in_array($user->email, $this->emailedAddresses(), true));
        $this->assertNoFailureWasSwallowed();
    }

    public function test_the_other_party_is_still_told_when_a_request_expires(): void
    {
        [$face, $trigger] = $this->faceBookingRequestExpires();
        $this->anonymize($face);

        $this->runTrigger($trigger);

        $this->assertSame(['booking_expired'], $this->typesSentTo($this->producerUser));
        $this->assertSame([$this->producerUser->email], $this->emailedAddresses());
    }

    public function test_the_face_still_gets_its_copy_of_the_contract_when_the_producer_is_gone(): void
    {
        [$producer, $trigger] = $this->faceSignsImageContract();
        $this->deleteAccountOf($producer);

        $this->runTrigger($trigger);

        $this->assertSame([$this->faceUser->email], $this->emailedAddresses());
        $this->assertDatabaseMissing('image_contracts', ['copies_sent_at' => null]);
    }

    // Situations : le compte concerné, puis ce qui déclenche le message.

    /** @return array{0: User, 1: \Closure} */
    private function faceBookingRequestExpires(): array
    {
        return [$this->faceUser, $this->bookingRequestExpires()];
    }

    /** @return array{0: User, 1: \Closure} */
    private function producerBookingRequestExpires(): array
    {
        return [$this->producerUser, $this->bookingRequestExpires()];
    }

    private function bookingRequestExpires(): \Closure
    {
        $booking = $this->booking(BookingStatus::Pending, ['created_at' => now()->subHours(Booking::FACE_RESPONSE_WINDOW_HOURS)]);

        return function () use ($booking): void {
            $this->artisan('bookings:expire-unaccepted')->assertSuccessful();
            $this->assertSame(BookingStatus::Expired, $booking->fresh()->status);
        };
    }

    /** @return array{0: User, 1: \Closure} */
    private function producerCancelsBooking(): array
    {
        $booking = $this->booking(BookingStatus::Pending);

        return [$this->faceUser, fn () => $this->cancel($booking, $this->producerUser)];
    }

    /** @return array{0: User, 1: \Closure} */
    private function faceCancelsBooking(): array
    {
        $booking = $this->booking(BookingStatus::Accepted, ['accepted_at' => now()]);

        return [$this->producerUser, fn () => $this->cancel($booking, $this->faceUser)];
    }

    /** @return array{0: User, 1: \Closure} */
    private function producerRejectsClassicCandidature(): array
    {
        $mission = Mission::factory()->published()->create(['producer_id' => $this->producer->id]);

        return [$this->faceUser, $this->onCandidature($mission, 'reject')];
    }

    /** @return array{0: User, 1: \Closure} */
    private function producerRejectsUgcCandidature(): array
    {
        return [$this->faceUser, $this->onCandidature($this->makeProductOnlyMission($this->producerUser), 'reject')];
    }

    /** @return array{0: User, 1: \Closure} */
    private function producerAcceptsUgcCandidature(): array
    {
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $this->face->id]);

        return [$this->faceUser, $this->onCandidature($this->makeProductOnlyMission($this->producerUser), 'accept')];
    }

    /** @return array{0: User, 1: \Closure} */
    private function producerPaysUgcPlace(): array
    {
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $this->face->id]);
        $this->mock(FedapayService::class)->shouldReceive('initiatePaymentForUgcMissionCandidature')
            ->andReturn(['fedapay_transaction_id' => 7788, 'checkout_url' => 'https://fedapay.test/place']);
        $candidature = $this->candidature($this->makeHybridMission($this->producerUser));

        return [$this->faceUser, function () use ($candidature): void {
            $this->actingAs($this->producerUser)
                ->postJson("/api/v1/producer/candidatures/{$candidature->uuid}/accept")
                ->assertOk()
                ->assertJsonPath('checkout_url', 'https://fedapay.test/place');
            $this->dispatchWebhook('transaction.approved', 7788, 'ref_place');
            $this->assertSame(CandidatureStatus::Accepted, $candidature->fresh()->status);
        }];
    }

    /** @return array{0: User, 1: \Closure} */
    private function producerReleasesUgcPlace(): array
    {
        $mission = $this->makeProductOnlyMission($this->producerUser);

        return [$this->faceUser, $this->onCandidature($mission, 'release', [
            'status' => CandidatureStatus::Accepted,
            'accepted_at' => now(),
        ])];
    }

    /** @return array{0: User, 1: \Closure} */
    private function producerClosesMission(): array
    {
        $mission = $this->candidature(Mission::factory()->published()->create(['producer_id' => $this->producer->id]))->mission;

        return [$this->faceUser, fn () => $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/missions/{$mission->uuid}/close")->assertOk()];
    }

    /** @return array{0: User, 1: \Closure} */
    private function producerDeletesMission(): array
    {
        $mission = $this->candidature(Mission::factory()->published()->create(['producer_id' => $this->producer->id]))->mission;

        return [$this->faceUser, fn () => $this->actingAs($this->producerUser)
            ->deleteJson("/api/v1/producer/missions/{$mission->uuid}")->assertSuccessful()];
    }

    /** @return array{0: User, 1: \Closure} */
    private function candidatureExpiresUnanswered(): array
    {
        $mission = Mission::factory()->published()->create([
            'producer_id' => $this->producer->id,
            'date_limite_candidature' => now()->addDay(),
            'date_tournage' => now()->addMonth(),
        ]);
        $candidature = $this->candidature($mission);

        return [$this->faceUser, function () use ($mission, $candidature): void {
            $this->travelTo($mission->producerResponseDeadline()->copy()->addHour());
            $this->artisan('missions:expire-unanswered-candidatures')->assertSuccessful();
            $this->assertSame(CandidatureStatus::Expired, $candidature->fresh()->status);
        }];
    }

    /** @return array{0: User, 1: \Closure} */
    private function producerMustAnswerCandidatures(): array
    {
        $mission = Mission::factory()->published()->create([
            'producer_id' => $this->producer->id,
            'date_limite_candidature' => now()->addDay(),
            'date_tournage' => now()->addMonth(),
        ]);
        $this->candidature($mission);

        return [$this->producerUser, function () use ($mission): void {
            $this->travelTo($mission->producerResponseDeadline()->copy()->subHours(2));
            $this->artisan('missions:remind-candidature-response')->assertSuccessful();
            $this->assertNotNull($mission->fresh()->candidature_response_reminder_sent_at);
        }];
    }

    /**
     * Une place libérée republie la mission.
     *
     * @return array{0: User, 1: \Closure}
     */
    private function producerGetsCandidatureDigest(): array
    {
        $mission = $this->makeProductOnlyMission($this->producerUser, ['status' => MissionStatus::Closed, 'nombre_faces_voulu' => 1]);
        $this->candidature($mission, ['status' => CandidatureStatus::Accepted, 'accepted_at' => now()]);
        $this->candidature($mission, ['face_id' => Face::factory()]);

        return [$this->producerUser, function () use ($mission): void {
            $this->travel(3)->days();
            $this->artisan('ugc:expire-unreconfirmed-candidatures')->assertSuccessful();
            $this->assertSame(MissionStatus::Published, $mission->fresh()->status);
            $this->artisan('missions:send-candidature-digest')->assertSuccessful();
            $this->assertNotNull($mission->fresh()->candidature_digest_sent_at);
        }];
    }

    /** @return array{0: User, 1: \Closure} */
    private function suspendedFaceIsWithdrawn(): array
    {
        $otherProducer = $this->makeProducerUser();
        $candidature = $this->candidature($this->makeHybridMission($otherProducer));
        $this->makeReceivedDeal('product_mission', ['recu_le' => now()->subDays(8)]);

        return [$otherProducer, function () use ($candidature): void {
            $this->artisan('ugc:process-deadlines')->assertSuccessful();
            $this->assertSame(CandidatureStatus::Cancelled, $candidature->fresh()->status);
        }];
    }

    /** @return array{0: User, 1: \Closure} */
    private function commissionPaidAfterExpiry(): array
    {
        $booking = $this->booking(BookingStatus::Expired, [
            'type_contenu' => 'UGC',
            'date_debut' => null,
            'date_fin' => null,
            'duree_heures' => null,
            'tarif_base' => 0,
            'montant_face_recoit' => 0,
            'montant_total_producteur' => 2500,
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret karité',
            'valeur_produit' => 20000,
            'nombre_videos' => 2,
            'commission_ugc' => 2500,
            'fedapay_transaction_id' => 4242,
        ]);

        return [$this->producerUser, function () use ($booking): void {
            $this->dispatchWebhook('transaction.approved', 4242, 'ref_tardive');
            $this->assertNotNull($booking->fresh()->commission_refunded_at);
        }];
    }

    /** @return array{0: User, 1: \Closure} */
    private function faceSignsImageContract(): array
    {
        $this->setUpParties();
        [$mission, $candidature] = $this->ugcMissionWithAcceptedFace();
        $mission->update(['status' => MissionStatus::Closed]);
        $this->makeChallenge($this->faceUser, $this->candidatePurpose($candidature));

        return [$this->producerUser, fn () => $this->actingAs($this->faceUser)
            ->postJson("/api/v1/face/candidatures/{$candidature->uuid}/reconfirm", ['signature' => ['name' => 'Aïcha Bello', 'code' => '123456']])
            ->assertOk()];
    }

    /** @return array{0: User, 1: \Closure} */
    private function legalTermsAreUpdated(): array
    {
        $this->faceUser->update(['consent_version' => '2026-01-01']);

        return [$this->faceUser, fn () => $this->artisan('legal:notify-terms-update', ['--send' => true])->assertSuccessful()];
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(BookingStatus $status, array $attributes = []): Booking
    {
        return Booking::factory()->create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
            'status' => $status,
            'type_contenu' => 'Publicité',
            'date_debut' => now()->addMonth(),
            'date_fin' => now()->addMonth(),
            ...$attributes,
        ]);
    }

    private function cancel(Booking $booking, User $by): void
    {
        $this->actingAs($by)
            ->postJson("/api/v1/bookings/{$booking->uuid}/cancel", ['cancellation_reason' => 'other', 'custom_cancellation_reason' => 'Projet reporté'])
            ->assertOk();
    }

    /** @param  array<string, mixed>  $attributes */
    private function candidature(Mission $mission, array $attributes = []): Candidature
    {
        return Candidature::factory()->create([
            'mission_id' => $mission->id,
            'face_id' => $this->face->id,
            'status' => CandidatureStatus::Pending,
            ...$attributes,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function onCandidature(Mission $mission, string $action, array $attributes = []): \Closure
    {
        $candidature = $this->candidature($mission, $attributes);

        return fn () => $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/candidatures/{$candidature->uuid}/{$action}")
            ->assertOk();
    }

    /** Seuls comptent les e-mails du déclencheur, pas ceux de la préparation (annonce de mission). */
    private function runTrigger(\Closure $trigger): void
    {
        Mail::mailer('array')->getSymfonyTransport()->flush();
        $trigger();
    }

    private function anonymize(User $user): void
    {
        $user->update(['email' => "deleted_{$user->id}".User::ANONYMIZED_EMAIL_DOMAIN, 'is_active' => false]);
    }

    private function deleteAccountOf(User $user): void
    {
        $this->actingAs($user)->deleteJson('/api/v1/user/account', ['password' => 'password'])->assertOk();
    }

    /** @return list<string> */
    private function typesSentTo(User $user): array
    {
        return Notification::query()->where('user_id', $user->id)->pluck('type')->all();
    }

    /** @return list<string> Adresses (À et Cc) réellement remises au transport. */
    private function emailedAddresses(): array
    {
        $addresses = [];
        foreach (Mail::mailer('array')->getSymfonyTransport()->messages() as $sent) {
            $email = $sent->getOriginalMessage();
            $this->assertInstanceOf(Email::class, $email);
            array_push($addresses, ...array_map(fn (Address $address): string => $address->getAddress(), [...$email->getTo(), ...$email->getCc()]));
        }

        return $addresses;
    }

    /** Les expéditeurs avalent leurs erreurs : un échec ne se verrait que là. */
    private function assertNoFailureWasSwallowed(): void
    {
        Log::shouldNotHaveReceived('warning', fn (string $message): bool => preg_match('/fail|échou/i', $message) === 1);
        Log::shouldNotHaveReceived('critical');
    }
}
