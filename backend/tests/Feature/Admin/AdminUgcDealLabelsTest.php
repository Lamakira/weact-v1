<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\BookingStatus;
use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Enums\PriceReviewStatus;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Mission;
use App\Models\Producer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Fiches admin d'un booking et d'une mission UGC : nature du deal, vérification du prix, accents. */
class AdminUgcDealLabelsTest extends TestCase
{
    use RefreshDatabase;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = Admin::factory()->create();
    }

    public function test_a_prestation_is_not_labelled_as_a_product(): void
    {
        $booking = Booking::factory()->create([
            'type_contenu' => 'UGC',
            'ugc_nature' => 'prestation',
            'type_compensation' => 'product',
            'nom_produit' => 'Soin visage éclat',
        ]);

        $read = fn () => $this->actingAs($this->admin)->getJson("/api/v1/admin/bookings/{$booking->uuid}")->assertOk();
        $read()->assertJsonPath('data.ugc_nature', 'prestation')->assertJsonPath('data.type_compensation_label', 'Prestation seule');

        $booking->update(['type_compensation' => 'hybrid']);
        $read()->assertJsonPath('data.type_compensation_label', 'Prestation + argent');

        $booking->update(['ugc_nature' => 'product', 'type_compensation' => 'product']);
        $read()->assertJsonPath('data.ugc_nature', 'product')->assertJsonPath('data.type_compensation_label', 'Produit seul');
    }

    public function test_the_admin_reads_the_price_review_and_its_reason(): void
    {
        $review = ['price_review_status' => PriceReviewStatus::Refused, 'price_review_note' => 'Prix introuvable.'];
        $booking = Booking::factory()->create(['type_contenu' => 'UGC', 'status' => BookingStatus::Pending]);
        $booking->forceFill($review)->save();
        $mission = Mission::factory()->create(['type_mission' => MissionType::Ugc, 'status' => MissionStatus::PendingPayment]);
        $mission->forceFill($review)->save();

        foreach (["bookings/{$booking->uuid}", "missions/{$mission->uuid}"] as $path) {
            $this->actingAs($this->admin)->getJson("/api/v1/admin/{$path}")->assertOk()
                ->assertJsonPath('data.price_review_status', 'refused')
                ->assertJsonPath('data.price_review_note', 'Prix introuvable.');
        }

        // Le motif reste caché à un autre Producteur.
        $other = User::factory()->create(['userable_type' => Producer::class, 'userable_id' => Producer::factory()->create()->id]);
        $this->actingAs($other);
        $this->assertNull(json_decode((new \App\Http\Resources\MissionResource($mission))->toResponse(request()->setUserResolver(fn () => $other))->getContent(), true)['data']['price_review_note']);
    }

    public function test_every_booking_status_label_has_its_accents(): void
    {
        $labels = array_map(fn (BookingStatus $status): string => $status->label(), BookingStatus::cases());

        $this->assertSame([], array_values(preg_grep('/ee\b|^Expire$/u', $labels)));
        $this->assertSame('Acceptée', BookingStatus::Accepted->label());
        $this->assertSame('Expirée', BookingStatus::Expired->label());
        $this->assertSame('Annulée par la Face', BookingStatus::CancelledByFace->label());
    }
}
