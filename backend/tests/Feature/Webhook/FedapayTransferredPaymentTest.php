<?php

declare(strict_types=1);

namespace Tests\Feature\Webhook;

use App\Enums\BookingStatus;
use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\FaceSubscriptionStatus;
use App\Enums\MissionPaymentStatus;
use App\Enums\MissionStatus;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\FaceSubscription;
use App\Models\FinancialEvent;
use App\Models\Mission;
use App\Models\MissionPayment;
use App\Models\MissionPaymentCandidature;
use App\Models\WalletTransaction;
use App\Services\BookingService;
use App\Services\FaceSubscriptionPaymentService;
use App\Services\FedapayService;
use App\Services\MissionPaymentService;
use App\Services\PlatformRevenueService;
use App\Services\Ugc\UgcCommissionPaymentService;
use FedaPay\Transaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsDeletableUgcMissions;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\Feature\Ugc\Concerns\DispatchesFedapayWebhooks;
use Tests\TestCase;

/**
 * FedaPay passe un paiement encaissé d'`approved` à `transferred` (reversé à WeAct). Les deux disent
 * « payé » : un paiement découvert `transferred` se règle, et `transferred` après `approved` ne
 * change rien, pour tous les types de paiement.
 */
class FedapayTransferredPaymentTest extends TestCase
{
    use BuildsDeletableUgcMissions;
    use BuildsUgcDisputes;
    use DispatchesFedapayWebhooks;
    use RefreshDatabase;

