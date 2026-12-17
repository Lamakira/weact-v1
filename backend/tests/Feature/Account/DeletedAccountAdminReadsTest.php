<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Enums\UgcSuspensionAppealStatus;
use App\Enums\UgcSuspensionReason;
use App\Events\FaceUgcReactivated;
use App\Models\Admin;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Notification;
use App\Models\UgcSuspension;
use App\Models\User;
use App\Services\Account\AccountErasure;
use App\Services\Ugc\UgcSuspensionService;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Ce que l'admin ne voit plus d'un compte supprimé, et la suspension qu'il ne peut plus modifier. */
class DeletedAccountAdminReadsTest extends TestCase
{
    use RefreshDatabase;

    private User $gone;

    private User $living;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->gone, $this->living] = [$this->account(), $this->account()];
    }

    public function test_the_latest_registrations_skip_deleted_accounts(): void
    {
        $before = $this->registrations();
        $this->erase();

        $this->assertSame(2, $before);
        $this->assertSame(1, $this->registrations());
    }

    public function test_the_active_subscription_of_a_deleted_face_leaves_the_counters_and_stays_in_revenue(): void
    {
        foreach ([$this->gone, $this->living] as $user) {
            FaceSubscription::factory()->pro()->active()->create([
                'face_id' => $user->userable_id, 'expires_at' => now()->addDays(10), 'paid_at' => now(), 'paid_amount' => 5000,
            ]);
        }
        $before = $this->stats();
        $this->erase();
        $after = $this->stats();

        $this->assertSame(2, $before['active_by_plan']['pro']);
        $this->assertSame(1, $after['active_by_plan']['pro']);
        $this->assertSame(1, $after['expiring_within_30_days']);
        $this->assertSame($before['revenue'], $after['revenue']);
    }

    public function test_the_appeal_of_a_deleted_face_leaves_the_list(): void
    {
        $this->suspension($this->gone);
        $kept = $this->suspension($this->living);
        $this->erase();

        $this->admin()->getJson('/api/v1/admin/ugc/suspensions')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.uuid', $kept->uuid);
    }

    /** @return array<string, array{0: string}> */
    public static function decisions(): array
    {
        return ['réactiver' => ['reactivate'], 'rejeter l\'appel' => ['reject-appeal']];
    }

    #[DataProvider('decisions')]
    public function test_the_suspension_of_a_deleted_face_cannot_be_decided(string $decision): void
    {
        $suspension = $this->suspension($this->gone);
        $this->erase();

        $this->decide($suspension, $decision)->assertUnprocessable()->assertJsonPath('error.code', 'account_deleted');

        $this->assertUndecided($suspension);
    }

    #[DataProvider('decisions')]
    public function test_a_deletion_arriving_during_the_decision_wins(string $decision): void
    {
        $suspension = $this->suspension($this->gone);
        $done = false;
        Event::listen(TransactionBeginning::class, function () use (&$done): void {
            if (! $done) {
                $done = true;
                $this->erase();
            }
        });

        $this->decide($suspension, $decision)->assertUnprocessable();

        $this->assertUndecided($suspension);
    }

    public function test_a_living_face_is_told_once_and_only_after_the_whole_write(): void
    {
        $suspension = $this->suspension($this->living);

        $this->decide($suspension, 'reactivate')->assertOk();

        $this->assertSame(1, Notification::query()->where('user_id', $this->living->id)->where('type', 'ugc_account_reactivated')->count());
    }

    public function test_a_cancelled_write_tells_nobody(): void
    {
        Event::fake([FaceUgcReactivated::class]);
        $suspension = $this->suspension($this->living);

        try {
            DB::transaction(function () use ($suspension): void {
                app(UgcSuspensionService::class)->reactivate($suspension);
                throw new \RuntimeException('essai annulé');
            });
        } catch (\RuntimeException) {
        }

        Event::assertNotDispatched(FaceUgcReactivated::class);
        $this->assertNull($suspension->fresh()->reactivated_at);
    }

    private function decide(UgcSuspension $suspension, string $decision): \Illuminate\Testing\TestResponse
    {
        return $this->admin()->postJson("/api/v1/admin/ugc/suspensions/{$suspension->uuid}/{$decision}");
    }

    private function assertUndecided(UgcSuspension $suspension): void
    {
        $fresh = $suspension->fresh();
        $this->assertNull($fresh->reactivated_at);
        $this->assertSame(UgcSuspensionAppealStatus::Pending, $fresh->appeal_status);
    }

    private function registrations(): int
    {
        $items = $this->admin()->getJson('/api/v1/admin/dashboard/recent-activity')->assertOk()->json('data');

        return collect($items)->where('type', 'user')->count();
    }

    /** @return array<string, mixed> */
    private function stats(): array
    {
        return $this->admin()->getJson('/api/v1/admin/face-subscriptions/stats')->assertOk()->json('data');
    }

    private function suspension(User $user): UgcSuspension
    {
        return UgcSuspension::create([
            'face_id' => $user->userable_id, 'reason' => UgcSuspensionReason::UnboxingDeadlineMissed,
            'appeal_status' => UgcSuspensionAppealStatus::Pending, 'suspended_at' => now(),
        ]);
    }

    private function account(): User
    {
        return User::factory()->create(['userable_type' => Face::class, 'userable_id' => Face::factory()->create()->id]);
    }

    private function erase(): void
    {
        app(AccountErasure::class)->erase($this->gone->fresh(), function (): void {});
    }

    private function admin(): static
    {
        return $this->withToken(Admin::factory()->create(['role' => 'superadmin'])->createToken('admin-token', ['2fa'])->plainTextToken);
    }
}
