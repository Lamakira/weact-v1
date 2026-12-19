<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Enums\CandidatureStatus;
use App\Enums\PrestationLocation;
use App\Models\Admin;
use App\Models\Candidature;
use App\Models\FacePhoto;
use App\Models\FaceVideo;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\User;
use App\Services\Account\AccountErasure;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/** Une suppression interrompue, ou dont un fichier résiste, se termine plus tard et ne se perd jamais. */
class AccountDeletionResumeTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const FILES = [
        'face' => [
            'avatars/faces/portrait.jpg', 'avatars/faces/albums/album.jpg', 'videos/faces/presentation/presentation.mp4',
            'videos/faces/presentation/legere.mp4', 'videos/faces/acting/acting.mp4', 'videos/faces/acting/thumbnails/acting.jpg',
        ],
        'producer' => ['avatars/producers/portrait.jpg', 'logos/agencies/logo.png', 'logos/agencies/thumbnails/logo.jpg'],
    ];

    /** @var list<string> Fichiers que le disque refuse d'effacer */
    private array $refused = [];

    protected function setUp(): void
    {
        parent::setUp();

        $fake = Storage::fake('public');
        $refused = fn (string $path): bool => in_array($path, $this->refused, true);
        // Le disque « public » est réglé sur throw = false : un refus est un retour `false`, sans exception.
        Storage::set('public', new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig(), $refused) extends FilesystemAdapter
        {
            public function __construct($driver, $adapter, $config, private readonly \Closure $refused)
            {
                parent::__construct($driver, $adapter, $config);
            }

            public function delete($paths)
            {
                return ($this->refused)($paths) ? false : parent::delete($paths);
            }
        });
        $this->setUpDisputeParties();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function files(): array
    {
        $cases = [];
        foreach (self::FILES as $type => $files) {
            foreach ($files as $file) {
                $cases["{$type}, {$file}"] = [$type, $file];
            }
        }

        return $cases;
    }

    #[DataProvider('files')]
    public function test_a_file_the_disk_refuses_is_told_to_the_admin_and_erased_by_the_next_attempt(string $type, string $file): void
    {
        $this->withFiles($type);
        $this->refused = [$file];

        $this->deleteByAdmin($type)->assertOk()
            ->assertJsonPath('message', 'Compte supprimé')
            ->assertJsonPath('warning', AccountErasure::FILES_LEFT_WARNING);

        $this->assertSame([$file], Storage::disk('public')->allFiles());

        $this->refused = [];
        $this->deleteByAdmin($type)->assertOk()->assertJsonPath('warning', null);

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_the_person_is_told_too(): void
    {
        $this->withFiles('face');
        $this->refused = ['avatars/faces/portrait.jpg'];

        $response = $this->actingAs($this->faceUser)->deleteJson('/api/v1/user/account', ['password' => 'password'])->assertOk();

        $this->assertStringContainsString('certains fichiers', (string) $response->json('warning'));
    }

    /** @return array<string, array{0: string}> */
    public static function accounts(): array
    {
        return ['Face' => ['face'], 'Producteur' => ['producer']];
    }

    /** Le serveur s'arrête juste après le commit : ni fichiers, ni candidatures, ni notifications traités. */
    #[DataProvider('accounts')]
    public function test_the_nightly_command_finishes_a_deletion_stopped_after_the_commit(string $type): void
    {
        $this->withFiles($type);
        $this->stopAfterTheCommit($type);
        $candidature = $type === 'face' ? Candidature::factory()->create([
            'face_id' => $this->face->id,
            'mission_id' => Mission::factory()->create(['producer_id' => $this->producer->id])->id,
            'status' => CandidatureStatus::Pending,
        ]) : null;
        $this->leftoverNotification($type);
        $before = $this->account($type);
        $this->assertCount(count(self::FILES[$type]), Storage::disk('public')->allFiles());

        $this->artisan('accounts:finish-deletions')->assertSuccessful();

        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame(0, Notification::query()->where('user_id', $this->userOf($type)->id)->count());
        $this->assertNotSame(CandidatureStatus::Pending, $candidature?->fresh()?->status);
        $this->assertSame($before['users'], $this->account($type)['users']);
    }

    public function test_running_it_again_changes_nothing_and_tells_nobody_twice(): void
    {
        $this->withFiles('face');
        Candidature::factory()->create([
            'face_id' => $this->face->id,
            'mission_id' => Mission::factory()->create(['producer_id' => $this->producer->id])->id,
            'status' => CandidatureStatus::Pending,
        ]);
        $this->stopAfterTheCommit('face');
        $this->artisan('accounts:finish-deletions')->assertSuccessful();
        $state = [$this->account('face'), DB::table('notifications')->get()->toArray(), DB::table('candidatures')->get()->toArray()];
        $this->travel(1)->days();

        $this->artisan('accounts:finish-deletions')->assertSuccessful();

        $this->assertEquals($state, [$this->account('face'), DB::table('notifications')->get()->toArray(), DB::table('candidatures')->get()->toArray()]);
        $this->assertSame(1, Notification::query()->where('user_id', $this->producerUser->id)->count());
    }

    public function test_a_photo_stored_while_the_account_was_being_deleted_is_erased_the_next_night(): void
    {
        $this->deleteByAdmin('face')->assertOk();
        FacePhoto::factory()->create(['face_id' => $this->face->id, 'filename' => 'album.jpg']);
        Storage::disk('public')->put('avatars/faces/albums/album.jpg', 'photo');

        $this->artisan('accounts:finish-deletions')->assertSuccessful();

        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame(0, FacePhoto::query()->count());
    }

    #[DataProvider('accounts')]
    public function test_living_accounts_keep_everything(string $type): void
    {
        $this->withFiles($type);
        $this->leftoverNotification($type);
        $this->userOf($type)->update(['is_active' => false]);
        $before = $this->account($type);

        $this->artisan('accounts:finish-deletions')->expectsOutputToContain('0 compte(s)')->assertSuccessful();

        $this->assertCount(count(self::FILES[$type]), Storage::disk('public')->allFiles());
        $this->assertEquals($before, $this->account($type));
        $this->assertSame(1, Notification::query()->count());
    }

    public function test_a_file_that_still_resists_alerts_the_admin_and_does_not_stop_the_others(): void
    {
        $this->withFiles('face');
        $this->withFiles('producer');
        $this->stopAfterTheCommit('face');
        $this->stopAfterTheCommit('producer');
        $this->refused = ['avatars/faces/portrait.jpg'];
        Log::spy();

        $this->artisan('accounts:finish-deletions')->assertFailed();

        $this->assertSame(['avatars/faces/portrait.jpg'], Storage::disk('public')->allFiles());
        Log::shouldHaveReceived('critical')->once();
    }

    #[DataProvider('accounts')]
    public function test_the_notifications_of_the_deleted_account_go_and_those_of_others_stay(string $type): void
    {
        $this->leftoverNotification('face');
        $this->leftoverNotification('producer');

        $this->deleteByAdmin($type)->assertOk();

        $this->assertSame([$this->userOf($type === 'face' ? 'producer' : 'face')->id], Notification::query()->pluck('user_id')->all());
    }

    /** Le colis garde son suivi ; celui d'une autre Face et celui d'un compte vivant ne changent pas. */
    #[DataProvider('ugcDealForms')]
    public function test_the_name_of_a_deleted_face_leaves_its_parcels(string $form): void
    {
        $parcel = $this->makeReceivedDeal($form)->shipment;
        $parcel->update(['destinataire_nom' => 'Aïcha Bello', 'destinataire_ville' => 'Cotonou', 'destinataire_pays' => 'BJ']);

        $this->artisan('accounts:finish-deletions')->assertSuccessful();
        $this->assertSame('Aïcha Bello', $parcel->fresh()->destinataire_nom);

        app(AccountErasure::class)->erase($this->face, function (): void {});

        $parcel->refresh();
        $this->assertSame(['Utilisateur supprimé', null, null], [$parcel->destinataire_nom, $parcel->destinataire_ville, $parcel->destinataire_pays]);
        $this->assertNotEmpty($parcel->numero_suivi);
    }

    /**
     * Prestation à domicile : l'adresse est la ville et le quartier de la Face. Une adresse sur place est
     * celle du Producteur : elle reste.
     */
    public function test_the_home_address_of_a_deleted_face_leaves_her_prestations(): void
    {
        $home = $this->makePrestationDeal('prestation_only');
        $home->update(['prestation_location' => PrestationLocation::AtFaceHome, 'prestation_address' => 'Cotonou, Akpakpa']);
        $onSite = $this->makePrestationDeal('prestation_only');

        $this->artisan('accounts:finish-deletions')->assertSuccessful();
        $this->assertSame('Cotonou, Akpakpa', $home->fresh()->prestation_address);

        app(AccountErasure::class)->erase($this->face, function (): void {});

        $this->assertNull($home->fresh()->prestation_address);
        $this->assertSame('Rue 12.104, Haie Vive, Cotonou', $onSite->fresh()->prestation_address);
        $this->actingAs($this->producerUser)->getJson('/api/v1/bookings/'.$home->uuid)
            ->assertOk()
            ->assertJsonPath('data.prestation_address', null);
    }

    public function test_a_home_address_left_by_a_stopped_deletion_goes_the_next_night(): void
    {
        $home = $this->makePrestationDeal('prestation_only');
        $home->update(['prestation_location' => PrestationLocation::AtFaceHome, 'prestation_address' => 'Cotonou, Akpakpa']);
        $this->stopAfterTheCommit('face');
        // L'arrêt est simulé après un effacement complet : l'adresse revient comme avant l'étape.
        $home->update(['prestation_address' => 'Cotonou, Akpakpa']);

        $this->artisan('accounts:finish-deletions')->assertSuccessful();

        $this->assertNull($home->fresh()->prestation_address);
    }

    public function test_the_command_runs_every_night_without_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'accounts:finish-deletions'));

        $this->assertNotNull($event);
        $this->assertSame('30 4 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping && $event->onOneServer);
    }

    // ---------------------------------------------------------------- Outils

    private function withFiles(string $type): void
    {
        foreach (self::FILES[$type] as $file) {
            Storage::disk('public')->put($file, 'contenu');
        }

        if ($type === 'producer') {
            $this->producer->update(['profile_photo' => 'portrait.jpg', 'agency_logo' => 'logo.png', 'agency_logo_thumbnail' => 'logo.jpg']);

            return;
        }

        $this->face->update([
            'profile_photo' => 'portrait.jpg', 'presentation_video' => 'presentation.mp4', 'presentation_video_light' => 'legere.mp4',
        ]);
        FacePhoto::factory()->create(['face_id' => $this->face->id, 'filename' => 'album.jpg']);
        FaceVideo::factory()->acting()->create(['face_id' => $this->face->id, 'filename' => 'acting.mp4', 'thumbnail' => 'acting.jpg']);
    }

    /** Supprime sans la suite : les fichiers et lignes sont remis comme au moment du commit. */
    private function stopAfterTheCommit(string $type): void
    {
        $profile = $type === 'face' ? $this->face : $this->producer;
        $files = array_intersect_key($profile->fresh()->getAttributes(), array_flip([
            'profile_photo', 'presentation_video', 'presentation_video_light', 'agency_logo', 'agency_logo_thumbnail',
        ]));
        $rows = fn (): array => array_map(fn (string $table): array => DB::table($table)->get()->map(fn (object $row): array => (array) $row)->all(),
            ['face_photos' => 'face_photos', 'face_videos' => 'face_videos', 'candidatures' => 'candidatures']);
        $contents = [];
        foreach (Storage::disk('public')->allFiles() as $file) {
            $contents[$file] = 'contenu';
        }
        $before = $rows();

        app(AccountErasure::class)->erase($profile, function (): void {});

        DB::table($profile->getTable())->where('id', $profile->id)->update($files);
        foreach ($before as $table => $content) {
            DB::table($table)->delete();
            DB::table($table)->insert($content);
        }
        Notification::query()->delete();
        foreach ($contents as $file => $content) {
            Storage::disk('public')->put($file, $content);
        }
    }

    private function leftoverNotification(string $type): void
    {
        DB::table('notifications')->insert([
            'uuid' => fake()->uuid(), 'user_id' => $this->userOf($type)->id, 'type' => 'booking_accepted',
            'data' => json_encode(['message' => 'Koffi Agbo a accepté votre booking']), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, array<string, mixed>> */
    private function account(string $type): array
    {
        $user = $this->userOf($type);

        return [
            'users' => (array) DB::table('users')->find($user->id),
            'profile' => (array) DB::table($type === 'face' ? 'faces' : 'producers')->find($user->userable_id),
        ];
    }

    private function userOf(string $type): User
    {
        return $type === 'face' ? $this->faceUser : $this->producerUser;
    }

    private function deleteByAdmin(string $type): \Illuminate\Testing\TestResponse
    {
        $profile = $type === 'face' ? $this->face : $this->producer;

        return $this->withToken(Admin::factory()->create()->createToken('admin-token', ['2fa'])->plainTextToken)
            ->deleteJson('/api/v1/admin/'.($type === 'face' ? 'faces' : 'producers')."/{$profile->uuid}");
    }
}
