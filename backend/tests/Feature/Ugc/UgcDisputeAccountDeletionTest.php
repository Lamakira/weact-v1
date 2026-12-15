<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\FinancialEventType;
use App\Enums\MissionStatus;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\FinancialEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Supprimer un compte emporte les preuves du deal : refusé tant qu'un litige UGC y est ouvert,
 * et sans perte de fichier si la suppression échoue.
 */
class UgcDisputeAccountDeletionTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const BLOCKED = "Un litige UGC est en cours\u{00A0}: le compte ne peut pas être supprimé avant sa fin.";

    private const RECEPTION_FILE = 'products/reception.webp';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        $this->setUpDisputeParties();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: UgcDisputeType}>
     */
    public static function deletions(): array
    {
        $cases = [];
        foreach (['admin_face', 'admin_producer', 'self_face', 'self_producer'] as $path) {
            foreach (['product_booking', 'product_mission'] as $form) {
                foreach (UgcDisputeType::cases() as $type) {
                    $cases["{$path}, {$form}, {$type->value}"] = [$path, $form, $type];
                }
            }
        }

        return $cases;
    }

    /**
     * Le litige vient d'une partie ou de l'autre : les deux comptes sont retenus.
     */
    #[DataProvider('deletions')]
    public function test_an_account_with_an_open_dispute_is_kept_with_its_proofs(string $path, string $form, UgcDisputeType $type): void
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

    #[DataProvider('deletions')]
    public function test_a_closed_dispute_no_longer_holds_the_account(string $path, string $form, UgcDisputeType $type): void
    {
        $this->makeDispute($this->finishedDealWithReceptionPhoto($form), $type, [
            'status' => UgcDisputeStatus::Withdrawn,
            'withdrawn_at' => now(),
        ]);

        $this->deleteThrough($path)->assertOk();
    }

    public function test_an_open_dispute_between_two_other_people_does_not_hold_the_account(): void
    {
        $this->makeDispute($this->finishedDealWithReceptionPhoto('product_booking'));
        $this->makeDispute($this->finishedDealWithReceptionPhoto('product_mission'));
        $this->setUpDisputeParties();

        $this->deleteThrough('self_face')->assertOk();
        $this->deleteThrough('self_producer')->assertOk();
    }

    /**
     * Un événement financier interdit d'effacer son booking (restrictOnDelete) : la suppression
     * est annulée en entier, fichiers compris.
     */
    #[DataProvider('adminDeletions')]
    public function test_a_rolled_back_admin_deletion_loses_no_file(string $path): void
    {
        $booking = $this->finishedDealWithReceptionPhoto('product_booking');
        $this->finishedDealWithReceptionPhoto('product_mission', 'products/mission.webp');
        FinancialEvent::create([
            'type' => FinancialEventType::PaymentConfirmed,
            'booking_id' => $booking->id,
            'amount' => 3000,
            'idempotency_key' => 'litige-suppression-compte',
            'status' => 'confirmed',
        ]);

        $this->deleteThrough($path)->assertStatus(500);

        $this->assertModelExists($this->faceUser);
        $this->assertModelExists($this->producerUser);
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
