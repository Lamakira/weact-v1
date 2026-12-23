<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\WalletCreditMotif;
use App\Events\NotificationCreated;
use App\Mail\WalletCreditedMail;
use App\Models\Notification;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Le Producteur n'apprend jamais qu'une Face est suspendue (décision du 2026-11-12, #281) : sa
 * notification (reprise telle quelle par le push), son e-mail et la ligne de son portefeuille
 * parlent du retard et de l'argent rendu, pas du compte de la Face.
 */
class UgcSuspensionHiddenFromProducerTest extends TestCase
{
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    private const LATE = 'La vidéo pour « Coffret karité » n\'a pas été livrée dans les délais.';

    private const REFUNDED = ' L\'argent dû a été rendu sur votre portefeuille.';

    private const REPLACE = ' Vous pouvez proposer un remplacement.';

    private const OLD = 'La Face n\'a pas livré « Coffret karité » dans les délais : son compte est suspendu. Vous avez été remboursé(e) le cas échéant ; vous pouvez proposer un remplacement.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDisputeParties();
        Mail::fake();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function suspendedDeals(): array
    {
        return [
            'booking payant' => ['paid_booking', self::LATE.self::REFUNDED.self::REPLACE],
            'mission payante' => ['paid_mission', self::LATE.self::REFUNDED.self::REPLACE],
            'booking produit seul' => ['product_booking', self::LATE.self::REPLACE],
            'mission produit seul' => ['product_mission', self::LATE.self::REPLACE],
        ];
    }

    #[DataProvider('suspendedDeals')]
    public function test_the_producer_reads_about_the_delay_and_the_money_never_about_the_suspension(string $form, string $expected): void
    {
        $this->suspendFace($this->makeReceivedDeal($form));

        $this->assertSame($expected, $this->messageTo($this->producerUser));
        $this->assertHidesSuspension($expected);
        foreach (WalletTransaction::where('user_id', $this->producerUser->id)->pluck('description') as $line) {
            $this->assertHidesSuspension((string) $line);
        }
    }

    #[DataProvider('paidDeals')]
    public function test_the_wallet_line_gives_the_delay_as_the_reason(string $form): void
    {
        $this->suspendFace($this->makeReceivedDeal($form));

        $this->assertContains(
            'Remboursement : vidéo UGC non livrée dans les délais',
            WalletTransaction::where('user_id', $this->producerUser->id)->pluck('description')->all(),
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function paidDeals(): array
    {
        return ['booking' => ['paid_booking'], 'mission' => ['paid_mission']];
    }

    public function test_the_refund_email_hides_the_suspension(): void
    {
        $this->suspendFace($this->makeReceivedDeal('paid_booking'));

        Mail::assertQueued(WalletCreditedMail::class, function (WalletCreditedMail $mail): bool {
            $this->assertHidesSuspension($mail->envelope()->subject.' '.html_entity_decode(strip_tags($mail->render())));

            return $mail->motif === WalletCreditMotif::UgcSuspensionRefund;
        });
    }

    public function test_the_face_still_reads_that_the_account_is_suspended(): void
    {
        $this->suspendFace($this->makeReceivedDeal('paid_booking'));

        $this->assertSame(
            'Votre compte UGC est suspendu pour livrable manquant. Vous pouvez régulariser depuis votre page de suspension.',
            $this->messageTo($this->faceUser),
        );
    }

    #[DataProvider('suspendedDeals')]
    public function test_the_migration_rewrites_what_the_producer_already_received(string $form, string $expected): void
    {
        $this->suspendFace($this->makeReceivedDeal($form));
        $notification = $this->notificationTo($this->producerUser);
        $notification->update(['type' => 'ugc_face_suspended', 'data' => [...$notification->data, 'message' => self::OLD], 'read_at' => now()]);
        $faceMessage = $this->messageTo($this->faceUser);
        WalletTransaction::where('user_id', $this->producerUser->id)->where('booking_id', '!=', null)
            ->update(['description' => 'Remboursement suite à la suspension de la Face — deal UGC non livré']);

        foreach (['2026_12_16_100000_hide_face_suspension_from_producer_messages', '2026_12_24_150000_rename_face_suspended_notification_type'] as $name) {
            $migration = require database_path("migrations/{$name}.php");
            $migration->up();
            $migration->up();
        }

        $rewritten = $this->notificationTo($this->producerUser);
        $this->assertSame($expected, $rewritten->data['message']);
        $this->assertSame($notification->data['url'], $rewritten->data['url']);
        $this->assertNotNull($rewritten->read_at);
        $this->assertSame($faceMessage, $this->messageTo($this->faceUser));
        $this->assertSame(0, WalletTransaction::where('description', 'like', '%suspension%')->count());
    }

    /** Le champ `type` part aussi au navigateur : il ne dit pas non plus que la Face est suspendue. */
    #[DataProvider('suspendedDeals')]
    public function test_the_type_sent_to_the_producer_is_neutral_too(string $form): void
    {
        Event::fake([NotificationCreated::class]);
        $this->suspendFace($this->makeReceivedDeal($form));

        $sent = $this->actingAs($this->producerUser)->getJson('/api/v1/me/notifications')->assertOk()->json('data');
        $this->assertContains('ugc_video_not_delivered', array_column($sent, 'type'));
        $this->assertHidesSuspension(json_encode($sent, JSON_THROW_ON_ERROR));
        Event::assertDispatched(NotificationCreated::class);
        foreach (Event::dispatched(NotificationCreated::class, fn (NotificationCreated $event): bool => $event->userId === $this->producerUser->id)->flatten() as $event) {
            $this->assertHidesSuspension(json_encode($event->payload, JSON_THROW_ON_ERROR));
        }
    }

    private function notificationTo(User $user): Notification
    {
        return Notification::where('user_id', $user->id)->whereIn('type', ['ugc_video_not_delivered', 'ugc_account_suspended'])->sole();
    }

    private function messageTo(User $user): string
    {
        return $this->notificationTo($user)->data['message'];
    }

    private function assertHidesSuspension(string $text): void
    {
        $this->assertDoesNotMatchRegularExpression('/suspen[ds]|compte (est|UGC)|son compte/iu', $text);
    }
}
