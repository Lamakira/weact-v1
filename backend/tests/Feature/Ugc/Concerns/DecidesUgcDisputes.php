<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc\Concerns;

use App\Enums\AdminRole;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\UgcDispute;
use App\Models\UgcSuspension;
use App\Services\Ugc\UgcSuspensionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * L'admin tranche un litige par l'API, et ce qui s'en lit ensuite. À utiliser avec
 * BuildsUgcDisputes (les parties et les deals).
 */
trait DecidesUgcDisputes
{
    protected const NOTE = 'Le produit visible sur les photos n\'est pas celui envoyé.';

    protected Admin $admin;

    /** À appeler dans setUp. */
    protected function setUpDisputeAdmin(): void
    {
        $this->admin = Admin::factory()->create(['role' => AdminRole::Admin, 'name' => 'Afi Mensah']);
    }

    protected function resolve(UgcDispute $dispute, ?int $expectedRefund = null, string $outcome = 'favor_producer'): TestResponse
    {
        return $this->actingAs($this->admin)->postJson("/api/v1/admin/ugc/disputes/{$dispute->uuid}/resolve", [
            'outcome' => $outcome,
            'notes' => self::NOTE,
            ...($expectedRefund === null ? [] : ['expected_refund' => $expectedRefund]),
        ]);
    }

    /** Ouvre un litige et le tranche, au montant affiché. Par défaut : réception contestée, raison au Producteur. */
    protected function decide(
        Booking|Candidature $deal,
        UgcDisputeType $type = UgcDisputeType::ReceptionContested,
        string $outcome = 'favor_producer',
    ): UgcDispute {
        $dispute = $this->makeDispute($deal, $type);
        $this->resolve($dispute, expectedRefund: $this->option($outcome, $dispute)['refund_amount'], outcome: $outcome)->assertOk();

        return $dispute;
    }

    /**
     * Le choix « Le Producteur a raison » tel que la page admin le reçoit.
     *
     * @return array<string, mixed>
     */
    protected function producerOption(?UgcDispute $dispute = null): array
    {
        return $this->option('favor_producer', $dispute);
    }

    /**
     * Un choix tel que la page admin le reçoit.
     *
     * @return array<string, mixed>
     */
    protected function option(string $outcome, ?UgcDispute $dispute = null): array
    {
        $listed = collect($this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')->assertOk()->json('data'));
        $item = $dispute === null ? $listed->sole() : $listed->firstWhere('id', $dispute->uuid);

        return collect($item['options'])->firstWhere('outcome', $outcome);
    }

    /** Vraie suspension pour délai dépassé, et sa reprise en retard le cas échéant. */
    protected function suspendFace(Booking|Candidature $deal, bool $resumed = false): void
    {
        $service = app(UgcSuspensionService::class);
        $service->suspendForOverdueShipment($deal->shipment()->first());
        $this->assertSame(UgcTunnelStatus::Suspended, $deal->shipment()->first()->tunnel_status);

        if ($resumed) {
            $this->assertSame('resumed', $service->resumeForLateCompletion(UgcSuspension::query()->sole()));
            $this->assertSame(UgcTunnelStatus::Received, $deal->shipment()->first()->tunnel_status);
        }
    }

    /**
     * Deal, envoi, mission, séquestre, soldes et journaux d'argent.
     *
     * @return array<string, mixed>
     */
    protected function moneyAndStates(Booking|Candidature $deal): array
    {
        return [
            'deal' => $deal->fresh()->getAttributes(),
            'shipment' => $deal->shipment()->first()->getAttributes(),
            'mission' => $deal instanceof Candidature ? $deal->mission()->first()->getAttributes() : null,
            'escrow' => ($deal instanceof Booking ? $deal->escrowTransaction() : $deal->paymentEntry())->first()?->getAttributes(),
            'balances' => [(int) $this->producerUser->fresh()->balance, (int) $this->faceUser->fresh()->balance],
            'wallet_transactions' => DB::table('wallet_transactions')->count(),
            'financial_events' => DB::table('financial_events')->count(),
        ];
    }

    /**
     * Espaces insécables rendues ordinaires, et lignes réduites à [icône, début en gras, texte].
     *
     * @param  array<string, mixed>  $option
     * @return array<string, mixed>
     */
    protected function readable(array $option): array
    {
        array_walk_recursive($option, function (mixed &$value): void {
            $value = is_string($value) ? str_replace(["\u{00A0}", "\u{202F}"], ' ', $value) : $value;
        });
        $lines = fn (array $list): array => array_map(array_values(...), $list);
        $option['summary'] = $lines($option['summary']);
        $option['confirm']['consequences'] = $lines($option['confirm']['consequences']);

        return $option;
    }

    protected function assertDecided(UgcDispute $dispute, int $refunded, string $outcome = 'favor_producer'): void
    {
        $this->assertDatabaseHas('ugc_disputes', [
            'id' => $dispute->id,
            'status' => 'resolved',
            'outcome' => $outcome,
            'admin_note' => self::NOTE,
            'resolved_by_admin_id' => $this->admin->id,
            'resolved_at' => now(),
            'refunded_amount' => $refunded,
        ]);
    }

    protected function assertBalances(int $producer, int $face): void
    {
        $this->assertSame(
            ['producteur' => $producer, 'face' => $face],
            ['producteur' => (int) $this->producerUser->fresh()->balance, 'face' => (int) $this->faceUser->fresh()->balance],
        );
    }
}
