<?php

declare(strict_types=1);

namespace Tests\Feature\Whatsapp;

use App\Jobs\SendWhatsappMessage;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Account\AccountErasure;
use App\Services\Whatsapp\WhatsappService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/** Compte supprimé (#300) : aucun message ne part après, et son numéro ne revient pas dans le journal. */
class WhatsappDeletedAccountTest extends WhatsappTestCase
{
    private const NUMBER = '2290197451233';

    public function test_a_queued_message_is_not_sent_once_the_account_is_deleted(): void
    {
        $this->fakeMetaAccepts();
        $user = $this->makeFace();
        $job = new SendWhatsappMessage($user->id, 'weact_unread_message', ['Awa'], null, null);

        $this->erase($user);
        $job->handle(app(WhatsappService::class));

        Http::assertNothingSent();
        $this->assertDatabaseCount('whatsapp_messages', 0);
    }

    /** Compte lu juste avant la suppression, envoi juste après. */
    public function test_an_account_read_before_its_deletion_receives_nothing(): void
    {
        $this->fakeMetaAccepts();
        $user = $this->makeFace();
        $read = User::with('userable')->findOrFail($user->id);

        $this->erase($user);
        $result = app(WhatsappService::class)->deliver($read, 'weact_unread_message', ['Awa'], null, null);

        $this->assertSame(WhatsappService::REJECTED, $result);
        Http::assertNothingSent();
        $this->assertDatabaseCount('whatsapp_messages', 0);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function answers(): array
    {
        return [
            'accepté' => ['accepted', WhatsappMessage::SENT],
            'refusé' => ['rejected', WhatsappMessage::FAILED],
            'réseau' => ['network', WhatsappMessage::FAILED],
        ];
    }

    /** L'identifiant de Meta (wamid) contient le numéro, et son texte d'erreur peut le citer. */
    #[DataProvider('answers')]
    public function test_a_deletion_while_the_message_is_being_sent_leaves_no_number(string $answer, string $status): void
    {
        $user = $this->makeFace();
        Http::fake(function () use ($user, $answer) {
            $this->erase(User::query()->findOrFail($user->id));

            return match ($answer) {
                'accepted' => Http::response(['messages' => [['id' => 'wamid.'.base64_encode(self::NUMBER)]]]),
                'rejected' => Http::response(['error' => ['code' => 131026, 'message' => 'Undeliverable to '.self::NUMBER]], 400),
                default => throw new ConnectionException('Timeout for '.self::NUMBER),
            };
        });

        app(WhatsappService::class)->deliver($user, 'weact_unread_message', ['Awa'], null, null);

        $log = WhatsappMessage::query()->sole();
        $this->assertSame(['[supprimé]', null, null, $status], [$log->to, $log->wamid, $log->error_message, $log->status]);
    }

    private function erase(User $user): void
    {
        app(AccountErasure::class)->erase($user, fn () => null);
    }
}
