<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Enums\FaceSubscriptionPlan;
use App\Enums\FaceSubscriptionStatus;
use App\Http\Resources\FaceResource;
use App\Http\Resources\ProducerResource;
use App\Models\Admin;
use App\Models\Face;
use App\Models\FaceSubscription;
use App\Models\Producer;
use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Compte supprimé = définitif pour l'admin (#300) : plus rien ne le réactive, ne le renomme ni ne lui redonne un avantage. */
class DeletedAccountAdminWritesTest extends TestCase
{
    use RefreshDatabase;

    private const REFUSAL = 'Ce compte a été supprimé. Il ne peut plus être modifié.';

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->adminToken = Admin::factory()->create()->createToken('admin-token', ['2fa'])->plainTextToken;
    }

    /** @return array<string, array{0: class-string<Face>|class-string<Producer>}> */
    public static function types(): array
    {
        return ['Face' => [Face::class], 'Producteur' => [Producer::class]];
    }

    /** @return array<string, array{0: class-string<Face>|class-string<Producer>, 1: bool}> */
    public static function typesAndDirections(): array
    {
        return [
            'Face, activer' => [Face::class, false],
            'Face, désactiver' => [Face::class, true],
            'Producteur, activer' => [Producer::class, false],
            'Producteur, désactiver' => [Producer::class, true],
        ];
    }

    // ---------------------------------------------------------------- Activer, désactiver

    /** @param  class-string<Face>|class-string<Producer>  $type */
    #[DataProvider('typesAndDirections')]
    public function test_a_deleted_account_can_be_neither_activated_nor_deactivated(string $type, bool $active): void
    {
        $user = $this->deletedAccount($type);
        // Réactivé avant ce correctif : le désactiver est refusé aussi.
        $user->forceFill(['is_active' => $active])->save();
        $user->createToken('auth-token');

        $this->assertRefusedAndUnchanged($user, fn () => $this->toggle($user));
    }

    /** @param  class-string<Face>|class-string<Producer>  $type */
    #[DataProvider('types')]
    public function test_a_deleted_profile_without_a_user_gives_the_same_refusal(string $type): void
    {
        $profile = $type::factory()->create();
        $this->admin()->deleteJson($this->url($profile))->assertOk();

        $this->assertRefused($this->admin()->patchJson($this->url($profile).'/toggle-active'));
    }

    /** @param  class-string<Face>|class-string<Producer>  $type */
    #[DataProvider('types')]
    public function test_a_deletion_just_before_the_lock_wins_over_the_activation(string $type): void
    {
        $user = $this->account($type, ['is_active' => false]);
        $this->deletedWhenTheWriteStarts($user);

        $this->assertRefused($this->toggle($user));

        $this->assertFalse($user->fresh()->is_active);
    }

    /** @param  class-string<Face>|class-string<Producer>  $type */
    #[DataProvider('types')]
    public function test_a_live_account_is_still_activated_and_deactivated(string $type): void
    {
        $user = $this->account($type);
        $user->createToken('auth-token');

        $this->toggle($user)->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertSame(0, $user->tokens()->count());

        $this->toggle($user)->assertOk()->assertJsonPath('data.is_active', true);
    }

    // ---------------------------------------------------------------- Modifier la fiche

    /** @return array<string, array{0: class-string<Face>|class-string<Producer>, 1: array<string, mixed>}> */
    public static function edits(): array
    {
        return [
            'Face, nom' => [Face::class, ['nom' => 'Revenue', 'prenom' => 'Awa']],
            'Face, exclusivité' => [Face::class, ['is_exclusive' => true]],
            'Producteur, nom' => [Producer::class, ['first_name' => 'Revenu']],
        ];
    }

    /**
     * @param  class-string<Face>|class-string<Producer>  $type
     * @param  array<string, mixed>  $edit
     */
    #[DataProvider('edits')]
    public function test_the_profile_of_a_deleted_account_can_no_longer_be_edited(string $type, array $edit): void
    {
        $user = $this->deletedAccount($type);
        $this->eliteFor($user);

        $this->assertRefusedAndUnchanged($user, fn () => $this->edit($user, $edit));
    }

    /**
     * @param  class-string<Face>|class-string<Producer>  $type
     * @param  array<string, mixed>  $edit
     */
    #[DataProvider('edits')]
    public function test_a_deletion_just_before_the_lock_wins_over_the_edit(string $type, array $edit): void
    {
        $user = $this->account($type);
        $this->eliteFor($user);
        $before = $this->profileOf($user)->getAttributes();
        $this->deletedWhenTheWriteStarts($user);

        $this->assertRefused($this->edit($user, $edit));

        $this->assertSame($before, $this->profileOf($user)->getAttributes());
    }

    // ---------------------------------------------------------------- Abonnement

    /** @return array<string, array{0: string}> */
    public static function subscriptionWrites(): array
    {
        return ['activer' => ['activate'], 'étendre' => ['extend'], 'corriger les dates' => ['correct'], 'changer de palier' => ['change-tier']];
    }

    #[DataProvider('subscriptionWrites')]
    public function test_the_subscription_of_a_deleted_face_can_no_longer_be_given_or_changed(string $write): void
    {
        $user = $this->deletedAccount(Face::class);
        $subscription = $write === 'activate' ? null : $this->eliteFor($user);

        $this->assertRefusedAndUnchanged($user, fn () => $this->writeSubscription($write, $user, $subscription));
    }

    #[DataProvider('subscriptionWrites')]
    public function test_a_deletion_just_before_the_lock_wins_over_the_subscription(string $write): void
    {
        $user = $this->account(Face::class);
        $subscription = $write === 'activate' ? null : $this->eliteFor($user);
        $this->deletedWhenTheWriteStarts($user);

        $this->assertRefused($this->writeSubscription($write, $user, $subscription));

        $this->assertDatabaseCount('face_subscription_audits', 0);
    }

    /** Annuler retire seulement : l'admin doit pouvoir fermer à la main ce que la suppression aurait laissé ouvert. */
    public function test_the_subscription_of_a_deleted_face_can_still_be_cancelled(): void
    {
        $user = $this->deletedAccount(Face::class);
        $subscription = $this->eliteFor($user);

        $this->writeSubscription('cancel', $user, $subscription)->assertOk();

        $this->assertSame(FaceSubscriptionStatus::Cancelled, $subscription?->fresh()?->status);
    }

    // ---------------------------------------------------------------- Ce que le serveur dit de la suppression

    /** @param  class-string<Face>|class-string<Producer>  $type */
    #[DataProvider('types')]
    public function test_only_the_admin_sees_when_the_account_was_deleted(string $type): void
    {
        $live = $this->account($type);
        $deleted = $this->deletedAccount($type);

        $this->admin()->getJson($this->url($this->profileOf($live)))->assertOk()
            ->assertJsonPath('data.anonymized_at', null)
            ->assertJsonStructure(['data' => ['anonymized_at']]);
        $this->admin()->getJson($this->url($this->profileOf($deleted)))->assertOk()
            ->assertJsonPath('data.anonymized_at', now()->toIso8601String());

        $resource = $type === Face::class ? FaceResource::class : ProducerResource::class;
        $profile = $this->profileOf($deleted);
        $other = $this->account($type === Face::class ? Producer::class : Face::class);
        foreach (['visiteur' => null, 'propriétaire' => $deleted, 'autre compte' => $other] as $who => $viewer) {
            $request = Request::create('/');
            $request->setUserResolver(fn () => $viewer);
            $this->assertArrayNotHasKey('anonymized_at', (new $resource($profile))->toArray($request), $who);
        }
    }

    // ---------------------------------------------------------------- Outils

    private function admin(): static
    {
        return $this->withToken($this->adminToken);
    }

    /**
     * @param  class-string<Face>|class-string<Producer>  $type
     * @param  array<string, mixed>  $attributes
     */
    private function account(string $type, array $attributes = []): User
    {
        $profile = $type::factory()->create();

        return User::factory()->create(['userable_type' => $type, 'userable_id' => $profile->id, 'is_active' => true, 'balance' => 0, ...$attributes]);
    }

    /** @param  class-string<Face>|class-string<Producer>  $type */
    private function deletedAccount(string $type): User
    {
        $user = $this->account($type);
        $this->admin()->deleteJson($this->url($this->profileOf($user)))->assertOk();

        return $user->fresh();
    }

    private function profileOf(User $user): Face|Producer
    {
        $profile = $user->userable_type::query()->findOrFail($user->userable_id);
        $this->assertTrue($profile instanceof Face || $profile instanceof Producer);

        return $profile;
    }

    private function url(Face|Producer $profile): string
    {
        return '/api/v1/admin/'.($profile instanceof Face ? 'faces' : 'producers')."/{$profile->uuid}";
    }

    private function toggle(User $user): TestResponse
    {
        return $this->admin()->patchJson($this->url($this->profileOf($user)).'/toggle-active');
    }

    /** @param  array<string, mixed>  $edit */
    private function edit(User $user, array $edit): TestResponse
    {
        return $this->admin()->putJson($this->url($this->profileOf($user)), $edit);
    }

    /** Abonnement Élite en cours : l'exclusivité n'est alors refusée que par la suppression. */
    private function eliteFor(User $user): ?FaceSubscription
    {
        return $user->userable_type === Face::class
            ? FaceSubscription::factory()->active()->create(['face_id' => $user->userable_id, 'plan' => FaceSubscriptionPlan::Elite])
            : null;
    }

    private function writeSubscription(string $write, User $user, ?FaceSubscription $subscription): TestResponse
    {
        $url = $subscription === null
            ? $this->url($this->profileOf($user)).'/subscriptions/activate'
            : "/api/v1/admin/face-subscriptions/{$subscription->uuid}/{$write}";

        return $this->admin()->postJson($url, ['notes' => 'Geste commercial demandé par le support', ...match ($write) {
            'activate' => ['plan' => 'pro'],
            'extend' => ['additional_days' => 30],
            'correct' => ['expires_at' => now()->addYears(2)->toDateString()],
            'change-tier' => ['new_plan' => 'pro'],
            default => [],
        }]);
    }

    /** La suppression arrive après tous les contrôles faits hors transaction, juste avant le verrou. */
    private function deletedWhenTheWriteStarts(User $user): void
    {
        $done = false;
        Event::listen(TransactionBeginning::class, function () use (&$done, $user): void {
            if (! $done) {
                $done = true;
                DB::table('users')->where('id', $user->id)->update(['email' => "deleted_{$user->id}".User::ANONYMIZED_EMAIL_DOMAIN]);
            }
        });
    }

    private function assertRefused(TestResponse $response): void
    {
        $response->assertUnprocessable()
            ->assertJsonPath('error.code', 'account_deleted')
            ->assertJsonPath('error.message', self::REFUSAL);
    }

    /** @param  \Closure(): TestResponse  $write */
    private function assertRefusedAndUnchanged(User $user, \Closure $write): void
    {
        $state = fn (): array => [
            $user->fresh()->getAttributes(),
            $this->profileOf($user)->getAttributes(),
            $user->tokens()->count(),
            DB::table('face_subscriptions')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            DB::table('face_subscription_audits')->count(),
        ];
        $before = $state();
        $this->travel(1)->hours();

        $this->assertRefused($write());

        $this->assertSame($before, $state());
    }
}