    private const TRANSACTION = 8001;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->setUpDisputeParties();
        Log::spy();
    }

    /** @return array<string, array{0: string}> */
    public static function payments(): array
    {
        return [
            'booking classique' => ['booking'],
            'commission d\'un booking UGC' => ['ugcBooking'],
            'sélection d\'une mission classique' => ['selection'],
            'commission d\'une mission UGC' => ['ugcMission'],
            'place d\'une mission UGC payante' => ['ugcPlace'],
            'abonnement' => ['subscription'],
        ];
    }

    #[DataProvider('payments')]
    public function test_a_payment_first_seen_transferred_is_settled(string $kind): void
    {
        $paid = $this->{$kind}();

        $this->receive('transaction.transferred');

        $this->assertSettled($kind, $paid);
        Log::shouldNotHaveReceived('critical');
    }

    #[DataProvider('payments')]
    public function test_the_status_read_at_fedapay_settles_a_transferred_payment(string $kind): void
    {
        $paid = $this->{$kind}();
        $transaction = new Transaction([
            'id' => self::TRANSACTION,
            'status' => 'transferred',
            'reference' => 'ref_paiement',
            'amount' => $this->amountOf($kind),
        ]);
        $this->partialMock(FedapayService::class)->shouldReceive('retrieveTransaction')->andReturn($transaction);

        $answer = match ($kind) {
            'booking' => app(BookingService::class)->checkAndProcessPayment($paid),
            'ugcBooking' => app(UgcCommissionPaymentService::class)->checkAndProcessBooking($paid),
            'selection' => $this->actingAs($this->producerUser)->getJson("/api/v1/producer/missions/{$paid->mission->uuid}/payment-status")->assertOk(),
            'ugcMission' => app(UgcCommissionPaymentService::class)->checkAndProcessMission($paid),
            'ugcPlace' => app(MissionPaymentService::class)->checkAndProcessUgcMissionCandidature($paid->candidature),
            'subscription' => app(FaceSubscriptionPaymentService::class)->checkAndProcessPayment($this->face),
        };

        $this->assertNotNull($answer);
        $this->assertSettled($kind, $paid);
    }

    /** Le deal a avancé entre les deux événements : c'est là qu'un second règlement ou une fausse alerte se glisse. */
    #[DataProvider('payments')]
    public function test_transferred_after_approved_changes_nothing(string $kind): void
    {
        $paid = $this->{$kind}();
        $this->receive('transaction.approved');
        $this->assertSettled($kind, $paid);

        $this->assertNothingMoves();

        match ($kind) {
            'booking' => $paid->fresh()->update(['status' => BookingStatus::Completed]),
            'ugcBooking' => $paid->fresh()->update(['status' => BookingStatus::Accepted]),
            'selection' => $paid->mission->fresh()->update(['status' => MissionStatus::Completed]),
            'ugcMission' => $paid->fresh()->update(['status' => MissionStatus::Closed]),
            'ugcPlace' => $paid->candidature->fresh()->update(['status' => CandidatureStatus::Confirmed]),
            'subscription' => $paid->fresh()->update(['status' => FaceSubscriptionStatus::Expired]),
        };

        $this->assertNothingMoves();
        Log::shouldNotHaveReceived('critical');
    }

    private function assertNothingMoves(): void
    {
        $before = $this->picture();
        $this->receive('transaction.transferred');
        $this->assertSame($before, $this->picture());
    }

    /** @return array<string, mixed> */
    private function picture(): array
    {
        return [
            'portefeuilles' => [(int) $this->producerUser->fresh()->balance, (int) $this->faceUser->fresh()->balance, WalletTransaction::query()->count()],
            'journal' => FinancialEvent::query()->count(),
            'revenu' => app(PlatformRevenueService::class)->fromBookings() + app(PlatformRevenueService::class)->fromMissions(),
            'statuts' => collect([Booking::class, Mission::class, MissionPayment::class, Candidature::class, FaceSubscription::class])
                ->map(fn (string $model) => $model::query()->toBase()->pluck('status')->all())->all(),
            'séquestre' => MissionPaymentCandidature::query()->toBase()->pluck('escrow_status')->all(),
            'fin des abonnements' => FaceSubscription::query()->toBase()->pluck('expires_at')->all(),
        ];
    }

    private function assertSettled(string $kind, Model $paid): void
    {
        $fresh = $paid->fresh();
        $this->assertNotNull($fresh);

        match ($kind) {
            'booking' => $this->assertSame(BookingStatus::Paid, $fresh->status),
            'ugcBooking' => $this->assertSame(BookingStatus::CommissionPaid, $fresh->status),
            'selection' => $this->assertSame(MissionPaymentStatus::Paid, $fresh->status),
            'ugcMission' => $this->assertSame(MissionStatus::Published, $fresh->status),
            'ugcPlace' => $this->assertSame(EscrowStatus::Locked, $fresh->escrow_status),
            'subscription' => $this->assertSame(FaceSubscriptionStatus::Active, $fresh->status),
        };
    }

    private function receive(string $event): void
    {
        $kind = FaceSubscription::query()->exists() ? 'subscription' : 'ugcPlace';
        $this->dispatchWebhook($event, self::TRANSACTION, 'ref_paiement', amount: $this->amountOf($kind));
    }

    private function amountOf(string $kind): int
    {
        return $kind === 'subscription' ? 25000 : 16500;
    }

    // ---------------------------------------------------------------- Paiements en attente

    /** @param  array<string, mixed>  $attributes */
    private function booking(array $attributes = []): Booking
    {
        return Booking::factory()->create([
            'face_id' => $this->faceUser->id,
            'producer_id' => $this->producerUser->id,
            'status' => BookingStatus::Accepted,
            'accepted_at' => now(),
            'type_contenu' => 'Publicité',
            'date_debut' => now()->addMonth(),
            'date_fin' => now()->addMonth(),
            'tarif_base' => 20000,
            'montant_total_producteur' => 22000,
            'montant_face_recoit' => 18000,
            'fedapay_transaction_id' => self::TRANSACTION,
            ...$attributes,
        ]);
    }

    private function ugcBooking(): Booking
    {
        return $this->booking([
            'status' => BookingStatus::Pending,
            'accepted_at' => null,
            'type_contenu' => 'UGC',
            'date_debut' => null,
            'date_fin' => null,
            'duree_heures' => null,
            'tarif_base' => 0,
            'montant_face_recoit' => 0,
            'montant_total_producteur' => 2500,
            'type_compensation' => 'product',
            'nom_produit' => 'Coffret karité',
            'valeur_produit' => 20000,
            'nombre_videos' => 2,
            'commission_ugc' => 2500,
        ]);
    }

    private function selection(): MissionPayment
    {
        $mission = Mission::factory()->published()->create([
            'producer_id' => $this->producer->id,
            'budget' => 20000,
            'nombre_faces_voulu' => 1,
            'date_limite_candidature' => now()->addWeek(),
            'date_tournage' => now()->addMonth(),
        ]);
        Mission::query()->whereKey($mission->id)->update(['status' => MissionStatus::PendingPayment]);
        $payment = MissionPayment::create([
            'mission_id' => $mission->id,
            'producer_id' => $this->producer->id,
            'nombre_faces_retenues' => 1,
            'budget_par_face' => 20000,
            'montant_sous_total' => 20000,
            'commission_producteur' => 2000,
            'montant_total_producteur' => 22000,
            'commission_faces_total' => 2000,
            'montant_total_faces' => 18000,
            'fedapay_transaction_id' => self::TRANSACTION,
            'status' => MissionPaymentStatus::Pending,
        ]);
        MissionPaymentCandidature::create([
            'mission_payment_id' => $payment->id,
            'candidature_id' => $this->candidature($mission)->id,
            'face_id' => $this->face->id,
            'montant_face_recoit' => 18000,
            'escrow_status' => EscrowStatus::Pending,
        ]);

        return $payment;
    }

    private function ugcMission(): Mission
    {
        return $this->makeProductOnlyMission($this->producerUser, [
            'status' => MissionStatus::PendingPayment,
            'commission_paid_at' => null,
            'fedapay_transaction_id' => self::TRANSACTION,
        ]);
    }

    private function ugcPlace(): MissionPaymentCandidature
    {
        return MissionPaymentCandidature::create([
            'mission_payment_id' => null,
            'candidature_id' => $this->candidature($this->makeHybridMission($this->producerUser))->id,
            'face_id' => $this->face->id,
            'montant_face_recoit' => 13500,
            'escrow_status' => EscrowStatus::Pending,
            'fedapay_transaction_id' => (string) self::TRANSACTION,
        ]);
    }

    private function subscription(): FaceSubscription
    {
        return FaceSubscription::factory()->pro()->pendingPayment()->create([
            'face_id' => $this->face->id,
            'provider' => 'fedapay',
            'provider_reference' => (string) self::TRANSACTION,
            'currency' => 'XOF',
            'metadata' => ['quoted_amount' => 25000, 'quoted_currency' => 'XOF'],
        ]);
    }

    private function candidature(Mission $mission): Candidature
    {
        return Candidature::factory()->create([
            'mission_id' => $mission->id,
            'face_id' => $this->face->id,
            'status' => CandidatureStatus::Pending,
        ]);
    }
}
