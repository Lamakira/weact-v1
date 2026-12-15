<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Mail\UgcDisputeMail;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Notification;
use App\Notifications\WebPushNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as PushNotifications;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DecidesUgcDisputes;
use Tests\TestCase;

/**
 * Ce que lit le Producteur quand la Face signale un produit non reçu (#274), par les vraies routes :
 * API, notification dans l'app, e-mail et push.
 */
class UgcNotReceivedMessagesTest extends TestCase
{
    use BuildsUgcDisputes;
    use DecidesUgcDisputes;
    use RefreshDatabase;

    private const SECRET = 'Zébulon me doit de l\'argent';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-14 09:20:00');
        Storage::fake('local');
        Mail::fake();
        PushNotifications::fake();
        config(['webpush.vapid.public_key' => 'public-key-test', 'webpush.vapid.private_key' => 'private-key-test']);
        $this->setUpDisputeParties();
        $this->setUpDisputeAdmin();
        $this->producerUser->updatePushSubscription('https://fcm.googleapis.com/fcm/send/p', 'k', 'a');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function endings(): array
    {
        return [
            'booking, réception confirmée' => ['paid_booking', 'confirm'],
            'booking, raison à la Face' => ['product_booking', 'favor_face'],
            'booking, raison au Producteur' => ['paid_booking', 'favor_producer'],
            'mission, réception confirmée' => ['product_mission', 'confirm'],
            'mission, raison à la Face' => ['paid_mission', 'favor_face'],
            'mission, raison au Producteur' => ['product_mission', 'favor_producer'],
        ];
    }

    #[DataProvider('endings')]
    public function test_the_producer_never_reads_the_message_of_the_face(string $form, string $ending): void
    {
        $deal = $this->makeShippedDeal($form);

        $this->reportNotReceived($deal, self::SECRET)->assertCreated();
        $this->producerReads($deal, 'ugc_dispute_opened');

        if ($ending === 'confirm') {
            $this->confirmReception($deal);
            $this->producerReads($deal, 'ugc_dispute_withdrawn');

            return;
        }
        $dispute = $deal->ugcDisputes()->sole();
        $this->resolve($dispute, $this->option($ending)['refund_amount'], $ending)->assertOk();
        $this->producerReads($deal, 'ugc_dispute_resolved');
    }

    /** Son seul message : il doit suffire à savoir quoi vérifier, et jusqu'à quand contester. */
    #[DataProvider('ugcDealForms')]
    public function test_the_late_confirmation_tells_the_producer_to_check_the_photos_and_until_when(string $form): void
    {
        $deal = $this->makeShippedDeal($form);
        $this->reportNotReceived($deal, self::SECRET)->assertCreated();

        $this->confirmReception($deal);

        // 72 h après la confirmation, à l'heure de Cotonou : la date que l'API donne au Producteur.
        $this->assertSame(
            ['allowed' => true, 'deadline_at' => '2026-12-17T09:20:00+00:00', 'blocked_reason' => null],
            $this->producerBlock($deal)['contest'],
        );
        $check = 'Vérifiez les photos : vous pouvez contester jusqu\'au 17 décembre 2026 à 10:20.';
        foreach ($this->producerReads($deal, 'ugc_dispute_withdrawn') as $surface => $text) {
            $this->assertStringContainsString('Aïcha Dossou a confirmé la réception', $text, $surface);
            $this->assertStringContainsString($check, $text, $surface);
        }
        $this->assertStringContainsString(
            'Le litige sur « Coffret karité » est fermé.',
            Notification::query()->where('type', 'ugc_dispute_withdrawn')->sole()->data['message'],
        );
    }

