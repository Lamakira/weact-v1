<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Console\Commands\NotifyLegalTermsUpdateCommand;
use App\Models\Admin;
use App\Models\Face;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\User;
use App\Rules\NotAnonymizedEmail;
use App\Services\Account\AccountErasure;
use App\Services\Auth\GoogleAccountLinker;
use App\Services\Auth\GoogleOAuthService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Le domaine des comptes supprimés n'est jamais celui d'un compte vivant : il est refusé à la saisie, et
 * un compte n'est supprimé que si son adresse est la sienne, id compris.
 */
class ReservedEmailDomainTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        NotificationFacade::fake();
    }

    /** @return array<string, array{0: string}> */
    public static function reservedAddresses(): array
    {
        return [
            'adresse quelconque' => ['awa@anonymized.weact.bj'],
            'forme d\'un compte supprimé' => ['deleted_9@anonymized.weact.bj'],
            'majuscules' => ['Awa@Anonymized.WeAct.bj'],
        ];
    }

    #[DataProvider('reservedAddresses')]
    public function test_the_domain_is_refused_wherever_an_address_is_saved(string $email): void
    {
        $user = $this->account(Face::class);
        $password = ['password' => 'MotDePasse1', 'password_confirmation' => 'MotDePasse1'];

        $this->refused($this->postJson('/api/v1/auth/register/face', [
            'nom' => 'Dossou', 'prenom' => 'Awa', 'email' => $email, 'date_naissance' => '1996-04-12', 'accept_cgu' => true, ...$password,
        ]));
        $this->refused($this->postJson('/api/v1/auth/register/producer', [
            'type' => 'particulier', 'nom_complet' => 'Awa Dossou', 'email' => $email, 'accept_cgu' => true, ...$password,
        ]));
        $this->refused($this->actingAs($user)->postJson('/api/v1/email/change', ['email' => $email, 'password' => 'password']));

        $admin = Admin::factory()->create(['role' => 'superadmin']);
        $this->app['auth']->forgetGuards();
        $this->withToken($admin->createToken('admin-token', ['2fa'])->plainTextToken);
        $this->refused($this->postJson('/api/v1/admin/admins', ['name' => 'Awa', 'email' => $email, ...$password]));
        $this->refused($this->putJson("/api/v1/admin/admins/{$admin->uuid}", ['email' => $email]));

        $this->assertSame(1, User::query()->count());
        $this->assertNull($user->fresh()->pending_email);
    }

    public function test_the_google_path_refuses_the_domain_before_and_after_the_ticket(): void
    {
        config(['services.google.enabled' => true]);
        $email = 'awa@anonymized.weact.bj';
        $identity = ['sub' => 'google-1', 'email' => $email, 'email_verified' => true, 'given_name' => 'Awa', 'family_name' => 'D', 'name' => 'Awa D'];

        $this->assertSame('EMAIL_NOT_ALLOWED', app(GoogleAccountLinker::class)->resolve($identity, 'face')['code'] ?? null);

        $ticket = app(GoogleOAuthService::class)->issuePendingToken([
            'google_id' => 'google-1', 'email' => $email, 'intent' => 'face', 'prenom' => 'Awa', 'nom' => 'D',
        ]);
        $this->postJson('/api/v1/auth/google/complete-registration', [
            'pending_token' => $ticket, 'role' => 'face', 'nom' => 'D', 'prenom' => 'Awa', 'date_naissance' => '1995-06-15', 'accept_cgu' => true,
        ])->assertUnprocessable()->assertJsonPath('error.code', 'EMAIL_NOT_ALLOWED');

        $this->assertSame(0, User::query()->count());
    }

    /** Compte inscrit avant le refus : il reste visible et modifiable par l'admin, et reçoit ses messages. */
    #[DataProvider('profiles')]
    public function test_a_living_account_with_the_domain_is_not_taken_for_a_deleted_one(string $type): void
    {
        foreach (['awa@anonymized.weact.bj', 'deleted_0@anonymized.weact.bj'] as $email) {
            $user = $this->account($type);
            $user->update(['email' => $email, 'consent_version' => null]);

            $this->assertFalse(User::isDeletedAccount($user->id), $email);
            $this->assertFalse(User::isDeletedProfile($type, (int) $user->userable_id), $email);
            $this->assertSame(1, $type::query()->withoutDeletedAccounts()->whereKey($user->userable_id)->count(), $email);
            $this->assertTrue(Notification::create(['user_id' => $user->id, 'type' => 'test', 'data' => ['message' => 'Bonjour']])->exists, $email);
        }

        $this->artisan(NotifyLegalTermsUpdateCommand::class)->expectsOutputToContain('2 utilisateur(s)');
    }

    /** @return array<string, array{0: class-string<Face>|class-string<Producer>}> */
    public static function profiles(): array
    {
        return ['Face' => [Face::class], 'Producteur' => [Producer::class]];
    }

    public function test_an_address_in_a_queued_mail_is_recognised_by_its_form(): void
    {
        $this->assertTrue(User::isAnonymizedEmail('deleted_42@anonymized.weact.bj'));
        foreach (['awa@anonymized.weact.bj', 'deleted_@anonymized.weact.bj', 'x.deleted_4@anonymized.weact.bj', "deleted_4@anonymized.weact.bj\n"] as $email) {
            $this->assertFalse(User::isAnonymizedEmail($email), $email);
        }
    }

    // ---------------------------------------------------------------- Changement d'adresse pendant la suppression

    public function test_confirming_an_address_never_brings_it_back_on_a_deleted_account(): void
    {
        $user = $this->account(Face::class);
        $user->update(['pending_email' => 'vraie@example.com']);
        // La suppression passe dès qu'une lecture ne tient pas la ligne : avec le verrou, elle attendrait.
        $erased = false;
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$erased, $user): void {
            if (! $erased && str_starts_with($query->sql, 'select * from `users`') && ! str_contains($query->sql, 'for update')) {
                $erased = true;
                $this->erase($user);
            }
        });

        $this->getJson($this->confirmationLink($user, 'vraie@example.com'));

        $this->assertFalse($erased && $user->fresh()->email === 'vraie@example.com');
        $this->assertFalse($erased, 'L\'adresse en attente est lue sans verrou.');
    }

    public function test_a_link_followed_just_after_the_deletion_is_refused(): void
    {
        $user = $this->account(Face::class);
        $user->update(['pending_email' => 'vraie@example.com']);
        $link = $this->confirmationLink($user, 'vraie@example.com');
        $this->erase($user);
        // Écriture perdue d'une demande simultanée.
        User::query()->whereKey($user->id)->update(['pending_email' => 'vraie@example.com']);

        $this->getJson($link)->assertForbidden()->assertJsonPath('error.code', 'INVALID_CONFIRMATION_LINK');

        $this->assertTrue(User::isDeletedAccount($user->id));
    }

    public function test_asking_for_a_new_address_during_the_deletion_stores_nothing(): void
    {
        $user = $this->account(Face::class);
        $done = false;
        Event::listen(TransactionBeginning::class, function () use (&$done, $user): void {
            if (! $done) {
                $done = true;
                $this->erase($user);
            }
        });

        $this->actingAs($user)->postJson('/api/v1/email/change', ['email' => 'vraie@example.com', 'password' => 'password'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'account_deleted');

        $this->assertNull($user->fresh()->pending_email);
        NotificationFacade::assertNothingSent();
    }

    public function test_an_address_of_the_domain_asked_before_the_refusal_is_not_confirmed(): void
    {
        $user = $this->account(Face::class);
        $user->update(['pending_email' => 'awa@anonymized.weact.bj']);

        $this->getJson($this->confirmationLink($user, 'awa@anonymized.weact.bj'))->assertForbidden();

        $this->assertSame('awa@example.com', $user->fresh()->email);
    }

    private function refused(TestResponse $response): void
    {
        $response->assertUnprocessable()->assertJsonPath('error.details.email.0', NotAnonymizedEmail::MESSAGE);
    }

    private function erase(User $user): void
    {
        app(AccountErasure::class)->erase(User::query()->findOrFail($user->id), function (): void {});
    }

    private function confirmationLink(User $user, string $email): string
    {
        return URL::temporarySignedRoute('email-change.confirm', now()->addHour(), ['id' => $user->id, 'hash' => sha1($email)]);
    }

    /** @param  class-string<Face>|class-string<Producer>  $type */
    private function account(string $type): User
    {
        return User::factory()->create([
            'email' => User::query()->where('email', 'awa@example.com')->exists() ? 'autre@example.com' : 'awa@example.com',
            'userable_type' => $type,
            'userable_id' => $type::factory()->create()->id,
        ]);
    }
}
