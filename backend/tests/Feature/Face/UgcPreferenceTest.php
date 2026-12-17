<?php

declare(strict_types=1);

namespace Tests\Feature\Face;

use App\Enums\UgcSuspensionAppealStatus;
use App\Enums\UgcSuspensionReason;
use App\Http\Resources\FaceResource;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Producer;
use App\Models\UgcSuspension;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UgcPreferenceTest extends TestCase
{
    use RefreshDatabase;

    private Face $face;

    private User $faceUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->face = Face::factory()->create();
        $this->faceUser = User::factory()->create([
            'userable_type' => Face::class,
            'userable_id' => $this->face->id,
        ]);
    }

    public function test_pro_face_can_read_and_update_preference(): void
    {
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);

        $this->actingAs($this->faceUser)
            ->getJson('/api/v1/face/ugc-preference')
            ->assertOk()
            ->assertExactJson(['data' => ['ugc_paid_only' => false, 'min_amount' => 5000, 'available' => true]]);

        $this->actingAs($this->faceUser)
            ->putJson('/api/v1/face/ugc-preference', ['ugc_paid_only' => true])
            ->assertOk()
            ->assertJsonPath('data.ugc_paid_only', true)
            ->assertJsonPath('data.min_amount', 5000)
            ->assertJsonPath('data.available', true);

        $this->assertTrue($this->face->fresh()->ugc_paid_only);
    }

    public function test_elite_face_can_update_preference_back_and_forth(): void
    {
        FaceSubscription::factory()->elite()->active()->create(['face_id' => $this->face->id]);

        $this->actingAs($this->faceUser)
            ->putJson('/api/v1/face/ugc-preference', ['ugc_paid_only' => true])
            ->assertOk();
        $this->actingAs($this->faceUser)
            ->putJson('/api/v1/face/ugc-preference', ['ugc_paid_only' => false])
            ->assertOk()
            ->assertJsonPath('data.ugc_paid_only', false);

        $this->assertFalse($this->face->fresh()->ugc_paid_only);
    }

    public function test_update_requires_a_boolean(): void
    {
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);

        $this->actingAs($this->faceUser)
            ->putJson('/api/v1/face/ugc-preference', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ugc_paid_only');
    }

    public function test_free_face_gets_403_and_nothing_is_written(): void
    {
        $this->actingAs($this->faceUser)
            ->getJson('/api/v1/face/ugc-preference')
            ->assertOk()
            ->assertJsonPath('data.available', false);

        $this->actingAs($this->faceUser)
            ->putJson('/api/v1/face/ugc-preference', ['ugc_paid_only' => true])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'UGC_PREFERENCE_UNAVAILABLE')
            ->assertJsonPath('error.message', 'Votre palier ne donne pas accès aux UGC.');

        $this->assertFalse($this->face->fresh()->ugc_paid_only);
    }

    public function test_starter_face_gets_403_and_nothing_is_written(): void
    {
        FaceSubscription::factory()->starter()->active()->create(['face_id' => $this->face->id]);

        $this->actingAs($this->faceUser)
            ->putJson('/api/v1/face/ugc-preference', ['ugc_paid_only' => true])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'UGC_PREFERENCE_UNAVAILABLE');

        $this->assertFalse($this->face->fresh()->ugc_paid_only);
    }

    public function test_suspended_pro_face_keeps_control_of_its_preference(): void
    {
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);
        UgcSuspension::create([
            'face_id' => $this->face->id,
            'reason' => UgcSuspensionReason::AvisDeadlineMissed,
            'appeal_status' => UgcSuspensionAppealStatus::None,
            'suspended_at' => now(),
        ]);

        $this->actingAs($this->faceUser)
            ->putJson('/api/v1/face/ugc-preference', ['ugc_paid_only' => true])
            ->assertOk()
            ->assertJsonPath('data.available', true);

        $this->assertTrue($this->face->fresh()->ugc_paid_only);
    }

    public function test_value_is_kept_after_downgrade_but_resource_reports_false(): void
    {
        $subscription = FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);
        $this->face->update(['ugc_paid_only' => true]);

        $this->assertTrue($this->resourceValue($this->face->fresh()));

        $subscription->delete();

        $face = $this->face->fresh();
        $this->assertTrue($face->ugc_paid_only, 'La valeur reste en base');
        $this->assertFalse($this->resourceValue($face));
    }

    public function test_a_suspended_face_shows_no_preference_until_she_is_reactivated(): void
    {
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);
        $this->face->update(['ugc_paid_only' => true]);
        $suspension = $this->suspend($this->face);
        $producerUser = $this->producerUser();

        $profile = $this->actingAs($producerUser)
            ->getJson("/api/v1/producer/candidates/{$this->face->uuid}")
            ->assertOk()
            ->assertJsonPath('data.ugc_paid_only', false);
        $this->assertStringNotContainsStringIgnoringCase('suspen', (string) $profile->getContent());

        $suspension->update(['reactivated_at' => now()]);

        $this->getJson("/api/v1/producer/candidates/{$this->face->uuid}")->assertJsonPath('data.ugc_paid_only', true);
    }

    public function test_lists_read_suspensions_in_one_query(): void
    {
        $producerUser = $this->producerUser();
        foreach (range(1, 4) as $i) {
            $face = Face::factory()->create(['ugc_paid_only' => true]);
            $user = User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);
            FaceSubscription::factory()->pro()->active()->create(['face_id' => $face->id]);
            if ($i === 1) {
                $this->suspend($face);
            }
            Booking::factory()->create(['face_id' => $user->id, 'producer_id' => $producerUser->id]);
        }
        $adminToken = Admin::factory()->create(['role' => 'superadmin'])->createToken('admin-token', ['2fa'])->plainTextToken;
        $producerToken = $producerUser->createToken('auth-token')->plainTextToken;

        foreach ([['/api/v1/admin/faces', $adminToken, 5], ['/api/v1/bookings', $producerToken, 4]] as [$url, $token, $rows]) {
            $this->app['auth']->forgetGuards();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->withToken($token)->getJson($url)->assertOk()->assertJsonCount($rows, 'data');
            $reads = array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'from `ugc_suspensions`'));
            DB::disableQueryLog();

            $this->assertCount(1, $reads, $url);
        }
    }

    public function test_producer_sees_preference_on_candidate_profile_and_guest_does_not(): void
    {
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id]);
        $this->face->update(['ugc_paid_only' => true]);

        $producerUser = $this->producerUser();

        $this->actingAs($producerUser)
            ->getJson("/api/v1/producer/candidates/{$this->face->uuid}")
            ->assertOk()
            ->assertJsonPath('data.ugc_paid_only', true)
            ->assertJsonPath('data.ugc_paid_only_min_amount', 5000);

        $this->app['auth']->forgetGuards();

        $guest = $this->getJson("/api/v1/public/faces/{$this->face->username}")->assertOk();
        $this->assertArrayNotHasKey('ugc_paid_only', $guest->json('data'));
        $this->assertArrayNotHasKey('ugc_paid_only_min_amount', $guest->json('data'));
    }

    private function suspend(Face $face): UgcSuspension
    {
        return UgcSuspension::create([
            'face_id' => $face->id,
            'reason' => UgcSuspensionReason::AvisDeadlineMissed,
            'appeal_status' => UgcSuspensionAppealStatus::None,
            'suspended_at' => now(),
        ]);
    }

    private function producerUser(): User
    {
        return User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => Producer::factory()->create()->id,
        ]);
    }

    private function resourceValue(Face $face): bool
    {
        $array = (new FaceResource($face))->toArray(Request::create('/'));

        return $array['ugc_paid_only'];
    }
}
