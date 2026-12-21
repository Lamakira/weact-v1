<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\MissionStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Mail\UgcDisputeMail;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Supprimer un compte pendant un litige UGC. Par l'admin : refusée tant que le litige est ouvert,
 * il le tranche d'abord. Par l'utilisateur : acceptée, le litige reste à trancher. Dans les deux
 * cas, les photos du deal restent.
 */
class UgcDisputeAccountDeletionTest extends TestCase
{
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    private const BLOCKED = "Un litige UGC est ouvert sur un deal de ce compte\u{00A0}: tranchez-le avant de supprimer le profil.";

    private const RECEPTION_FILE = 'products/reception.webp';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: UgcDisputeType}>
     */
    public static function adminDeletionsByDeal(): array
    {
        return self::deletionsByDeal(['admin_face', 'admin_producer']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: UgcDisputeType}>
     */
    public static function selfDeletionsByDeal(): array
    {
        return self::deletionsByDeal(['self_face', 'self_producer']);
    }

    /**
     * @param  list<string>  $paths
     * @return array<string, array{0: string, 1: string, 2: UgcDisputeType}>
     */
    private static function deletionsByDeal(array $paths): array
    {
        $cases = [];
        foreach ($paths as $path) {
            foreach (['product_booking', 'product_mission'] as $form) {
                foreach (UgcDisputeType::cases() as $type) {
                    $cases["{$path}, {$form}, {$type->value}"] = [$path, $form, $type];
                }
            }
        }

        return $cases;
    }

    // --- Suppression par l'admin ---

    /**
     * Le litige vient d'une partie ou de l'autre : les deux comptes sont retenus.
     */
    #[DataProvider('adminDeletionsByDeal')]
    public function test_an_admin_cannot_delete_an_account_with_an_open_dispute(string $path, string $form, UgcDisputeType $type): void
    {
        $deal = $this->finishedDealWithReceptionPhoto($form);
        $dispute = $this->makeDispute($deal, $type);

        $this->deleteThrough($path)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'ACCOUNT_DELETION_BLOCKED')
            ->assertJsonPath('error.message', self::BLOCKED);

        $this->assertModelExists($this->faceUser);
        $this->assertModelExists($this->producerUser);
        $this->assertModelExists($deal->shipment);
        $this->assertNotNull($dispute->fresh()->message);
        Storage::disk('local')->assertExists(self::RECEPTION_FILE);
    }

    #[DataProvider('adminDeletionsByDeal')]
    public function test_a_closed_dispute_no_longer_holds_the_account(string $path, string $form, UgcDisputeType $type): void
    {
        $this->makeDispute($this->finishedDealWithReceptionPhoto($form), $type, [
            'status' => UgcDisputeStatus::Withdrawn,
            'withdrawn_at' => now(),
        ]);

        $this->deleteThrough($path)->assertOk();
    }

    #[DataProvider('adminDeletions')]
    public function test_an_open_dispute_between_two_other_people_does_not_hold_the_account(string $path): void
    {
        $this->makeDispute($this->finishedDealWithReceptionPhoto('product_booking'));
        $this->makeDispute($this->finishedDealWithReceptionPhoto('product_mission'));
        $this->setUpDisputeParties();

        $this->deleteThrough($path)->assertOk();
    }

    // --- Suppression par l'utilisateur : le compte est anonymisé, le deal et ses photos restent ---

    #[DataProvider('selfDeletionsByDeal')]
    public function test_a_user_deletes_their_account_during_a_dispute_and_the_proofs_stay(string $path, string $form, UgcDisputeType $type): void
    {
        $deal = $this->finishedDealWithReceptionPhoto($form);
        $dispute = $this->makeDispute($deal, $type);

        $this->deleteThrough($path)->assertOk();

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertDatabaseCount('product_photos', 1);
        Storage::disk('local')->assertExists(self::RECEPTION_FILE);
        $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')
            ->assertOk()
            ->assertJsonPath('data.0.id', $dispute->uuid)
            ->assertJsonCount(1, 'data.0.reception_photos')
            ->assertJsonCount(2, 'data.0.options');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: UgcDisputeType, 3: string}>
     */
    public static function decisionsAfterSelfDeletion(): array
    {
        $cases = [];
        foreach (self::selfDeletionsByDeal() as $name => $case) {
            foreach (['favor_face', 'favor_producer'] as $outcome) {
                $cases["{$name}, {$outcome}"] = [...$case, $outcome];
            }
        }

        return $cases;
    }

    /**
     * Le deal court encore, sauf le booking d'un Producteur : sa commission retient le compte
     * jusqu'à la fin du booking. Le booking d'une Face partie que la décision laisse continuer est clos.
     */
    #[DataProvider('decisionsAfterSelfDeletion')]
    public function test_the_admin_still_decides_and_only_the_remaining_party_is_told(string $path, string $form, UgcDisputeType $type, string $outcome): void
    {
        Mail::fake();
        Log::spy();
        $deal = $type === UgcDisputeType::ReceptionContested ? $this->makeReceivedDeal($form) : $this->makeShippedDeal($form);
        if ($path === 'self_producer') {
            $deal instanceof Booking
                ? $deal->update(['status' => BookingStatus::Completed])
                : $deal->mission->update(['status' => MissionStatus::Closed]);
        }
        $dispute = $this->makeDispute($deal, $type);
        [$deleted, $remaining] = $path === 'self_face'
            ? [$this->faceUser, $this->producerUser]
            : [$this->producerUser, $this->faceUser];

        $this->deleteThrough($path)->assertOk();
        $option = $this->option($outcome, $dispute);
        $this->resolve($dispute, expectedRefund: $option['refund_amount'], outcome: $outcome)
            ->assertOk()
            ->assertJsonPath('data.outcome', $outcome);
        // Booking de la Face partie, décision qui laisse le deal continuer : il est clos par la décision,
        // la commission de 3 000 F CFA rendue au Producteur (#312, correctif de revue point 6).
        $closedByDecision = $path === 'self_face' && $deal instanceof Booking
            && $outcome === ($type->closesInFavorOfFace() ? 'favor_producer' : 'favor_face');
        $this->assertSame($closedByDecision, $option['face_gone'] ?? false);

        $this->assertSame(UgcDisputeStatus::Resolved, $dispute->fresh()->status);
        $this->assertSame(0, Notification::query()->where('user_id', $deleted->id)->count());
        $this->assertSame(
            ['ugc_dispute_resolved'],
            Notification::query()->where('user_id', $remaining->id)->pluck('type')->all(),
        );
        Mail::assertQueuedCount(1);
        Mail::assertQueued(UgcDisputeMail::class, fn (UgcDisputeMail $mail) => $mail->hasTo($remaining->email));
        if ($closedByDecision) {
            // Un seul avis et un seul e-mail annoncent le montant rendu : ceux du litige.
            $this->assertSame(3000, (int) $remaining->fresh()->balance);
            $this->assertStringContainsString("3\u{202F}000\u{00A0}F\u{00A0}CFA ont été crédités", Notification::query()->where('user_id', $remaining->id)->sole()->data['message']);
        }
        // Les listeners avalent leurs erreurs : un échec ne se verrait que là.
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
        $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes/history')
            ->assertOk()
            ->assertJsonPath('data.0.id', $dispute->uuid);
    }

    // --- Suppression annulée ---

    /**
     * Une erreur au milieu de la suppression l'annule en entier, fichiers compris.
     */
    #[DataProvider('adminDeletions')]
    public function test_a_rolled_back_admin_deletion_loses_no_file(string $path): void
    {
        $booking = $this->finishedDealWithReceptionPhoto('product_booking');
        $this->finishedDealWithReceptionPhoto('product_mission', 'products/mission.webp');
        Storage::disk('public')->put('avatars/faces/photo.jpg', 'photo');
        Storage::disk('public')->put('avatars/producers/photo.jpg', 'photo');
        $this->face->update(['profile_photo' => 'photo.jpg']);
        $this->producer->update(['profile_photo' => 'photo.jpg']);
        User::updated(fn () => throw new \RuntimeException('Panne pendant la suppression'));

        $this->deleteThrough($path)->assertStatus(500);

        $this->assertFalse(User::isDeletedProfile(Face::class, $this->face->id));
        $this->assertFalse(User::isDeletedProfile(Producer::class, $this->producer->id));
        $this->assertSame(['Dossou', 'Nala Cosmétiques'], [$this->face->fresh()->nom, $this->producer->fresh()->agency_name]);
        Storage::disk('public')->assertExists(['avatars/faces/photo.jpg', 'avatars/producers/photo.jpg']);
        $this->assertModelExists($booking->shipment);
        $this->assertDatabaseCount('product_photos', 2);
        Storage::disk('local')->assertExists([self::RECEPTION_FILE, 'products/mission.webp']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function adminDeletions(): array
    {
        return ['Face' => ['admin_face'], 'Producteur' => ['admin_producer']];
    }

    private function deleteThrough(string $path): TestResponse
    {
        if (str_starts_with($path, 'self_')) {
            return $this->actingAs($path === 'self_face' ? $this->faceUser : $this->producerUser)
                ->deleteJson('/api/v1/user/account', ['password' => 'password']);
        }

        $token = Admin::factory()->create()->createToken('admin-token', ['2fa'])->plainTextToken;

        return $this->withToken($token)->deleteJson($path === 'admin_face'
            ? "/api/v1/admin/faces/{$this->face->uuid}"
            : "/api/v1/admin/producers/{$this->producer->uuid}");
    }

    /**
     * Deal produit seul terminé : aucune garde d'argent ni d'activité ne bloque la suppression.
     */
    private function finishedDealWithReceptionPhoto(string $form, string $file = self::RECEPTION_FILE): Booking|Candidature
    {
        $deal = $this->makeReceivedDeal($form);
        if ($deal instanceof Booking) {
            $deal->update(['status' => BookingStatus::Completed]);
        } else {
            $deal->update(['status' => CandidatureStatus::Completed]);
            $deal->mission->update(['status' => MissionStatus::Completed]);
        }

        Storage::disk('local')->put($file, 'photo');
        $deal->shipment->productPhotos()->create([
            'kind' => 'reception',
            'position' => 1,
            'disk' => 'local',
            'filename' => basename($file),
        ]);

        return $deal;
    }
}