    /** Un compte sans nom ne doit pas donner « raison à Le Producteur ». */
    public function test_a_party_without_a_name_is_called_by_its_role(): void
    {
        $this->producer->update(['agency_name' => '', 'first_name' => '', 'last_name' => '']);
        $this->face->update(['prenom' => '', 'nom' => '', 'username' => '']);
        $this->assertSame('', $this->producer->fresh()->display_name);

        $lost = $this->makeShippedDeal('product_booking');
        $this->reportNotReceived($lost, self::SECRET)->assertCreated();
        $this->resolve($lost->ugcDisputes()->sole(), $this->option('favor_face')['refund_amount'], 'favor_face')->assertOk();
        $this->assertStringStartsWith(
            'Un administrateur a donné raison à la Face sur « Coffret karité ».',
            Notification::query()->where('user_id', $this->producerUser->id)->where('type', 'ugc_dispute_resolved')->sole()->data['message'],
        );

        $contested = $this->makeReceivedDeal('product_booking');
        $dispute = $this->makeDispute($contested);
        $this->resolve($dispute, $this->option('favor_producer', $dispute)['refund_amount'])->assertOk();
        $this->assertStringStartsWith(
            'Un administrateur a donné raison au Producteur sur « Coffret karité ».',
            Notification::query()->where('user_id', $this->faceUser->id)->where('type', 'ugc_dispute_resolved')->latest('id')->firstOrFail()->data['message'],
        );
    }

    // --- Aides ---

    private function confirmReception(Booking|Candidature $deal): void
    {
        $this->actingAs($this->faceUser)->post(
            "/api/v1/face/shipments/{$deal->shipment()->first()->uuid}/confirm-receipt",
            ['reception_photos' => [UploadedFile::fake()->image('photo.jpg')]],
            ['Accept' => 'application/json'],
        )->assertOk();
        $this->assertSame(UgcTunnelStatus::Received, $deal->shipment()->first()->tunnel_status);
    }

    /**
     * Les textes reçus par le Producteur pour ce moment du litige, par surface. Vérifie au passage
     * qu'aucun, ni aucune réponse de l'API, ne porte le message de la Face.
     *
     * @return array<string, string>
     */
    private function producerReads(Booking|Candidature $deal, string $type): array
    {
        $notifications = Notification::query()->where('user_id', $this->producerUser->id)->get();
        $mails = Mail::queued(UgcDisputeMail::class, fn (UgcDisputeMail $mail): bool => $mail->hasTo($this->producerUser->email));
        $pushes = PushNotifications::sent($this->producerUser, WebPushNotification::class)
            ->map(fn (WebPushNotification $push): array => $push->toWebPush($this->producerUser, $push)->toArray());
        $this->assertSame($notifications->count(), $mails->count());
        $this->assertSame($notifications->count(), $pushes->count());

        $this->producerBlock($deal);
        foreach ([
            'app' => $notifications->toJson(JSON_UNESCAPED_UNICODE),
            'e-mail' => html_entity_decode($mails->map(fn (UgcDisputeMail $mail): string => $mail->render().serialize($mail))->implode("\n"), ENT_QUOTES),
            'push' => $pushes->toJson(JSON_UNESCAPED_UNICODE),
        ] as $surface => $everything) {
            $this->assertStringNotContainsString('Zébulon', $everything, $surface);
        }

        return [
            'app' => $notifications->where('type', $type)->sole()->data['message'],
            'e-mail' => html_entity_decode($mails->last()->render(), ENT_QUOTES),
            'push' => $pushes->last()['body'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function producerBlock(Booking|Candidature $deal): array
    {
        $urls = $deal instanceof Booking
            ? ["/api/v1/bookings/{$deal->uuid}" => 'data', '/api/v1/bookings' => 'data.0']
            : ["/api/v1/producer/missions/{$deal->mission->uuid}/candidatures" => 'data.0'];
        foreach ($urls as $url => $path) {
            $response = $this->actingAs($this->producerUser)->getJson($url)->assertOk();
            $this->assertStringNotContainsString('Zébulon', (string) json_encode($response->json(), JSON_UNESCAPED_UNICODE), $url);
            $block = $response->json("{$path}.ugc_dispute");
            $this->assertSame(UgcDisputeType::ProductNotReceived->value, $block['disputes'][0]['type']);
        }

        return $block;
    }
}
