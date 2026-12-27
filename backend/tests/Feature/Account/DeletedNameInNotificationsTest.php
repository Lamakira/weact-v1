<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\UgcDisputeType;
use App\Events\BookingAccepted;
use App\Events\BookingCancelled;
use App\Events\BookingCommissionPaid;
use App\Events\BookingCreated;
use App\Events\BookingExpired;
use App\Events\BookingRefused;
use App\Events\ProductReceived;
use App\Events\ShipmentConfirmed;
use App\Events\UgcDisputeOpened;
use App\Events\UgcDisputeWithdrawn;
use App\Events\UgcMissionDealAccepted;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\User;
use App\Services\Account\AccountErasure;
use App\Services\Account\DeletedNameInNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Décision du Product Owner (2026-12-17) : le nom d'un compte supprimé devient « Utilisateur supprimé » dans
 * les notifications déjà reçues par les autres.
 */
class DeletedNameInNotificationsTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const NEW_NAME = DeletedNameInNotifications::REPLACEMENT;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Mail::fake();
        $this->setUpDisputeParties();
    }

    // ---------------------------------------------------------------- Textes écrits par le vrai code

    public function test_the_notifications_really_sent_about_a_face_lose_its_name(): void
    {
        $name = $this->face->display_name;
        $booking = $this->booking();
        BookingAccepted::dispatch($booking);
        BookingRefused::dispatch($booking);
        BookingRefused::dispatch($booking, true);
        BookingExpired::dispatch($booking);
        BookingCancelled::dispatch($this->booking(BookingStatus::CancelledByFace));
        $deal = $this->makeReceivedDeal('paid_mission');
        $this->assertInstanceOf(Candidature::class, $deal);
        UgcMissionDealAccepted::dispatch($deal);
        ProductReceived::dispatch($deal->shipment);
        $dispute = $this->makeDispute($deal, UgcDisputeType::ProductNotReceived);
        UgcDisputeOpened::dispatch($dispute);
        UgcDisputeWithdrawn::dispatch($dispute);

        $this->assertNamed($this->producerUser, 9, [$name, 'Aïcha']);
        $this->erase($this->faceUser);

        $this->assertAllReplaced($this->producerUser, 9, ['Aïcha', 'Dossou', $name]);
    }

    public function test_the_notifications_really_sent_about_a_producer_lose_its_name(): void
    {
        $booking = $this->booking();
        BookingCreated::dispatch($booking);
        BookingExpired::dispatch($booking);
        BookingCommissionPaid::dispatch($booking);
        BookingCancelled::dispatch($this->booking(BookingStatus::CancelledByProducer));
        $deal = $this->makeReceivedDeal('product_booking');
        ShipmentConfirmed::dispatch($deal->shipment);
        $dispute = $this->makeDispute($deal);
        UgcDisputeOpened::dispatch($dispute);
        UgcDisputeWithdrawn::dispatch($dispute);

        $this->assertNamed($this->faceUser, 7, ['Nala Cosmétiques']);
        $this->erase($this->producerUser);

        $this->assertAllReplaced($this->faceUser, 7, ['Nala']);
    }

    // ---------------------------------------------------------------- Les autres phrases

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function sentencesAboutAFace(): array
    {
        return [
            'paiement' => ['booking_payment_reminder', 'booking_id', 'Rappel : votre booking avec {nom} expire dans environ 3h. Payez maintenant.'],
            'tournage' => ['shooting_day_reminder', 'booking_id', 'Rappel : votre tournage avec {nom} a lieu demain.'],
            'évaluation' => ['booking_rating_received', 'booking_id', '{nom} vous a laissé une évaluation de 5/5.'],
            'date proposée' => ['booking_date_change_proposed', 'booking_id', '{nom} propose de déplacer votre tournage au 3 janvier.'],
            'date retirée' => ['booking_date_change_withdrawn', 'booking_id', '{nom} a retiré sa proposition : le tournage reste le 2 janvier.'],
            'date acceptée' => ['booking_date_change_accepted', 'booking_id', '{nom} a accepté la nouvelle date : le tournage a lieu le 3 janvier.'],
            'date refusée' => ['booking_date_change_kept', 'booking_id', '{nom} a refusé la nouvelle date : le tournage reste le 2 janvier.'],
            'place libérée' => ['mission_place_freed', 'candidature_id', "{nom} n'a pas confirmé sa participation à « Pub » : sa place est libérée."],
            'participation expirée' => ['mission_face_confirmation_expired', 'candidature_id', "{nom} n'a pas confirmé sa participation à « Pub » : sa place est libérée."],
            'départ' => ['mission_date_change_withdrawn', 'candidature_id', '{nom} a quitté la mission « Pub » après le changement de date.'],
            'absence contestée' => ['mission_attendance_disputed', 'entry_id', '{nom} conteste son absence à la mission « Pub ».'],
            'vidéos non terminées' => ['candidature_withdrawn_unavailable', 'candidature_id', "{nom} n'a pas terminé ses vidéos pour la mission « Pub ». Sa place est libérée et rouverte aux candidatures jusqu'au 3 janvier 2027."],
            'raison donnée' => ['ugc_dispute_resolved', 'ugc_dispute_id', 'Un administrateur a donné raison à {nom} sur « Coffret ». Le deal est clos.'],
            'réception enregistrée' => ['ugc_dispute_resolved', 'ugc_dispute_id', "Un administrateur a donné raison à {nom} et a enregistré la réception de « Coffret ». {nom} a jusqu'au 3 janvier 2027 à 10:00 pour envoyer sa vidéo Unboxing."],
            'produit abîmé signalé' => ['ugc_dispute_opened', 'ugc_dispute_id', "{nom} signale un problème sur « Coffret ». Un administrateur compare ses photos et les vôtres, puis tranche. Ses délais sont arrêtés pendant ce temps. Motif\u{00A0}: « Le produit est abîmé »"],
            'signalement retiré' => ['ugc_dispute_withdrawn', 'ugc_dispute_id', '{nom} a retiré son signalement sur « Coffret ». Le litige est fermé et le deal continue.'],
            'deal repris' => ['ugc_dispute_resolved', 'ugc_dispute_id', "Un administrateur vous a donné raison sur « Coffret ». Le deal reprend\u{00A0}: {nom} a jusqu'au 26 décembre 2026 à 17:05 pour envoyer sa vidéo Unboxing."],
            'vidéo retirée' => ['ugc_video_withdrawn', 'ugc_dispute_id', "Le litige sur « Coffret » a clos le deal. La vidéo Unboxing d'{nom} vous est retirée\u{00A0}: ne l'utilisez plus et supprimez toute copie que vous avez téléchargée."],
            'prestation non assurée signalée' => ['ugc_dispute_opened', 'ugc_dispute_id', "{nom} signale une prestation non assurée pour « Soin ». Un administrateur vérifie avec vous deux, puis tranche. Motif\u{00A0}: « L’établissement était fermé »"],
            'renoncement' => ['ugc_place_renounced', 'candidature_id', "{nom} a renoncé à sa place pour « Soin ». La place est rouverte aux candidatures jusqu'au 3 janvier 2027."],
            'passage encore possible, avec le motif' => ['ugc_dispute_resolved', 'ugc_dispute_id', "Un administrateur vous a donné raison sur « Soin ». Le deal continue\u{00A0}: {nom} peut confirmer son passage jusqu'au 5 janvier 2027. Motif de l'administrateur\u{00A0}: « Vérifié. »"],
            'deal repris, avec le motif' => ['ugc_dispute_resolved', 'ugc_dispute_id', "Un administrateur vous a donné raison sur « Coffret ». Le deal reprend\u{00A0}: {nom} a jusqu'au 26 décembre 2026 à 17:05 pour envoyer sa vidéo Unboxing. Motif de l'administrateur\u{00A0}: « Vérifié. »"],
            'passage encore possible' => ['ugc_dispute_resolved', 'ugc_dispute_id', "Un administrateur vous a donné raison sur « Soin ». Le deal continue\u{00A0}: {nom} peut confirmer son passage jusqu'au 5 janvier 2027."],
        ];
    }

    #[DataProvider('sentencesAboutAFace')]
    public function test_every_sentence_that_names_a_face_is_covered(string $type, string $key, string $sentence): void
    {
        $id = $this->notify($this->producerUser, $type, str_replace('{nom}', 'Aïcha Dossou', $sentence), array_intersect_key($this->keysOfAPlace(), [$key => true]));

        $this->erase($this->faceUser);

        $this->assertSame(str_replace('{nom}', self::NEW_NAME, $sentence), $this->message($id), $key);
    }

    public function test_the_sentences_that_name_a_producer_are_covered(): void
    {
        $keys = $this->keysOfAPlace();
        $sentences = [
            'booking_response_reminder' => 'Rappel : {nom} attend votre réponse à sa demande de booking.',
            'mission_attendance_absent' => "Le Producer {nom} vous a déclarée absente pour la mission «\u{a0}Pub\u{a0}».",
            'ugc_dispute_resolved' => 'Un administrateur a donné raison à {nom} sur « Coffret ».',
            'ugc_dispute_opened' => '{nom} conteste votre passage pour « Soin ». Un administrateur compare vos photos et va trancher.',
            'ugc_video_withdrawn' => "Le litige sur « Coffret » a clos le deal. Votre vidéo Unboxing a été retirée à {nom}\u{00A0}: il ne peut plus la voir ni la télécharger.",
        ];
        $ids = array_map(fn (string $type): int => $this->notify($this->faceUser, $type, str_replace('{nom}', 'Nala Cosmétiques', $sentences[$type]), $keys), array_combine(array_keys($sentences), array_keys($sentences)));

        $this->erase($this->producerUser);

        foreach ($ids as $type => $id) {
            $this->assertSame(str_replace('{nom}', self::NEW_NAME, $sentences[$type]), $this->message($id), $type);
        }
    }

    // ---------------------------------------------------------------- Ce qui ne change pas

    public function test_a_namesake_and_the_same_word_elsewhere_do_not_change(): void
    {
        $mine = $this->booking();
        $namesake = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => Face::factory()->create(['prenom' => 'Aïcha', 'nom' => 'Dossou'])->id,
        ]);
        $theirs = $this->booking(face: $namesake);
        $kept = [
            $this->notify($this->producerUser, 'booking_accepted', 'Aïcha Dossou a accepté votre booking', ['booking_id' => $theirs->id]),
            $this->notify($this->producerUser, 'booking_accepted', 'Aïcha Dossou a accepté votre booking', []),
            $this->notify($this->producerUser, 'new_candidature', 'Nouvelle candidature reçue pour la mission "Aïcha Dossou a accepté"', ['booking_id' => $mine->id]),
            $this->notify($namesake, 'booking_accepted', 'Aïcha Dossou a accepté votre booking', ['booking_id' => $mine->id]),
            $this->notify($this->producerUser, 'booking_expired', 'Votre booking avec La Face a expiré car le délai est passé.', ['booking_id' => $mine->id]),
        ];
        $mixed = $this->notify($this->producerUser, 'ugc_product_received', 'Aïcha Dossou a confirmé la réception de « Savon Aïcha Dossou »', ['booking_id' => $mine->id]);
        $before = DB::table('notifications')->whereIn('id', $kept)->get()->toArray();

        $this->erase($this->faceUser);

        $this->assertEquals($before, DB::table('notifications')->whereIn('id', $kept)->get()->toArray());
        $this->assertSame(self::NEW_NAME.' a confirmé la réception de « Savon Aïcha Dossou »', $this->message($mixed));
    }

    public function test_only_the_text_changes(): void
    {
        $id = $this->notify($this->producerUser, 'booking_refused', 'Aïcha Dossou a refusé votre booking', [
            'booking_id' => $this->booking()->id, 'automatic' => false, 'url' => '/producer/bookings/x',
        ], ['read_at' => '2026-11-02 10:00:00', 'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-02 10:00:00']);
        $before = (array) DB::table('notifications')->find($id);

        $this->erase($this->faceUser);

        $after = (array) DB::table('notifications')->find($id);
        $this->assertEquals(
            [...json_decode($before['data'], true), 'message' => self::NEW_NAME.' a refusé votre booking'],
            json_decode($after['data'], true),
        );
        unset($before['data'], $after['data']);
        $this->assertSame($before, $after);
    }

    public function test_a_name_changed_since_the_message_is_replaced_too(): void
    {
        $id = $this->notify($this->producerUser, 'booking_accepted', 'Aïcha d\'Avant a accepté votre booking', ['booking_id' => $this->booking()->id]);

        $this->erase($this->faceUser);

        $this->assertSame(self::NEW_NAME.' a accepté votre booking', $this->message($id));
    }

    // ---------------------------------------------------------------- Notifications qui ne portent que la mission

    public function test_a_confirmation_known_by_its_mission_only_is_found_by_the_first_name(): void
    {
        [$mission] = $this->missionWith($this->face);
        $this->candidate($mission, 'Reine');
        $mine = $this->notify($this->producerUser, 'face_confirmed_participation', 'Aïcha a confirmé sa participation à la mission "Aïcha".', ['mission_id' => $mission->id]);
        $other = $this->notify($this->producerUser, 'face_confirmed_participation', 'Reine a confirmé sa participation à la mission "Aïcha".', ['mission_id' => $mission->id]);

        $this->erase($this->faceUser);

        $this->assertSame(self::NEW_NAME.' a confirmé sa participation à la mission "Aïcha".', $this->message($mine));
        $this->assertSame('Reine a confirmé sa participation à la mission "Aïcha".', $this->message($other));
    }

    public function test_a_first_name_shared_on_the_mission_is_left_alone(): void
    {
        [$mission] = $this->missionWith($this->face);
        $this->candidate($mission, 'Aïcha');
        $id = $this->notify($this->producerUser, 'ugc_deal_accepted', 'Aïcha a accepté votre mission UGC "Pub"', ['mission_id' => $mission->id]);

        $this->erase($this->faceUser);

        $this->assertSame('Aïcha a accepté votre mission UGC "Pub"', $this->message($id));
    }

    public function test_new_confirmations_carry_the_candidature_and_need_no_first_name(): void
    {
        $this->face->update(['date_naissance' => '1995-01-01']);
        [$mission, $candidature] = $this->missionWith($this->face);
        $this->candidate($mission, 'Aïcha');
        UgcMissionDealAccepted::dispatch($candidature);
        $id = Notification::query()->where('type', 'ugc_deal_accepted')->sole()->id;

        $this->erase($this->faceUser);

        $this->assertStringStartsWith(self::NEW_NAME.' a accepté', $this->message($id));
    }

    // ---------------------------------------------------------------- Reprise et comptes déjà supprimés

    public function test_the_nightly_command_replaces_the_name_of_an_account_already_deleted(): void
    {
        $booking = $this->booking();
        [$mission] = $this->missionWith($this->face);
        $this->erase($this->faceUser);
        $ids = [
            $this->notify($this->producerUser, 'booking_accepted', 'Aïcha Dossou a accepté votre booking', ['booking_id' => $booking->id]),
            $this->notify($this->producerUser, 'face_confirmed_participation', 'Aïcha a confirmé sa participation à la mission "Pub".', ['mission_id' => $mission->id]),
        ];

        $this->artisan('accounts:finish-deletions')->assertSuccessful();

        foreach ($ids as $id) {
            $this->assertStringStartsWith(self::NEW_NAME, $this->message($id));
        }
        $state = DB::table('notifications')->get()->toArray();
        $this->artisan('accounts:finish-deletions')->assertSuccessful();
        $this->assertEquals($state, DB::table('notifications')->get()->toArray());
    }

    public function test_the_nightly_command_leaves_a_confirmation_that_may_come_from_a_living_face(): void
    {
        [$mission] = $this->missionWith($this->face);
        $this->candidate($mission, 'Reine');
        $this->erase($this->faceUser);
        $id = $this->notify($this->producerUser, 'face_confirmed_participation', 'Aïcha a confirmé sa participation à la mission "Pub".', ['mission_id' => $mission->id]);

        $this->artisan('accounts:finish-deletions')->assertSuccessful();

        $this->assertStringStartsWith('Aïcha', $this->message($id));
    }

    public function test_a_failure_never_blocks_the_deletion_nor_writes_the_name_in_the_logs(): void
    {
        $this->notify($this->producerUser, 'booking_accepted', 'Aïcha Dossou a accepté votre booking', ['booking_id' => $this->booking()->id]);
        DB::listen(function ($query): void {
            if (str_starts_with($query->sql, 'update `notifications`')) {
                throw new \RuntimeException('échec sur Aïcha Dossou');
            }
        });
        Log::spy();

        $this->withToken(Admin::factory()->create()->createToken('admin-token', ['2fa'])->plainTextToken)
            ->deleteJson("/api/v1/admin/faces/{$this->face->uuid}")->assertOk();

        $this->assertTrue(User::isDeletedAccount($this->faceUser->id));
        Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context): bool => ! str_contains($message.json_encode($context, JSON_UNESCAPED_UNICODE), 'Aïcha'));
    }

    public function test_many_notifications_are_read_in_lots(): void
    {
        $booking = $this->booking();
        DB::table('notifications')->insert(array_map(fn (int $i): array => [
            'uuid' => fake()->uuid(), 'user_id' => $this->producerUser->id, 'type' => 'shooting_day_reminder',
            'data' => json_encode(['message' => 'Rappel : votre tournage avec Aïcha Dossou a lieu demain.', 'booking_id' => $booking->id]),
        ], range(1, 1100)));

        $this->erase($this->faceUser);

        $this->assertSame(1100, DB::table('notifications')->where('data->message', 'Rappel : votre tournage avec '.self::NEW_NAME.' a lieu demain.')->count());
    }

    // ---------------------------------------------------------------- Outils

    private function erase(User $user): void
    {
        app(AccountErasure::class)->erase($user->fresh(), function (): void {});
    }

    private function booking(BookingStatus $status = BookingStatus::Completed, ?User $face = null): Booking
    {
        return Booking::factory()->create([
            'face_id' => ($face ?? $this->faceUser)->id, 'producer_id' => $this->producerUser->id, 'status' => $status, 'type_contenu' => 'Publicité',
        ]);
    }

    /** @return array{0: Mission, 1: Candidature} */
    private function missionWith(Face $face): array
    {
        $mission = Mission::factory()->create(['producer_id' => $this->producer->id]);

        return [$mission, Candidature::factory()->create(['face_id' => $face->id, 'mission_id' => $mission->id, 'status' => CandidatureStatus::Completed])];
    }

    private function candidate(Mission $mission, string $firstName): void
    {
        $user = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => Face::factory()->create(['prenom' => $firstName])->id,
        ]);
        Candidature::factory()->create(['face_id' => $user->userable_id, 'mission_id' => $mission->id, 'status' => CandidatureStatus::Completed]);
    }

    /** @return array<string, int|string> */
    private function keysOfAPlace(): array
    {
        $deal = $this->makeReceivedDeal('paid_mission');
        $this->assertInstanceOf(Candidature::class, $deal);

        return [
            'booking_id' => $this->booking()->id,
            'mission_id' => $deal->mission_id,
            'candidature_id' => $deal->id,
            'entry_id' => $deal->paymentEntry->id,
            'ugc_dispute_id' => $this->makeDispute($deal)->uuid,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $columns
     */
    private function notify(User $user, string $type, string $message, array $data, array $columns = []): int
    {
        return DB::table('notifications')->insertGetId([
            'uuid' => fake()->uuid(), 'user_id' => $user->id, 'type' => $type, 'data' => json_encode(['message' => $message, ...$data]), ...$columns,
        ]);
    }

    private function message(int $id): string
    {
        return (string) Notification::query()->findOrFail($id)->data['message'];
    }

    /** @param  list<string>  $names */
    private function assertNamed(User $user, int $count, array $names): void
    {
        $messages = Notification::query()->where('user_id', $user->id)->get()->map(fn (Notification $row): string => $row->data['message']);
        $this->assertCount($count, $messages);
        foreach ($messages as $message) {
            $this->assertTrue(str_replace($names, '', $message) !== $message, $message);
        }
    }

    /** @param  list<string>  $names */
    private function assertAllReplaced(User $user, int $count, array $names): void
    {
        $messages = Notification::query()->where('user_id', $user->id)->get()->map(fn (Notification $row): string => $row->data['message']);
        $this->assertGreaterThanOrEqual($count, $messages->count());
        foreach ($messages as $message) {
            $this->assertSame(str_replace($names, '', $message), $message);
        }
        $this->assertCount($count, $messages->filter(fn (string $message): bool => str_contains($message, self::NEW_NAME)));
    }
}
