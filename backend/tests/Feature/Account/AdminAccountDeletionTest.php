<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\FinancialEventType;
use App\Enums\MissionPaymentStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\BookingMessage;
use App\Models\Candidature;
use App\Models\Conversation;
use App\Models\EscrowTransaction;
use App\Models\Experience;
use App\Models\Face;
use App\Models\FacePhoto;
use App\Models\FaceSubscription;
use App\Models\FaceVideo;
use App\Models\FinancialEvent;
use App\Models\Message;
use App\Models\Mission;
use App\Models\MissionPayment;
use App\Models\MissionPaymentCandidature;
use App\Models\Producer;
use App\Models\SignatureChallenge;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WhatsappMessage;
use App\Models\WithdrawalRequest;
use App\Services\Auth\GoogleAccountLinker;
use App\Services\FaceExclusivityService;
use App\Services\FedapayService;
use Carbon\CarbonInterface;
use FedaPay\Transaction;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Suppression d'un compte par l'admin (#300) : même règle que la suppression par la personne.
 * L'identité est effacée, les paiements restent, et le compte quitte les listes de l'admin.
 */
class AdminAccountDeletionTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const TRANSACTION = 7300;

    private const NUMBER = '2290197445566';

    /** Valeurs personnelles posées sur chaque compte : aucune ne doit survivre. */
    private const PERSONAL = [
        'Zinsou', 'Mahougnon', 'zinsou.compte', 'Bio de Zinsou', '97445566', '203.0.113.9', 'google-zinsou',
        'Porto-Novo', 'Texte de Zinsou', 'Motivation de Zinsou', 'Litige de Zinsou', 'zinsou.jpg', 'zinsou.mp4',
        'Rôle de Zinsou', '6.4969',
    ];

    /**
     * Chaque colonne des trois tables d'un compte : « effacée » = vidée ou remplacée à la suppression,
     * « gardée » = ni contact ni identité. Une colonne nouvelle se classe ici, et s'efface dans
     * AccountErasure si elle dit qui est la personne ou comment la joindre.
     */
    private const COLUMNS = [
        'users' => [
            'effacée' => [
                'email', 'pending_email', 'consent_ip', 'password', 'google_id', 'google_linked_at', 'is_active', 'remember_token',
                'whatsapp_opt_in_at', 'whatsapp_opt_in_number',
            ],
            'gardée' => [
                'id', 'balance', 'email_verified_at', 'consent_given_at', 'consent_version', 'userable_type', 'userable_id',
                'created_at', 'updated_at', 'whatsapp_invite_dismissed_at',
            ],
        ],
        'faces' => [
            'effacée' => [
                'nom', 'prenom', 'username', 'sexe', 'date_naissance', 'nationalite', 'langues', 'profile_photo', 'profile_photo_thumbnail',
                'profile_photo_medium', 'profile_photo_grid', 'profile_photo_large', 'presentation_video', 'presentation_video_light',
                'presentation_video_thumbnail', 'bio', 'ville', 'pays', 'whatsapp_number', 'taille', 'poids', 'taille_tshirt', 'taille_veste',
                'taille_pantalon', 'pointure', 'categories', 'niches', 'tarif_horaire', 'tarif_journalier', 'is_available', 'is_exclusive',
                'anonymized_at',
            ],
            'gardée' => ['id', 'uuid', 'ugc_paid_only', 'show_age', 'rating_penalty', 'created_at', 'updated_at', 'last_page1_exposed_at'],
        ],
        'producers' => [
            'effacée' => [
                'slug', 'agency_name', 'first_name', 'last_name', 'profile_photo', 'profile_photo_thumbnail', 'profile_photo_medium',
                'profile_photo_grid', 'profile_photo_large', 'bio', 'whatsapp_number', 'agency_logo', 'agency_logo_thumbnail', 'anonymized_at',
            ],
            'gardée' => ['id', 'uuid', 'type', 'created_at', 'updated_at'],
        ],
    ];

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        $this->freezeSecond();
        $this->setUpDisputeParties();
        $this->adminToken = Admin::factory()->create()->createToken('admin-token', ['2fa'])->plainTextToken;
    }

    /** @return array<string, array{0: string}> */
    public static function accounts(): array
    {
        return ['Face' => ['face'], 'Producteur' => ['producer']];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function accountsByPath(): array
    {
        return [
            'Face, par l\'admin' => ['face', 'admin'],
            'Face, par elle-même' => ['face', 'self'],
            'Producteur, par l\'admin' => ['producer', 'admin'],
            'Producteur, par lui-même' => ['producer', 'self'],
        ];
    }

    // ---------------------------------------------------------------- Argent

    #[DataProvider('accounts')]
    public function test_an_admin_deletion_leaves_the_revenue_and_the_volume_unchanged(string $type): void
    {
        $this->paidAndFinishedDeals();
        $before = $this->financePage();
        foreach (['from_bookings', 'from_missions', 'volume_bookings', 'volume_missions', 'subscriptions'] as $figure) {
            $this->assertGreaterThan(0, $before[$figure], $figure);
        }

        $this->deleteByAdmin($type)->assertOk();

        $this->assertSame($before, $this->financePage());
    }

    #[DataProvider('accounts')]
    public function test_a_booking_with_a_financial_event_does_not_make_the_deletion_fail(string $type): void
    {
        $booking = $this->finishedBooking();
        $event = $this->paymentEvent($booking);

        $this->deleteByAdmin($type)->assertOk();

        $this->assertModelExists($booking);
        $this->assertModelExists($event);
    }

    #[DataProvider('accounts')]
    public function test_every_money_row_stays_with_the_same_amounts(string $type): void
    {
        $this->paidAndFinishedDeals();
        $this->paymentEvent($this->finishedBooking());
        $user = $this->userOf($type);
        WalletTransaction::factory()->create(['user_id' => $user->id, 'type' => 'credit', 'amount' => 40000, 'status' => 'completed']);
        WalletTransaction::factory()->debit()->create(['user_id' => $user->id, 'amount' => 40000, 'status' => 'completed']);
        WithdrawalRequest::factory()->approved()->create(['user_id' => $user->id, 'amount' => 40000]);
        $before = $this->moneyRows();
        foreach ($before as $table => $rows) {
            $this->assertNotSame([], $rows, $table);
        }

        $this->deleteByAdmin($type)->assertOk();

        $this->assertSame($before, $this->moneyRows());
    }

    // ---------------------------------------------------------------- Même règle pour les deux chemins

    /**
     * Deux comptes jumeaux, l'un supprimé par la personne, l'autre par l'admin : chaque colonne de
     * chaque ligne personnelle finit pareil.
     */
    #[DataProvider('accounts')]
    public function test_both_paths_erase_the_same_personal_data(string $type): void
    {
        $bySelf = $this->accountWithPersonalData($type);
        $byAdmin = $this->accountWithPersonalData($type, '2');
        $full = $this->personalData($byAdmin);
        $this->assertSame($this->shape($full), $this->shape($this->personalData($bySelf)));
        foreach (self::PERSONAL as $value) {
            if ($type === 'face' || ! in_array($value, ['Porto-Novo', 'Motivation de Zinsou', 'Rôle de Zinsou', 'zinsou.mp4', 'zinsou.compte'], true)) {
                $this->assertStringContainsString($value, $this->dump($full), "Donnée de test absente : {$value}");
            }
        }

        $this->deleteBySelf($bySelf)->assertOk();
        $this->deleteByAdmin($type, $byAdmin)->assertOk();

        $erased = $this->personalData($byAdmin);
        $this->assertSame(['remplacé', 'remplacé'], [$erased['account']['password'], $erased['account']['remember_token']]);
        $this->assertSame($this->personalData($bySelf), $erased);
        foreach (self::PERSONAL as $value) {
            $this->assertStringNotContainsStringIgnoringCase($value, $this->dump($erased));
        }
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertNotNull($this->profileOf($byAdmin)->anonymized_at);
        $this->assertTrue(User::isDeletedAccount($byAdmin->id));
    }

    /** Le test des deux chemins ne voit pas une colonne oubliée par les deux : celui-ci si. */
    public function test_every_column_of_an_account_is_classified(): void
    {
        foreach (self::COLUMNS as $table => $classes) {
            $this->assertEqualsCanonicalizing(
                [...$classes['effacée'], ...$classes['gardée']],
                Schema::getColumnListing($table),
                "Colonne de {$table} à classer « effacée » ou « gardée » dans COLUMNS",
            );
        }
    }

    #[DataProvider('accountsByPath')]
    public function test_every_column_ends_as_it_is_classified(string $type, string $path): void
    {
        $user = $this->accountWithPersonalData($type);
        $rows = fn (): array => [
            'users' => (array) DB::table('users')->find($user->id),
            $type === 'face' ? 'faces' : 'producers' => (array) DB::table($type === 'face' ? 'faces' : 'producers')->find($user->userable_id),
        ];
        $before = $rows();

        ($path === 'admin' ? $this->deleteByAdmin($type, $user) : $this->deleteBySelf($user))->assertOk();

        foreach ($rows() as $table => $row) {
            foreach (self::COLUMNS[$table]['effacée'] as $column) {
                if ($column !== 'anonymized_at') {
                    $this->assertNotNull($before[$table][$column], "Donnée de test absente : {$table}.{$column}");
                }
                $this->assertNotSame($before[$table][$column], $row[$column], "{$table}.{$column} n'est pas effacée");
            }
            foreach (self::COLUMNS[$table]['gardée'] as $column) {
                $this->assertSame($before[$table][$column], $row[$column], "{$table}.{$column} a changé");
            }
        }
    }

    /** Le journal WhatsApp reste, sans le numéro : ni en clair, ni dans l'identifiant de Meta, ni dans un texte d'erreur. */
    #[DataProvider('accountsByPath')]
    public function test_the_whatsapp_log_stays_without_the_number(string $type, string $path): void
    {
        $user = $this->userOf($type);
        $other = $this->userOf($type === 'face' ? 'producer' : 'face');
        foreach ([$user, $other] as $recipient) {
            $this->whatsappMessage($recipient);
        }

        $this->deleteThrough($path, $type)->assertOk();

        $columns = ['to', 'wamid', 'error_message', 'error_code', 'status', 'template'];
        $this->assertSame(
            ['[supprimé]', null, null, '131026', 'failed', 'weact_unread_message'],
            array_values(WhatsappMessage::query()->where('user_id', $user->id)->sole()->only($columns)),
        );
        $this->assertSame(self::NUMBER, WhatsappMessage::query()->where('user_id', $other->id)->sole()->to);
    }

    /**
     * Un code déjà utilisé a signé un contrat : il reste, comme le contrat. Un lien envoyé à l'adresse
     * seulement demandée (pending_email) est celui du compte qui la porte déjà : il reste aussi.
     */
    #[DataProvider('accountsByPath')]
    public function test_unused_codes_and_reset_links_are_erased_and_a_used_signature_stays(string $type, string $path): void
    {
        $user = $this->userOf($type);
        $user->update(['pending_email' => 'nouvelle@example.com']);
        $kept = $this->signatureCode($user, now());
        $this->signatureCode($user, null);
        foreach ([$user->email, 'nouvelle@example.com', 'autre@example.com'] as $email) {
            DB::table('password_reset_tokens')->insert(['email' => $email, 'token' => 'jeton', 'created_at' => now()]);
        }

        $this->deleteThrough($path, $type)->assertOk();

        $this->assertSame([$kept->id], SignatureChallenge::query()->pluck('id')->all());
        $this->assertSame($kept->email, $kept->fresh()?->email);
        $this->assertEqualsCanonicalizing(['autre@example.com', 'nouvelle@example.com'], DB::table('password_reset_tokens')->pluck('email')->all());
    }

    #[DataProvider('accountsByPath')]
    public function test_the_media_of_ugc_deals_stay(string $type, string $path): void
    {
        $photos = [];
        foreach (['product_booking', 'product_mission'] as $form) {
            $deal = $this->finish($this->makeReceivedDeal($form));
            Storage::disk('local')->put("products/{$form}.webp", 'photo');
            $photos[] = $deal->shipment->productPhotos()->create([
                'kind' => 'reception', 'position' => 1, 'disk' => 'local', 'filename' => "{$form}.webp",
            ]);
        }

        $this->deleteThrough($path, $type)->assertOk();

        foreach ($photos as $photo) {
            $this->assertModelExists($photo);
            Storage::disk('local')->assertExists('products/'.$photo->filename);
        }
    }

    #[DataProvider('accountsByPath')]
    public function test_an_unpaid_booking_is_cancelled_and_the_other_party_is_told(string $type, string $path): void
    {
        $booking = Booking::factory()->create([
            'face_id' => $this->faceUser->id, 'producer_id' => $this->producerUser->id, 'status' => BookingStatus::Pending,
        ]);

        $this->deleteThrough($path, $type)->assertOk();

        $this->assertSame(
            $type === 'face' ? BookingStatus::CancelledByFace : BookingStatus::CancelledByProducer,
            $booking->fresh()->status,
        );
        $this->assertDatabaseHas('notifications', ['user_id' => $this->userOf($type === 'face' ? 'producer' : 'face')->id, 'type' => 'booking_cancelled']);
    }

    #[DataProvider('accounts')]
    public function test_an_account_without_any_payment_follows_the_same_rule(string $type): void
    {
        $user = $this->userOf($type);

        $this->deleteByAdmin($type)->assertOk()->assertJsonPath('message', 'Compte supprimé');

        $this->assertTrue(User::isDeletedAccount($user->id));
        $this->assertModelExists($this->profileOf($user));
        $this->assertFalse($user->fresh()->is_active);
    }

    // ---------------------------------------------------------------- Connexion et sessions

    #[DataProvider('accounts')]
    public function test_the_account_can_no_longer_sign_in_and_the_admin_stays_signed_in(string $type): void
    {
        $user = $this->userOf($type);
        $user->forceFill(['google_id' => 'google-parti', 'remember_token' => 'souvenir'])->save();
        $email = $user->email;
        $user->createToken('auth-token');

        $this->deleteByAdmin($type)->assertOk();

        $this->assertSame(0, $user->tokens()->count());
        $this->assertNull($user->fresh()->remember_token);
        $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'password'])->assertUnauthorized();
        $identity = ['sub' => 'google-parti', 'email' => $email, 'email_verified' => true, 'given_name' => 'A', 'family_name' => 'B', 'name' => 'A B'];
        $this->assertSame(GoogleAccountLinker::OUTCOME_NEEDS_COMPLETION, app(GoogleAccountLinker::class)->resolve($identity, 'login')['outcome']);
        $this->withToken($this->adminToken)->getJson('/api/v1/admin/me')->assertOk();
    }

    #[DataProvider('accountsByPath')]
    public function test_the_web_sessions_of_the_account_are_closed_and_no_other(string $type, string $path): void
    {
        $user = $this->userOf($type);
        $this->webSession('compte', $user->id);
        $this->webSession('autre', $this->userOf($type === 'face' ? 'producer' : 'face')->id);

        $this->deleteThrough($path, $type)->assertOk();

        $this->assertSame(['autre'], DB::table('sessions')->pluck('id')->all());
    }

    /** sessions.user_id porte aussi bien un id d'admin qu'un id de compte : un homonyme garde la sienne. */
    public function test_the_session_of_an_admin_with_the_same_id_stays_open(): void
    {
        Admin::factory()->create(['id' => $this->faceUser->id + 50000]);
        DB::table('users')->where('id', $this->faceUser->id)->update(['id' => $this->faceUser->id + 50000]);
        $id = $this->faceUser->id + 50000;
        $this->webSession('admin', $id);

        $this->deleteByAdmin('face', User::query()->findOrFail($id))->assertOk();

        $this->assertSame(['admin'], DB::table('sessions')->pluck('id')->all());
    }

    // ---------------------------------------------------------------- Cas limites

    #[DataProvider('accounts')]
    public function test_a_profile_without_a_user_is_anonymized_and_hidden(string $type): void
    {
        $user = $this->userOf($type);
        $profile = $this->profileOf($user);
        $profile->update(['bio' => 'Bio restée', 'whatsapp_number' => '+22997000009']);
        if ($profile instanceof Face) {
            FaceSubscription::factory()->create(['face_id' => $profile->id]);
        } else {
            Mission::factory()->completed()->create(['producer_id' => $profile->id]);
            Mission::factory()->draft()->create(['producer_id' => $profile->id]);
        }
        $user->delete();

        $this->deleteByAdmin($type, $profile)->assertOk();

        $profile = $profile->fresh();
        $this->assertNotNull($profile->anonymized_at);
        $this->assertNull($profile->bio);
        $this->assertNull($profile->whatsapp_number);
        $this->assertStringNotContainsString($type === 'face' ? 'Dossou' : 'Nala', $this->dump($profile->getAttributes()));
        $this->assertTrue(User::isDeletedProfile($profile::class, $profile->id));
        $this->assertTrue(User::isDeletedProfile($profile::class, $profile->id, lock: true));
        $this->assertSame([], $this->listed($type));
        $this->assertSame(0, Mission::query()->where('status', MissionStatus::Draft)->count());
        $this->admin()->getJson('/api/v1/admin/missions')->assertOk();
        $this->admin()->getJson('/api/v1/admin/face-subscriptions')->assertOk();
    }

    #[DataProvider('accountsByPath')]
    public function test_deleting_a_deleted_account_changes_nothing(string $type, string $path): void
    {
        $this->paidAndFinishedDeals();
        $user = $this->userOf($type);
        $this->deleteThrough($path, $type)->assertOk();
        $this->travel(2)->days();
        // Crédit tardif : la garde refuserait, mais il n'y a plus rien à supprimer.
        $user->fresh()->forceFill(['balance' => 500])->save();
        $before = [$user->fresh()->getAttributes(), $this->profileOf($user)->getAttributes(), $this->moneyRows()];

        $this->deleteByAdmin($type)->assertOk()->assertJsonPath('message', 'Compte supprimé');

        $this->assertSame($before, [$user->fresh()->getAttributes(), $this->profileOf($user)->getAttributes(), $this->moneyRows()]);
    }

    /** @return array<string, array{0: string}> */
    public static function paths(): array
    {
        return ['par l\'admin' => ['admin'], 'par elle-même' => ['self']];
    }

    #[DataProvider('paths')]
    public function test_the_elite_exclusivity_slot_is_released(string $path): void
    {
        $this->face->update(['is_exclusive' => true]);
        $this->assertSame(1, app(FaceExclusivityService::class)->slotsTaken());

        $this->deleteThrough($path, 'face')->assertOk();

        $this->assertSame(0, app(FaceExclusivityService::class)->slotsTaken());
    }

    // ---------------------------------------------------------------- Pendant la suppression

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function arrivalsDuringDeletion(): array
    {
        return [
            'Face, crédit' => ['face', 'credit', 'ACCOUNT_DELETION_BLOCKED'],
            'Producteur, crédit' => ['producer', 'credit', 'ACCOUNT_DELETION_BLOCKED'],
            'Face, paiement en séquestre' => ['face', 'escrow', 'locked_escrow'],
            'Producteur, paiement en séquestre' => ['producer', 'escrow', 'locked_escrow'],
            'Face, litige UGC' => ['face', 'dispute', 'ACCOUNT_DELETION_BLOCKED'],
            'Producteur, litige UGC' => ['producer', 'dispute', 'ACCOUNT_DELETION_BLOCKED'],
            'Face, candidature' => ['face', 'candidature', 'active_candidatures'],
            'Producteur, candidature' => ['producer', 'candidature', 'active_candidatures'],
            'Producteur, mission publiée' => ['producer', 'mission', 'active_missions'],
        ];
    }

    /** L'arrivée a lieu après tous les premiers contrôles, juste avant le verrou. */
    #[DataProvider('arrivalsDuringDeletion')]
    public function test_an_arrival_during_the_admin_deletion_refuses_it_and_changes_nothing(string $type, string $arrival, string $code): void
    {
        $deal = $this->finish($this->makeReceivedDeal('product_booking'));
        $user = $this->userOf($type);
        $user->createToken('auth-token');
        $this->whenTheErasureStarts(fn () => $this->arrive($arrival, $type, $deal));
        $before = [$user->fresh()->makeHidden('balance')->toArray(), $this->profileOf($user)->getAttributes()];

        $this->deleteByAdmin($type)
            ->assertStatus($code === 'ACCOUNT_DELETION_BLOCKED' ? 409 : 422)
            ->assertJsonPath('error.code', $code);

        $this->assertSame($before, [$user->fresh()->makeHidden('balance')->toArray(), $this->profileOf($user)->getAttributes()]);
        $this->assertSame(1, $user->tokens()->count());
    }

    #[DataProvider('accounts')]
    public function test_a_credit_during_the_deletion_by_the_person_refuses_it(string $type): void
    {
        $this->whenTheErasureStarts(fn () => $this->arrive('credit', $type, null));

        $this->deleteBySelf($this->userOf($type))->assertConflict()->assertJsonPath('error.code', 'ACCOUNT_DELETION_BLOCKED');

        $this->assertFalse(User::isDeletedAccount($this->userOf($type)->id));
    }

    #[DataProvider('accounts')]
    public function test_an_open_payment_still_refuses_the_admin(string $type): void
    {
        $this->openPayment($type);
        $this->fedapayReports('pending', now()->subHour());

        $this->deleteByAdmin($type)->assertConflict()
            ->assertJsonPath('error.code', 'ACCOUNT_DELETION_BLOCKED')
            ->assertJsonPath('error.message', "Un paiement est ouvert et concerne ce compte\u{00A0}: attendez qu'il aboutisse, ou réessayez dans 24 heures.");

        $this->assertFalse(User::isDeletedAccount($this->userOf($type)->id));
    }

    // ---------------------------------------------------------------- Écrans de l'admin

    #[DataProvider('accountsByPath')]
    public function test_deleted_accounts_leave_the_list_the_search_and_the_totals(string $type, string $path): void
    {
        $user = $this->userOf($type);
        $kept = $type === 'face'
            ? Face::factory()->withActiveUser()->create(['nom' => 'Restée'])
            : Producer::factory()->create(['first_name' => 'Resté']);
        $this->assertCount(2, $this->listed($type));
        $this->assertSame(2, $this->total($type));
        $this->assertSame([2, 2], $this->registrations($type));

        $this->deleteThrough($path, $type)->assertOk();

        $this->assertSame([$kept->uuid], $this->listed($type));
        foreach (['Utilisateur', 'Supprimé', 'deleted_', "deleted_{$user->id}@anonymized", 'Compte supprimé'] as $search) {
            $this->assertSame([], $this->listed($type, $search), $search);
        }
        $this->assertSame(1, $this->total($type));
        $this->assertSame([1, 1], $this->registrations($type));
    }

    /** Une suppression faite par l'ancien code juste après la migration n'a pas de date : l'adresse suffit. */
    #[DataProvider('accounts')]
    public function test_an_anonymized_address_alone_hides_the_account_everywhere(string $type): void
    {
        $user = $this->userOf($type);
        $user->update(['email' => "deleted_{$user->id}".User::ANONYMIZED_EMAIL_DOMAIN]);

        $this->assertNull($this->profileOf($user)->anonymized_at);
        $this->assertTrue(User::isDeletedProfile($this->profileOf($user)::class, (int) $user->userable_id));
        $this->assertSame([], $this->listed($type));
        $this->assertSame(0, $this->total($type));
    }

    /** Désactivé n'est pas supprimé : l'admin doit pouvoir le retrouver pour le réactiver. */
    #[DataProvider('accounts')]
    public function test_a_deactivated_account_stays_in_the_list(string $type): void
    {
        $this->userOf($type)->update(['is_active' => false]);

        $this->assertCount(1, $this->listed($type));
        $this->assertSame(1, $this->total($type));
    }

    #[DataProvider('accountsByPath')]
    public function test_the_bookings_missions_and_subscriptions_of_a_deleted_account_still_open_without_its_name(string $type, string $path): void
    {
        $this->paidAndFinishedDeals();
        $booking = Booking::query()->firstOrFail();
        $mission = Mission::query()->firstOrFail();
        $name = $type === 'face' ? 'Dossou' : 'Nala';

        $this->deleteThrough($path, $type)->assertOk();

        foreach ([
            "/api/v1/admin/bookings/{$booking->uuid}",
            '/api/v1/admin/bookings',
            "/api/v1/admin/missions/{$mission->uuid}",
            '/api/v1/admin/missions',
            '/api/v1/admin/face-subscriptions',
            "/api/v1/admin/faces/{$this->face->uuid}/subscriptions",
            $type === 'face' ? "/api/v1/admin/faces/{$this->face->uuid}" : "/api/v1/admin/producers/{$this->producer->uuid}",
        ] as $url) {
            $this->assertStringNotContainsString($name, $this->dump($this->admin()->getJson($url)->assertOk()->json()), $url);
        }
        $this->assertSame($booking->uuid, $this->admin()->getJson("/api/v1/admin/bookings/{$booking->uuid}")->json('data.id'));
    }

    // ---------------------------------------------------------------- Outils

    public function test_a_mission_knows_its_producer_is_deleted_even_without_a_user(): void
    {
        $producer = Producer::factory()->create();
        $mission = Mission::factory()->create(['producer_id' => $producer->id]);
        $this->assertFalse($mission->load('producer.user')->producerAccountDeleted());

        $producer->forceFill(['anonymized_at' => now()])->save();

        $this->assertTrue($mission->fresh()->producerAccountDeleted());
        $this->assertTrue($mission->fresh()->load('producer.user')->producerAccountDeleted());
    }

    private function admin(): static
    {
        return $this->withToken($this->adminToken);
    }

    private function userOf(string $type): User
    {
        return $type === 'face' ? $this->faceUser : $this->producerUser;
    }

    private function profileOf(User $user): Face|Producer
    {
        $profile = $user->userable_type::query()->findOrFail($user->userable_id);
        $this->assertTrue($profile instanceof Face || $profile instanceof Producer);

        return $profile;
    }

    private function deleteByAdmin(string $type, User|Face|Producer|null $account = null): TestResponse
    {
        $account ??= $this->userOf($type);
        $profile = $account instanceof User ? $this->profileOf($account) : $account;

        return $this->admin()->deleteJson('/api/v1/admin/'.($type === 'face' ? 'faces' : 'producers')."/{$profile->uuid}");
    }

    private function deleteBySelf(User $user): TestResponse
    {
        return $this->actingAs($user)->deleteJson('/api/v1/user/account', ['password' => 'password']);
    }

    private function deleteThrough(string $path, string $type): TestResponse
    {
        return $path === 'admin' ? $this->deleteByAdmin($type) : $this->deleteBySelf($this->userOf($type));
    }

    /** Un booking, une mission classique, trois deals UGC et un abonnement, payés et terminés. */
    private function paidAndFinishedDeals(): void
    {
        $this->finishedBooking();

        $mission = Mission::factory()->completed()->create(['producer_id' => $this->producer->id]);
        $candidature = Candidature::factory()->create([
            'face_id' => $this->face->id, 'mission_id' => $mission->id, 'status' => CandidatureStatus::Completed,
        ]);
        $payment = MissionPayment::create([
            'mission_id' => $mission->id,
            'producer_id' => $this->producer->id,
            'nombre_faces_retenues' => 1,
            'budget_par_face' => 100000,
            'montant_sous_total' => 100000,
            'commission_producteur' => 10000,
            'montant_total_producteur' => 110000,
            'commission_faces_total' => 10000,
            'montant_total_faces' => 90000,
            'status' => MissionPaymentStatus::Paid,
            'paid_at' => now(),
        ]);
        MissionPaymentCandidature::create([
            'mission_payment_id' => $payment->id,
            'candidature_id' => $candidature->id,
            'face_id' => $this->face->id,
            'montant_face_recoit' => 90000,
            'escrow_status' => EscrowStatus::Released,
            'locked_at' => now(),
            'released_at' => now(),
        ]);

        foreach (['product_booking', 'product_mission', 'paid_mission'] as $form) {
            $this->finish($this->makeReceivedDeal($form));
        }

        FaceSubscription::factory()->create(['face_id' => $this->face->id, 'paid_amount' => 50000, 'paid_at' => now()]);
    }

    private function finishedBooking(): Booking
    {
        $booking = Booking::factory()->create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
            'status' => BookingStatus::Completed,
        ]);
        EscrowTransaction::factory()->released()->create(['booking_id' => $booking->id]);

        return $booking;
    }

    private function finish(Booking|Candidature $deal): Booking|Candidature
    {
        if ($deal instanceof Booking) {
            $deal->update(['status' => BookingStatus::Completed]);

            return $deal;
        }

        $deal->update(['status' => CandidatureStatus::Completed]);
        $deal->mission->update(['status' => MissionStatus::Completed]);
        $deal->paymentEntry()->update(['escrow_status' => EscrowStatus::Released, 'released_at' => now()]);

        return $deal;
    }

    private function paymentEvent(Booking $booking): FinancialEvent
    {
        return FinancialEvent::create([
            'type' => FinancialEventType::PaymentConfirmed,
            'booking_id' => $booking->id,
            'amount' => $booking->montant_total_producteur,
            'idempotency_key' => "paiement-{$booking->id}",
            'status' => 'confirmed',
        ]);
    }

    /** @return array<string, int> */
    private function financePage(): array
    {
        $this->mock(FedapayService::class)->shouldReceive('getBalanceSummary')->andReturn([
            'available' => false, 'total_amount' => null, 'refreshed_at' => now()->toIso8601String(), 'error' => null,
        ]);
        $finance = $this->admin()->getJson('/api/v1/admin/finance/overview')->assertOk()->json('data');

        return [
            'from_bookings' => $finance['platform']['from_bookings'],
            'from_missions' => $finance['platform']['from_missions'],
            'volume_bookings' => $finance['volume']['bookings'],
            'volume_missions' => $finance['volume']['missions'],
            'subscriptions' => $this->admin()->getJson('/api/v1/admin/face-subscriptions/stats')->assertOk()->json('data.revenue.total'),
        ];
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function moneyRows(): array
    {
        $columns = [
            'wallet_transactions' => ['id', 'user_id', 'type', 'amount', 'status'],
            'withdrawal_requests' => ['id', 'user_id', 'amount', 'status'],
            'bookings' => ['id', 'face_id', 'producer_id', 'status', 'montant_total_producteur', 'montant_face_recoit'],
            'escrow_transactions' => ['id', 'booking_id', 'amount', 'status'],
            'mission_payments' => ['id', 'producer_id', 'montant_total_producteur', 'montant_total_faces', 'status'],
            'mission_payment_candidatures' => ['id', 'face_id', 'montant_face_recoit', 'escrow_status'],
            'face_subscriptions' => ['id', 'face_id', 'paid_amount', 'status'],
            'financial_events' => ['id', 'booking_id', 'amount', 'status'],
        ];

        $rows = [];
        foreach ($columns as $table => $names) {
            $rows[$table] = DB::table($table)->orderBy('id')->get($names)->map(fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    /** Le même compte, rempli de données personnelles ; $suffix rend uniques l'adresse et les identifiants. */
    private function accountWithPersonalData(string $type, string $suffix = ''): User
    {
        $photo = array_fill_keys(
            ['profile_photo', 'profile_photo_thumbnail', 'profile_photo_medium', 'profile_photo_grid', 'profile_photo_large'],
            "{$suffix}zinsou.jpg",
        );
        $profile = $type === 'face'
            ? Face::factory()->create([
                'nom' => 'Zinsou', 'prenom' => 'Mahougnon', 'username' => "zinsou.compte{$suffix}", 'bio' => 'Bio de Zinsou',
                'sexe' => 'femme', 'date_naissance' => '1996-04-12', 'nationalite' => 'Béninoise', 'pays' => 'Bénin', 'ville' => 'Porto-Novo',
                'whatsapp_number' => '+22997445566', 'taille' => 171, 'poids' => 60, 'taille_tshirt' => 'M', 'taille_veste' => 'L',
                'taille_pantalon' => 40, 'pointure' => 39, 'langues' => ['Fon'], 'categories' => ['acteur'], 'niches' => ['mode'],
                'tarif_horaire' => 5000, 'tarif_journalier' => 30000, 'is_exclusive' => true,
                'presentation_video' => "{$suffix}zinsou.mp4", 'presentation_video_light' => "{$suffix}zinsou.mp4-light",
                'presentation_video_thumbnail' => "{$suffix}zinsou.jpg", 'is_available' => true, ...$photo,
            ])
            : Producer::factory()->agency()->create([
                'agency_name' => 'Agence Zinsou', 'first_name' => 'Mahougnon', 'last_name' => 'Zinsou', 'bio' => 'Bio de Zinsou',
                'whatsapp_number' => '+22997445566', 'agency_logo' => "{$suffix}zinsou.jpg",
                'agency_logo_thumbnail' => "{$suffix}zinsou.jpg", ...$photo,
            ]);
        $user = User::factory()->create([
            'email' => "zinsou.compte{$suffix}@example.com", 'pending_email' => "zinsou{$suffix}@example.org", 'consent_ip' => '203.0.113.9',
            'userable_type' => $profile::class, 'userable_id' => $profile->id, 'balance' => 0,
        ]);
        $user->forceFill(['google_id' => "google-zinsou{$suffix}", 'google_linked_at' => now(), 'remember_token' => 'souvenir',
            'whatsapp_opt_in_at' => now(), 'whatsapp_opt_in_number' => self::NUMBER])->save();
        $this->whatsappMessage($user);
        $this->signatureCode($user, null);
        $user->createToken('auth-token');
        $user->updatePushSubscription("https://fcm.googleapis.com/fcm/send/{$user->id}", 'k', 'a');
        $this->webSession("session{$suffix}", $user->id);

        $disk = Storage::disk('public');
        $files = $type === 'face'
            ? ['avatars/faces/%szinsou.jpg', 'avatars/faces/albums/%szinsou.jpg', 'videos/faces/presentation/%szinsou.mp4', 'videos/faces/presentation/%szinsou.mp4-light', 'videos/faces/acting/%szinsou.mp4']
            : ['avatars/producers/%szinsou.jpg', 'logos/agencies/%szinsou.jpg'];
        foreach ($files as $file) {
            $disk->put(sprintf($file, $suffix), 'fichier');
        }

        if ($profile instanceof Face) {
            Experience::factory()->create(['face_id' => $profile->id, 'titre' => 'Rôle de Zinsou']);
            FacePhoto::factory()->create(['face_id' => $profile->id, 'filename' => "{$suffix}zinsou.jpg"]);
            FaceVideo::factory()->acting()->create(['face_id' => $profile->id, 'filename' => "{$suffix}zinsou.mp4"]);
        }

        [$face, $producer] = $type === 'face' ? [$user, $this->producerUser] : [$this->faceUser, $user];
        $booking = Booking::factory()->create(['face_id' => $face->id, 'producer_id' => $producer->id, 'status' => BookingStatus::Completed]);
        $mission = Mission::factory()->completed()->create(['producer_id' => $producer->userable_id]);
        $candidature = Candidature::factory()->create([
            'face_id' => $face->userable_id, 'mission_id' => $mission->id, 'status' => CandidatureStatus::Completed,
            'message_motivation' => 'Motivation de Zinsou',
        ]);
        $words = ['content' => 'Texte de Zinsou', 'location_lat' => 6.4969, 'location_lng' => 2.6283, 'location_accuracy_m' => 12];
        BookingMessage::factory()->create(['booking_id' => $booking->id, 'sender_id' => $user->id, ...$words]);
        Message::factory()->create([
            'conversation_id' => Conversation::factory()->create(['candidature_id' => $candidature->id])->id,
            'sender_id' => $user->id, 'sender_type' => User::class, ...$words,
        ]);
        $booking->ugcDisputes()->create([
            'type' => UgcDisputeType::ReceptionContested, 'opened_by_user_id' => $user->id, 'message' => 'Litige de Zinsou',
            'status' => UgcDisputeStatus::Withdrawn, 'opened_at' => now(), 'withdrawn_at' => now(),
        ]);
        WithdrawalRequest::factory()->approved()->create(['user_id' => $user->id, 'amount' => 40000, 'phone_number' => '97445566']);
        WalletTransaction::factory()->debit()->create([
            'user_id' => $user->id, 'amount' => 40000, 'status' => 'completed', 'description' => 'Retrait vers mtn — 97445566',
        ]);

        return $user;
    }

    /**
     * Toutes les colonnes des lignes qui portent des données de la personne. Les identifiants, propres
     * à chaque compte, deviennent des repères.
     *
     * @return array<string, mixed>
     */
    private function personalData(User $user): array
    {
        $isFace = $user->userable_type === Face::class;
        $profile = $this->profileOf($user);
        $rows = fn (string $table, string $column, int $id, array $names): array => DB::table($table)
            ->where($column, $id)->orderBy('id')->get($names)->map(fn (object $row): array => (array) $row)->all();

        $account = $user->fresh()->getAttributes();
        $account['password'] = Hash::check('password', (string) $account['password']) ? 'ancien' : 'remplacé';
        $account['remember_token'] = $account['remember_token'] === 'souvenir' ? 'ancien' : 'remplacé';
        $fields = $profile->getAttributes();
        unset($account['id'], $account['userable_id'], $fields['id'], $fields['uuid']);

        $data = [
            'account' => $account,
            'profile' => $fields,
            'booking_messages' => $rows('booking_messages', 'sender_id', $user->id, ['content', 'location_lat', 'location_lng', 'location_accuracy_m']),
            'messages' => $rows('messages', 'sender_id', $user->id, ['content', 'location_lat', 'location_lng', 'location_accuracy_m']),
            'disputes' => $rows('ugc_disputes', 'opened_by_user_id', $user->id, ['message', 'status']),
            'withdrawals' => $rows('withdrawal_requests', 'user_id', $user->id, ['phone_number', 'phone_country', 'amount']),
            'wallet' => $rows('wallet_transactions', 'user_id', $user->id, ['description', 'amount']),
            'whatsapp' => $rows('whatsapp_messages', 'user_id', $user->id, ['to', 'wamid', 'error_message', 'status']),
            'codes' => $rows('signature_challenges', 'user_id', $user->id, ['email', 'guardian_name']),
            'experiences' => $isFace ? $rows('experiences', 'face_id', $profile->id, ['titre']) : [],
            'photos' => $isFace ? $rows('face_photos', 'face_id', $profile->id, ['filename']) : [],
            'videos' => $isFace ? $rows('face_videos', 'face_id', $profile->id, ['filename']) : [],
            'motivations' => $isFace ? $rows('candidatures', 'face_id', $profile->id, ['message_motivation', 'status']) : [],
            'tokens' => $user->tokens()->count(),
            'push' => $user->pushSubscriptions()->count(),
            'sessions' => DB::table('sessions')->where('user_id', $user->id)->count(),
        ];

        array_walk_recursive($data, function (mixed &$value) use ($user, $profile): void {
            if (is_string($value)) {
                $value = preg_replace("/^deleted_{$user->id}(_\w{6})?(?=@|$)/", 'deleted_compte', $value);
                $value = preg_replace("/^deleted-{$profile->id}$/", 'deleted-profil', (string) $value);
            }
        });

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function shape(array $data): array
    {
        return array_map(fn (mixed $value): mixed => is_array($value) ? array_keys($value) : $value, $data);
    }

    /** @param  array<array-key, mixed>|null  $data */
    private function dump(?array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function whatsappMessage(User $recipient): void
    {
        WhatsappMessage::create([
            'user_id' => $recipient->id, 'template' => 'weact_unread_message', 'to' => self::NUMBER, 'status' => WhatsappMessage::FAILED,
            'wamid' => 'wamid.'.base64_encode(self::NUMBER.$recipient->id), 'error_code' => '131026', 'error_message' => 'Undeliverable to '.self::NUMBER,
        ]);
    }

    private function signatureCode(User $user, ?CarbonInterface $usedAt): SignatureChallenge
    {
        return SignatureChallenge::create([
            'user_id' => $user->id, 'purpose' => 'booking_request', 'email' => 'zinsou.parent@example.com', 'code_hash' => 'empreinte',
            'expires_at' => now()->addMinutes(10), 'attempts' => 0, 'consumed_at' => $usedAt, 'guardian_name' => 'Parent de Zinsou',
        ]);
    }

    private function webSession(string $id, int $userId): void
    {
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $userId, 'ip_address' => '203.0.113.9', 'user_agent' => 'Firefox',
            'payload' => base64_encode(serialize(['_token' => 'jeton'])), 'last_activity' => now()->getTimestamp(),
        ]);
    }

    /** Booking fermé pendant son paiement (Producteur) ou demande UGC pas encore payée (Face). */
    private function openPayment(string $type): void
    {
        Booking::factory()->create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
            'status' => $type === 'face' ? BookingStatus::Pending : BookingStatus::Expired,
            'type_contenu' => 'UGC',
            'fedapay_transaction_id' => self::TRANSACTION,
        ]);
    }

    private function fedapayReports(string $status, CarbonInterface $openedAt): void
    {
        $transaction = new Transaction;
        $transaction->status = $status;
        $transaction->created_at = $openedAt->toIso8601String();

        $this->mock(FedapayService::class)->shouldReceive('retrieveTransaction')->andReturn($transaction);
    }

    /** Une seule fois, à l'ouverture de la première transaction de la requête : celle de l'effacement. */
    private function whenTheErasureStarts(\Closure $arrival): void
    {
        $done = false;
        Event::listen(TransactionBeginning::class, function () use (&$done, $arrival): void {
            if (! $done) {
                $done = true;
                $arrival();
            }
        });
    }

    private function arrive(string $arrival, string $type, Booking|Candidature|null $deal): void
    {
        $mission = fn (MissionStatus $status): Mission => Mission::factory()->create([
            'producer_id' => $this->producer->id, 'status' => $status,
        ]);

        match ($arrival) {
            'credit' => User::query()->whereKey($this->userOf($type)->id)->increment('balance', 5000),
            'escrow' => EscrowTransaction::factory()->create([
                'booking_id' => Booking::factory()->create([
                    'face_id' => $this->faceUser->id, 'producer_id' => $this->producerUser->id, 'status' => BookingStatus::Paid,
                ])->id,
                'status' => EscrowStatus::Locked->value,
            ]),
            'dispute' => $this->makeDispute($deal ?? $this->fail('Deal attendu')),
            'candidature' => Candidature::factory()->create([
                'face_id' => $this->face->id, 'mission_id' => $mission(MissionStatus::Closed)->id, 'status' => CandidatureStatus::Accepted,
            ]),
            'mission' => $mission(MissionStatus::Published),
            default => $this->fail($arrival),
        };
    }

    /** @return list<string> */
    private function listed(string $type, ?string $search = null): array
    {
        $response = $this->admin()->getJson('/api/v1/admin/'.($type === 'face' ? 'faces' : 'producers').($search === null ? '' : '?search='.urlencode($search)))->assertOk();
        $ids = array_column($response->json('data'), 'id');
        $this->assertSame(count($ids), $response->json('meta.total'));

        return $ids;
    }

    private function total(string $type): int
    {
        return $this->admin()->getJson('/api/v1/admin/dashboard/stats')->assertOk()->json($type === 'face' ? 'data.users.faces' : 'data.users.producers');
    }

    /** @return array{0: int, 1: int} */
    private function registrations(string $type): array
    {
        $trends = $this->admin()->getJson('/api/v1/admin/dashboard/trends')->assertOk()->json('data.registrations');
        $prefix = $type === 'face' ? 'faces' : 'producers';

        return [$trends["{$prefix}_7d"], $trends["{$prefix}_30d"]];
    }
}
