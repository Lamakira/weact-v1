<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\UgcDisputeType;
use App\Mail\UgcDisputeMail;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Face au compte supprimé pendant un litige : son profil porte le nom « Utilisateur supprimé », qui
 * n'entre jamais dans une phrase. On y lit « la Face ».
 */
class UgcDeletedFaceWordsTest extends TestCase
{
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-27 10:00:00');
        Storage::fake('local');
        Storage::fake('public');
        Mail::fake();
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
    }

    /**
     * @return array<string, array{0: UgcDisputeType, 1: string, 2: string}>
     */
    public static function decisions(): array
    {
        $cases = [];
        foreach (UgcDisputeType::cases() as $type) {
            foreach (['favor_face', 'favor_producer'] as $outcome) {
                $cases["booking, {$type->value}, {$outcome}"] = [$type, 'booking', $outcome];
                if (! in_array($type, [UgcDisputeType::FalseVisitConfirmation, UgcDisputeType::PrestationNotProvided], true)) {
                    $cases["mission, {$type->value}, {$outcome}"] = [$type, 'mission', $outcome];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('decisions')]
    public function test_the_decision_never_names_a_deleted_face(UgcDisputeType $type, string $kind, string $outcome): void
    {
        $deal = $this->dealFor($type, $kind);
        $dispute = $this->makeDispute($deal, $type);
        $this->deleteFaceAccount();

        $option = $this->readable($this->option($outcome, $dispute));
        $this->assertSame($outcome === 'favor_face' ? 'Donner raison à la Face ?' : 'Donner raison à Nala Cosmétiques ?', $option['confirm']['title']);
        $this->assertSame('Envoyé à Nala Cosmétiques.', $option['confirm']['note_audience']);
        $this->assertStringNotContainsString('Utilisateur', (string) json_encode($option, JSON_UNESCAPED_UNICODE));

        $this->resolve($dispute, $option['refund_amount'], $outcome)->assertOk();

        $subject = $outcome === 'favor_face' ? 'Un administrateur a donné raison à la Face' : 'Un administrateur vous a donné raison';
        $notices = Notification::query()->where('user_id', $this->producerUser->id)->get();
        $this->assertStringContainsString($subject, $notices->firstWhere('type', 'ugc_dispute_resolved')->data['message']);
        $this->assertStringNotContainsString('Utilisateur', $notices->pluck('data')->toJson(JSON_UNESCAPED_UNICODE));
        Mail::assertQueued(UgcDisputeMail::class, fn (UgcDisputeMail $mail): bool => $mail->hasTo($this->producerUser->email)
            && $mail->envelope()->subject === $subject);
        foreach (Mail::queued(UgcDisputeMail::class) as $mail) {
            $this->assertStringNotContainsString('Utilisateur', $mail->envelope()->subject.$mail->render());
        }
    }

    public function test_with_both_accounts_alive_the_note_goes_to_both(): void
    {
        $dispute = $this->makeDispute($this->dealFor(UgcDisputeType::ReceptionContested, 'booking'));

        $confirm = $this->readable($this->option('favor_face', $dispute))['confirm'];

        $this->assertSame('Donner raison à Aïcha Dossou ?', $confirm['title']);
        $this->assertArrayNotHasKey('note_audience', $confirm);
    }

    public function test_the_booking_tells_the_producer_that_the_face_is_gone(): void
    {
        $booking = $this->dealFor(UgcDisputeType::ReceptionContested, 'booking');
        $read = fn () => $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$booking->uuid}")->assertOk();

        $read()->assertJsonPath('data.face.is_deleted', false);
        $this->deleteFaceAccount();
        $read()->assertJsonPath('data.face.is_deleted', true)->assertJsonPath('data.producer.is_deleted', false);
    }

    public function test_the_candidature_tells_the_producer_that_the_face_is_gone(): void
    {
        $candidature = $this->dealFor(UgcDisputeType::ReceptionContested, 'mission');
        $this->assertInstanceOf(Candidature::class, $candidature);
        $read = fn () => $this->actingAs($this->producerUser)
            ->getJson("/api/v1/producer/missions/{$candidature->mission->uuid}/candidatures")->assertOk();

        $read()->assertJsonPath('data.0.face.is_deleted', false);
        $this->deleteFaceAccount();
        $read()->assertJsonPath('data.0.face.is_deleted', true);
    }

    /** Personne ne lira les messages : ni e-mail promis, ni délai de réponse. */
    public function test_the_conversation_knows_that_the_face_is_gone(): void
    {
        $booking = $this->dealFor(UgcDisputeType::ReceptionContested, 'booking');
        $read = fn () => $this->actingAs($this->producerUser)->getJson("/api/v1/bookings/{$booking->uuid}/face-response")->assertOk();

        $read()->assertJsonMissingPath('data.face_is_deleted');
        $this->deleteFaceAccount();
        $read()->assertJsonPath('data.face_is_deleted', true)->assertJsonPath('data.face_first_name', 'La Face');
    }

    private function dealFor(UgcDisputeType $type, string $kind): Booking|Candidature
    {
        $form = $kind === 'booking' ? 'product_booking' : 'paid_mission';

        $deal = match ($type) {
            UgcDisputeType::ReceptionContested, UgcDisputeType::ProductDamaged => $this->makeReceivedDeal($form),
            UgcDisputeType::ProductNotReceived => $this->makeShippedDeal($form),
            UgcDisputeType::FalseVisitConfirmation => $this->makeVisitedPrestation('prestation_only'),
            UgcDisputeType::PrestationNotProvided => $this->makePrestationDeal('prestation_only'),
        };
        if ($deal instanceof Booking) {
            $this->assertSame(BookingStatus::Accepted, $deal->status);
        }

        return $deal;
    }

    /** Ce que pose AccountErasure ; la suppression réelle refuse un séquestre encore bloqué. */
    private function deleteFaceAccount(): void
    {
        $this->faceUser->update(['email' => User::anonymizedEmailFor($this->faceUser->id)]);
        $this->face->forceFill(['prenom' => 'Utilisateur', 'nom' => 'supprimé', 'anonymized_at' => now()])->save();
    }
}
