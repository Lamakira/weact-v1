<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Face;
use App\Models\SignatureChallenge;
use App\Models\User;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Reprise des comptes supprimés avant #300 : exclusivité rendue, numéros WhatsApp et codes jamais utilisés effacés. */
class EraseLeftoversOfDeletedAccountsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const NUMBER = '2290197445566';

    public function test_only_deleted_accounts_are_cleaned_and_the_migration_can_run_again(): void
    {
        $this->freezeSecond();
        $deleted = $this->account(null, ['anonymized_at' => now()->subMonth()]);
        $active = $this->account('active@example.com');
        $deactivated = $this->account('inactive@example.com', [], ['is_active' => false]);
        // Compte vivant inscrit avec une adresse du domaine réservé.
        $lookalike = $this->account('deleted_0@anonymized.weact.bj');
        // Compte retiré de la base par l'ancienne suppression de l'admin : sa ligne de journal n'a plus de compte.
        $orphan = $this->whatsappMessage(null);
        $kept = fn (): array => [$this->rows($active), $this->rows($deactivated), $this->rows($lookalike)];
        $before = $kept();
        $deletedBefore = $this->rows($deleted);

        $this->runMigration();

        [$account, $face, $messages] = $this->rows($deleted);
        $erasedMessage = ['to' => '[supprimé]', 'wamid' => null, 'error_message' => null];
        // updated_at compris : il a daté la suppression.
        $this->assertSame([...$deletedBefore[0], 'whatsapp_opt_in_at' => null, 'whatsapp_opt_in_number' => null], $account);
        $this->assertSame([...$deletedBefore[1], 'is_exclusive' => 0], $face);
        $this->assertSame([[...$deletedBefore[2][0], ...$erasedMessage]], $messages);
        $this->assertSame([now()->toDateTimeString()], DB::table('signature_challenges')->where('user_id', $deleted->id)->pluck('consumed_at')->all());
        $this->assertSame($erasedMessage, $orphan->fresh()?->only(array_keys($erasedMessage)));
        $this->assertSame($before, $kept());

        $late = $this->account(null, ['anonymized_at' => now()]);
        $first = $this->rows($deleted);
        $this->runMigration();

        $this->assertFalse($late->userable()->first()?->is_exclusive);
        $this->assertNull($late->fresh()?->whatsapp_opt_in_number);
        $this->assertSame($first, $this->rows($deleted));
        $this->assertSame($before, $kept());
        $this->assertStringNotContainsString(self::NUMBER, (string) json_encode(
            DB::table('whatsapp_messages')->whereNotIn('user_id', [$active->id, $deactivated->id, $lookalike->id])->orWhereNull('user_id')->get(),
        ));
    }

    private function runMigration(): void
    {
        (require database_path('migrations/2026_12_17_100001_erase_leftovers_of_deleted_accounts.php'))->up();
    }

    /**
     * @param  string|null  $email  Null : l'adresse d'un compte supprimé
     * @param  array<string, mixed>  $face
     * @param  array<string, mixed>  $account
     */
    private function account(?string $email, array $face = [], array $account = []): User
    {
        $profile = Face::factory()->create(['is_exclusive' => true]);
        $profile->forceFill($face)->save();
        $user = User::factory()->create(['email' => $email ?? 'avant@example.com', 'userable_type' => Face::class, 'userable_id' => $profile->id, ...$account]);
        $user->forceFill([
            'email' => $email ?? User::anonymizedEmailFor($user->id), 'whatsapp_opt_in_at' => now(), 'whatsapp_opt_in_number' => self::NUMBER,
        ])->save();
        DB::table('users')->where('id', $user->id)->update(['updated_at' => now()->subMonth()]);
        $this->whatsappMessage($user);
        foreach ([null, now()] as $usedAt) {
            SignatureChallenge::create([
                'user_id' => $user->id, 'purpose' => 'booking_request', 'email' => $user->email, 'code_hash' => 'empreinte',
                'expires_at' => now(), 'attempts' => 0, 'consumed_at' => $usedAt,
            ]);
        }

        return $user;
    }

    private function whatsappMessage(?User $recipient): WhatsappMessage
    {
        return WhatsappMessage::create([
            'user_id' => $recipient?->id, 'template' => 'weact_unread_message', 'to' => self::NUMBER, 'status' => WhatsappMessage::FAILED,
            'wamid' => 'wamid.'.base64_encode(self::NUMBER.($recipient->id ?? 0)), 'error_message' => 'Undeliverable to '.self::NUMBER,
        ]);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: list<array<string, mixed>>, 3: int} */
    private function rows(User $user): array
    {
        return [
            (array) DB::table('users')->find($user->id),
            (array) DB::table('faces')->find($user->userable_id),
            DB::table('whatsapp_messages')->where('user_id', $user->id)->get()->map(fn (object $row): array => (array) $row)->all(),
            DB::table('signature_challenges')->where('user_id', $user->id)->count(),
        ];
    }
}
