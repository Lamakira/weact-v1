<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc\Concerns;

use App\Enums\CandidatureStatus;
use App\Enums\DeliverableKind;
use App\Models\Candidature;
use App\Models\FaceSubscription;
use App\Models\ImageContract;
use App\Models\Shipment;
use App\Models\User;
use App\Services\FedapayService;
use App\Services\Ugc\UgcDeliverableService;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;

/**
 * Parcours d'une place de mission prestation par les routes (#336) : retenue, payée, confirmée, passage,
 * vidéos. Rien n'est écrit en base à la main, donc les montants sont ceux que l'application calcule.
 *
 * Se combine avec BuildsPrestationPlaces (la mission), BuildsUgcDisputes (les deux parties) et
 * DispatchesFedapayWebhooks (le règlement).
 */
trait WalksPrestationPlaces
{
    /** La Face doit être abonnée pour être retenue. */
    protected function subscribeFace(): void
    {
        FaceSubscription::factory()->pro()->active()->create(['face_id' => $this->face->id, 'expires_at' => '2027-12-22 10:00:00']);
    }

    /**
     * Place retenue par le Producteur (en mission payante, 44 000 demandés et réglés chez FedaPay), puis
     * confirmée par la Face : elle attend le passage.
     *
     * @param  array<string, mixed>  $mission
     */
    protected function confirmedPlace(string $form = 'prestation_only', array $mission = []): Candidature
    {
        $place = Candidature::create([
            'face_id' => $this->face->id,
            'mission_id' => $this->makePrestationMission($form, $this->producer, $mission)->id,
            'status' => CandidatureStatus::Pending,
        ])->refresh();

        if ($form === 'paid_prestation') {
            $this->partialMock(FedapayService::class, function (MockInterface $mock): void {
                $mock->shouldReceive('initiatePaymentForUgcMissionCandidature')
                    ->once()
                    ->with(\Mockery::type(Candidature::class), 44000, \Mockery::type('string'))
                    ->andReturn(['fedapay_transaction_id' => 9601, 'checkout_url' => 'https://fedapay.test/place']);
            });
        }

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/accept")->assertOk();
        if ($form === 'paid_prestation') {
            $this->dispatchWebhook('transaction.approved', 9601, 'ref_place', amount: 44000);
        }

        $this->actingAs($this->faceUser)->postJson("/api/v1/face/candidatures/{$place->uuid}/reconfirm")
            ->assertOk()
            ->assertJsonPath('data.shipment.tunnel_status', 'awaiting_visit');

        return $place->refresh();
    }

    protected function shipmentOf(Candidature $place): Shipment
    {
        return $place->shipment()->firstOrFail();
    }

    /** @param  list<UploadedFile>|null  $photos  null : une photo */
    protected function confirmVisit(Candidature $place, ?string $answer = null, ?array $photos = null, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->faceUser)->post(
            "/api/v1/face/shipments/{$this->shipmentOf($place)->uuid}/confirm-visit",
            [
                'visit_photos' => $photos ?? [UploadedFile::fake()->image('cabine.jpg', 800, 600)],
                ...($answer !== null ? ['value_answer' => $answer] : []),
            ],
            ['Accept' => 'application/json'],
        );
    }

    /** Contrat signé des deux côtés, tel que la confirmation de la place l'écrit. */
    protected function signedContract(Candidature $place): ImageContract
    {
        return ImageContract::create([
            'candidature_id' => $place->id,
            'template_version' => 'v1',
            'finalite' => 'Promouvoir le soin',
            'supports' => ['social'],
            'territoire' => 'benin',
            'duree_annees' => 1,
            'snapshot' => ['parties' => [], 'projet' => [], 'contrepartie' => []],
            'producer_signed_name' => 'Nala Cosmétiques',
            'producer_signed_at' => now(),
            'producer_signed_email_masked' => 'n•••••@example.com',
            'face_signed_name' => 'Aïcha Dossou',
            'face_signed_at' => now(),
            'face_signed_email_masked' => 'a•••••@example.com',
        ]);
    }

    /** Ni ffmpeg ni disque : les vidéos sont acceptées telles quelles. */
    protected function fakeVideoStorage(): void
    {
        $this->partialMock(UgcDeliverableService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getVideoDuration')->andReturn(42.0);
            $mock->shouldReceive('storeMedia')->andReturnUsing(
                fn (UploadedFile $video, DeliverableKind $kind): array => [
                    'video_path' => "ugc/deliverables/{$kind->value}/test.mp4",
                    'thumbnail_path' => "ugc/deliverables/{$kind->value}/thumbnails/test.jpg",
                    'duree_seconds' => 42,
                ]
            );
        });
    }

    /** La Face envoie la vidéo attendue : sur place, puis avis. */
    protected function sendVideo(Candidature $place): TestResponse
    {
        return $this->actingAs($this->faceUser)->postJson(
            "/api/v1/face/shipments/{$this->shipmentOf($place)->uuid}/deliverables",
            ['video' => UploadedFile::fake()->create('video.mp4', 5 * 1024, 'video/mp4')],
        );
    }

    /**
     * Le Producteur répond à une vidéo : `validate`, `reject` ou `request-retouche`.
     *
     * @param  array<string, mixed>  $data
     */
    protected function reviewVideo(string $deliverableUuid, string $decision = 'validate', array $data = []): TestResponse
    {
        return $this->actingAs($this->producerUser)
            ->postJson("/api/v1/producer/deliverables/{$deliverableUuid}/{$decision}", $data);
    }
}
