<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Enums\FinancialEventType;
use App\Http\Requests\Booking\WithdrawWalletRequest;
use App\Models\Admin;
use App\Models\FinancialEvent;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WithdrawalRequest;
use App\Services\Auth\GoogleOAuthService;
use App\Services\PlatformRevenueService;
use App\Support\Money;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/** Décision du Product Owner (2026-12-17) : la personne peut renoncer à un solde sous le minimum de retrait. */
class SmallBalanceWaiverTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private const MINIMUM = WithdrawWalletRequest::MIN_AMOUNT;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Mail::fake();
        $this->setUpDisputeParties();
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function smallBalances(): array
    {
        return ['Face, 1 F' => ['face', 1], 'Face, 200 F' => ['face', 200], 'Producteur, juste sous le minimum' => ['producer', self::MINIMUM - 1]];
    }

    #[DataProvider('smallBalances')]
    public function test_the_person_can_give_up_a_small_balance(string $type, int $balance): void
    {
        $user = $this->withBalance($type, $balance);

        $this->leave($user, ['waived_balance' => $balance])->assertOk();

        $this->assertTrue(User::isDeletedAccount($user->id));
        $this->assertSame(0, (int) $user->fresh()->balance);
        $movement = WalletTransaction::query()->where('user_id', $user->id)->where('type', 'debit')->sole();
        $this->assertSame([$balance, 'completed', WalletTransaction::WAIVED_DESCRIPTION], [$movement->amount, $movement->status, $movement->description]);
        $event = FinancialEvent::query()->sole();
        $this->assertSame([FinancialEventType::BalanceWaived, $balance, 'completed'], [$event->type, $event->amount, $event->status]);
        $this->assertEquals(['wallet_transaction_id' => $movement->id, 'user_id' => $user->id], $event->metadata);
        $this->artisan('bookings:reconcile-wallet')->assertSuccessful();
    }

    #[DataProvider('smallBalances')]
    public function test_without_the_box_nothing_changes_and_the_amount_comes_back(string $type, int $balance): void
    {
        $user = $this->withBalance($type, $balance);

        $response = $this->leave($user)->assertConflict()
            ->assertJsonPath('error.code', 'BALANCE_WAIVER_REQUIRED')
            ->assertJsonPath('error.details.waivable_balance', ['amount' => $balance, 'minimum' => self::MINIMUM]);

        $this->assertStringContainsString(Money::format($balance), (string) $response->json('error.message'));
        $this->assertNothingChanged($user, $balance);
    }

    public function test_from_the_minimum_on_the_refusal_is_the_same_with_or_without_a_waiver(): void
    {
        $user = $this->withBalance('face', self::MINIMUM);

        foreach ([[], ['waived_balance' => self::MINIMUM]] as $waiver) {
            $response = $this->leave($user, $waiver)->assertConflict()->assertJsonPath('error.code', 'ACCOUNT_DELETION_BLOCKED');
            $this->assertStringContainsString('retirez-les avant de supprimer votre compte', (string) $response->json('error.message'));
        }

        $this->assertNothingChanged($user, self::MINIMUM);
    }

    public function test_another_amount_than_the_balance_is_refused(): void
    {
        $user = $this->withBalance('face', 200);

        $this->leave($user, ['waived_balance' => 150])->assertConflict()
            ->assertJsonPath('error.code', 'BALANCE_WAIVER_REQUIRED')
            ->assertJsonPath('error.details.waivable_balance.amount', 200);

        $this->assertNothingChanged($user, 200);
    }

    public function test_a_waiver_for_an_empty_wallet_is_refused(): void
    {
        $user = $this->withBalance('face', 0);

        $this->leave($user, ['waived_balance' => 200])->assertConflict()->assertJsonPath('error.details.waivable_balance', null);

        $this->assertFalse(User::isDeletedAccount($user->id));
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function arrivals(): array
    {
        return [
            'encore sous le minimum' => [100, 'BALANCE_WAIVER_REQUIRED'],
            'au-dessus du minimum' => [5000, 'ACCOUNT_DELETION_BLOCKED'],
        ];
    }

    /** Un crédit arrive entre le contrôle et le verrou : le solde relu n'est plus celui accepté. */
    #[DataProvider('arrivals')]
    public function test_money_arriving_during_the_deletion_stops_it(int $credit, string $code): void
    {
        $user = $this->withBalance('face', 200);
        $done = false;
        Event::listen(TransactionBeginning::class, function () use (&$done, $user, $credit): void {
            if (! $done) {
                $done = true;
                User::query()->whereKey($user->id)->increment('balance', $credit);
            }
        });

        $this->leave($user, ['waived_balance' => 200])->assertConflict()->assertJsonPath('error.code', $code);

        // Le crédit simulé passe dans la même transaction : il est annulé avec elle.
        $this->assertNothingChanged($user, 200);
    }

    public function test_the_other_reasons_come_first(): void
    {
        $user = $this->withBalance('face', 200);
        WithdrawalRequest::factory()->create(['user_id' => $user->id, 'status' => 'pending']);

        foreach ([[], ['waived_balance' => 200]] as $waiver) {
            $response = $this->leave($user, $waiver)->assertConflict()->assertJsonPath('error.code', 'ACCOUNT_DELETION_BLOCKED');
            $this->assertStringContainsString('demande de retrait', (string) $response->json('error.message'));
            $this->assertStringNotContainsString('cochez', (string) $response->json('error.message'));
        }

        $this->assertNothingChanged($user, 200);
    }

    public function test_a_google_confirmation_is_not_spent_by_the_refusal(): void
    {
        $user = $this->withBalance('face', 200);
        $user->forceFill(['password' => null, 'google_id' => 'google-1'])->save();
        $ticket = app(GoogleOAuthService::class)->issueReauthToken($user->id);

        $this->actingAs($user)->deleteJson('/api/v1/user/account', ['reauth_token' => $ticket])
            ->assertConflict()->assertJsonPath('error.code', 'BALANCE_WAIVER_REQUIRED');

        $this->actingAs($user)->deleteJson('/api/v1/user/account', ['reauth_token' => $ticket, 'waived_balance' => 200])->assertOk();
    }

    public function test_a_wrong_password_keeps_the_balance(): void
    {
        $user = $this->withBalance('face', 200);

        $this->leave($user, ['waived_balance' => 200, 'password' => 'autre'])->assertUnprocessable();

        $this->assertNothingChanged($user, 200);
    }

    #[DataProvider('profiles')]
    public function test_the_admin_cannot_give_it_up_for_the_person(string $type): void
    {
        $user = $this->withBalance($type, 200);
        $profile = $type === 'face' ? $this->face : $this->producer;

        $response = $this->withToken($this->adminToken())
            ->deleteJson('/api/v1/admin/'.($type === 'face' ? 'faces' : 'producers')."/{$profile->uuid}", ['waived_balance' => 200])
            ->assertConflict()->assertJsonPath('error.code', 'ACCOUNT_DELETION_BLOCKED');

        $this->assertStringContainsString('Seule la personne peut y renoncer', (string) $response->json('error.message'));
        $this->assertNothingChanged($user, 200);
    }

    /** @return array<string, array{0: string}> */
    public static function profiles(): array
    {
        return ['Face' => ['face'], 'Producteur' => ['producer']];
    }

    public function test_the_wallet_tells_what_can_be_given_up(): void
    {
        foreach ([0 => null, 200 => ['amount' => 200, 'minimum' => self::MINIMUM], self::MINIMUM => null] as $balance => $expected) {
            $user = $this->withBalance('face', $balance);
            $this->actingAs($user)->getJson('/api/v1/wallet')->assertOk()->assertJsonPath('data.waivable_balance', $expected);
        }
    }

    public function test_the_finances_show_it_apart_from_withdrawals_and_revenue(): void
    {
        WalletTransaction::factory()->debit()->create(['user_id' => $this->producerUser->id, 'amount' => 40000, 'status' => 'completed', 'description' => 'Retrait vers mtn']);
        $revenue = app(PlatformRevenueService::class)->fromBookings() + app(PlatformRevenueService::class)->fromMissions();
        $this->leave($this->withBalance('face', 200), ['waived_balance' => 200])->assertOk();
        $this->app['auth']->forgetGuards();
        $token = $this->adminToken();

        $this->withToken($token)->getJson('/api/v1/admin/finance/overview')->assertOk()
            ->assertJsonPath('data.withdrawals', ['total_amount' => 40000, 'count' => 1])
            ->assertJsonPath('data.waived_balances', ['total_amount' => 200, 'count' => 1])
            ->assertJsonPath('data.platform.amount', $revenue);
        $this->withToken($token)->getJson('/api/v1/admin/finance/recent-withdrawals')->assertOk()->assertJsonCount(1, 'data');
    }

    // ---------------------------------------------------------------- Outils

    private function withBalance(string $type, int $balance): User
    {
        $user = $type === 'face' ? $this->faceUser : $this->producerUser;
        $user->forceFill(['balance' => $balance])->save();
        WalletTransaction::query()->where('user_id', $user->id)->where('type', 'credit')->delete();
        if ($balance > 0) {
            WalletTransaction::query()->create([
                'user_id' => $user->id, 'type' => 'credit', 'amount' => $balance, 'reference' => 'wlt_'.fake()->uuid(), 'description' => 'Crédit', 'status' => 'completed',
            ]);
        }

        return $user->fresh();
    }

    /** @param  array<string, mixed>  $data */
    private function leave(User $user, array $data = []): TestResponse
    {
        return $this->actingAs($user)->deleteJson('/api/v1/user/account', ['password' => 'password', ...$data]);
    }

    private function adminToken(): string
    {
        return Admin::factory()->create(['role' => 'superadmin'])->createToken('admin-token', ['2fa'])->plainTextToken;
    }

    private function assertNothingChanged(User $user, int $balance): void
    {
        $this->assertFalse(User::isDeletedAccount($user->id));
        $this->assertSame($balance, (int) $user->fresh()->balance);
        $this->assertSame(0, WalletTransaction::query()->where('user_id', $user->id)->where('type', 'debit')->count());
        $this->assertSame(0, FinancialEvent::query()->count());
    }
}
