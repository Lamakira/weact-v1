<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AdminRole;
use App\Enums\BookingStatus;
use App\Enums\DisputeResolutionOutcome;
use App\Enums\PriceProofKind;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Enums\UgcTunnelStatus;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\UgcDispute;
use App\Services\ProductPhotoService;
use App\Services\Ugc\UgcSuspensionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsUgcDisputes;
use Tests\TestCase;

/**
 * Back-office « Litiges UGC » (#266) : liste, compteur et décision « La Face a raison ».
 */
class AdminUgcDisputeTest extends TestCase
{
    use BuildsUgcDisputes;
    use RefreshDatabase;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->setUpDisputeParties();
        $this->admin = Admin::factory()->create(['role' => AdminRole::Admin, 'name' => 'Afi Mensah']);
    }

    // --- Droits ---

    public function test_only_an_admin_lists_counts_and_decides(): void
    {
        $dispute = $this->makeDispute($this->makeReceivedDeal('paid_booking'));
        $editor = Admin::factory()->create(['role' => AdminRole::Editor]);

        foreach ([$editor, $this->producerUser, $this->faceUser] as $user) {
            $this->actingAs($user);
            $this->getJson('/api/v1/admin/ugc/disputes')->assertForbidden();
            $this->getJson('/api/v1/admin/ugc/disputes/count')->assertForbidden();
            $this->postJson("/api/v1/admin/ugc/disputes/{$dispute->uuid}/resolve", [
                'outcome' => 'favor_face',
                'notes' => 'Les photos montrent bien le coffret.',
            ])->assertForbidden();
        }

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
    }

    // --- Preuve de prix (#315) ---

    #[DataProvider('ugcDealForms')]
    public function test_the_listed_dispute_shows_the_price_proof_of_the_deal(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $owner = $deal instanceof Candidature ? $deal->mission : $deal;
        $owner->priceProofs()->create(['kind' => PriceProofKind::Link, 'url' => 'https://boutique.example.com/karite']);
        $this->makeDispute($deal);

        $this->assertSame(
            [['kind' => 'link', 'name' => 'https://boutique.example.com/karite', 'url' => 'https://boutique.example.com/karite']],
            array_map(fn (array $proof) => array_intersect_key($proof, array_flip(['kind', 'name', 'url'])), $this->listedDispute()['price_proofs']),
        );
    }

    public function test_a_dispute_on_a_deal_without_price_proof_lists_none(): void
    {
        $this->makeDispute($this->makeReceivedDeal('product_booking'));

        $this->assertSame([], $this->listedDispute()['price_proofs']);
    }

    // --- Liste et compteur ---

    public function test_open_disputes_come_from_the_oldest_to_the_newest(): void
    {
        $recent = $this->makeDispute($this->makeReceivedDeal('paid_booking'), attributes: ['opened_at' => now()->subHours(2)]);
        $oldest = $this->makeDispute($this->makeReceivedDeal('product_mission'), attributes: ['opened_at' => now()->subDays(4)]);
        $middle = $this->makeDispute($this->makeReceivedDeal('product_booking'), attributes: ['opened_at' => now()->subDay()]);
        $this->makeDispute($this->makeReceivedDeal('paid_mission'), attributes: [
            'status' => UgcDisputeStatus::Withdrawn,
            'withdrawn_at' => now(),
        ]);

        $this->assertSame([$oldest->uuid, $middle->uuid, $recent->uuid], $this->listedIds());
        $this->assertOpenCount(3);
    }

    public function test_a_dispute_whose_deal_was_deleted_is_neither_listed_nor_counted(): void
    {
        $deal = $this->makeReceivedDeal('product_booking');
        $this->makeDispute($deal);
        $deal->delete();

        $this->assertSame([], $this->listedIds());
        $this->assertOpenCount(0);
    }

    public function test_the_detail_of_a_paid_booking_carries_everything_needed_to_decide(): void
    {
        Storage::fake('local');
        $this->travelTo('2026-12-15 10:40:00');
        $deal = $this->makeReceivedDeal('paid_booking', [
            'shipped_at' => '2026-12-08 08:30:00',
            'recu_le' => '2026-12-14 09:20:00',
        ]);
        $photos = app(ProductPhotoService::class);
        $photos->attach($deal, [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')], 'local');
        $photos->attach($deal->shipment, [UploadedFile::fake()->image('c.jpg')], 'local', 'reception');
        $dispute = $this->makeDispute($deal);

        $item = $this->listedDispute();

        $this->assertSame($dispute->uuid, $item['id']);
        $this->assertSame('Réception contestée', $item['type_label']);
        $this->assertSame('2026-12-15T10:40:00+00:00', $item['opened_at']);
        $this->assertSame('producer', $item['opened_by']);
        $this->assertSame('Nala Cosmétiques', $item['opened_by_name']);
        $this->assertSame('Le produit est différent de celui envoyé', $item['reason_label']);
        $this->assertSame('Les photos montrent un tube en plastique d’une autre marque.', $item['message']);
        $this->assertSame(['id' => $this->face->uuid, 'display_name' => 'Aïcha Dossou'], $item['face']);
        $this->assertSame(['id' => $this->producer->uuid, 'display_name' => 'Nala Cosmétiques'], $item['producer']);
        $this->assertSame([
            'kind' => 'booking',
            'kind_label' => 'Booking',
            'formula_label' => 'UGC payant',
            'id' => $deal->uuid,
            'product_name' => 'Coffret karité',
            'product_value' => 60000,
            'nature' => 'product',
            'validity_starts_on' => null,
            'validity_ends_on' => null,
        ], $item['deal']);
        $this->assertSame(['paid' => 44000, 'paid_note' => null, 'held' => 36000, 'held_note' => null], $item['amounts']);
        $this->assertSame([
            'transporteur' => 'Gozem',
            'numero_suivi' => 'GZ-48213',
            'note_envoi' => null,
            'shipped_at' => '2026-12-08T08:30:00+00:00',
            'recu_le' => '2026-12-14T09:20:00+00:00',
            'step_label' => 'Unboxing attendu',
            'face_deadline_at' => '2026-12-21T09:20:00+00:00',
        ], $item['shipment']);
        $this->assertCount(2, $item['product_photos']);
        $this->assertCount(1, $item['reception_photos']);

        // Liens signés : une balise <img> les ouvre sans en-tête, un lien altéré est refusé.
        $signed = $item['reception_photos'][0]['photo_url'];
        $this->get($signed)->assertOk();
        $this->get(str_replace('signature=', 'signature=0', $signed))->assertForbidden();
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}>
     */
    public static function amountsByForm(): array
    {
        return [
            'booking payant' => ['paid_booking',
                ['kind' => 'booking', 'formula_label' => 'UGC payant'],
                ['paid' => 44000, 'paid_note' => null, 'held' => 36000, 'held_note' => null]],
            'booking produit seul' => ['product_booking',
                ['kind' => 'booking', 'formula_label' => 'UGC produit seul'],
                ['paid' => 3000, 'paid_note' => null, 'held' => null, 'held_note' => null]],
            'mission payante' => ['paid_mission',
                ['kind' => 'mission', 'formula_label' => 'UGC payant'],
                ['paid' => 44000, 'paid_note' => null, 'held' => 36000, 'held_note' => null]],
            'mission produit seul' => ['product_mission',
                ['kind' => 'mission', 'formula_label' => 'UGC produit seul'],
                ['paid' => null, 'paid_note' => "3\u{202F}000\u{00A0}F\u{00A0}CFA de commission pour toute la mission", 'held' => null, 'held_note' => null]],
        ];
    }

    /**
     * @param  array<string, mixed>  $deal
     * @param  array<string, mixed>  $amounts
     */
    #[DataProvider('amountsByForm')]
    public function test_the_detail_names_the_formula_and_the_amounts(string $form, array $deal, array $amounts): void
    {
        $owner = $this->makeReceivedDeal($form);
        $this->makeDispute($owner);

        $item = $this->listedDispute();

        $this->assertSame($deal, array_intersect_key($item['deal'], $deal));
        $this->assertSame($owner instanceof Candidature ? $owner->mission->uuid : $owner->uuid, $item['deal']['id']);
        $this->assertSame($amounts, $item['amounts']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function paidForms(): array
    {
        return ['booking' => ['paid_booking'], 'mission' => ['paid_mission']];
    }

    #[DataProvider('paidForms')]
    public function test_the_detail_says_when_the_escrow_was_already_returned(string $form): void
    {
        $this->travelTo('2026-12-22 09:00:00');
        $deal = $this->makeReceivedDeal($form);
        $this->makeDispute($deal);
        app(UgcSuspensionService::class)->suspendForOverdueShipment($deal->shipment);

        $item = $this->listedDispute();

        $this->assertSame(0, $item['amounts']['held']);
        $this->assertSame(
            "36\u{202F}000\u{00A0}F\u{00A0}CFA déjà rendus au Producteur le 22/12/2026",
            $item['amounts']['held_note'],
        );
        $this->assertSame('Suspendu', $item['shipment']['step_label']);
        $this->assertNull($item['shipment']['face_deadline_at']);
    }

    // --- Choix proposés ---

    #[DataProvider('ugcDealForms')]
    public function test_the_face_can_be_right_with_the_consequences_of_that_choice(string $form): void
    {
        $this->makeDispute($this->makeReceivedDeal($form));

        $this->assertSame([
            'outcome' => 'favor_face',
            'title' => 'La Face a raison',
            'action_label' => 'Donner raison à la Face',
            'closes_deal' => false,
            'refund_amount' => 0,
            'blocked_reason' => null,
            'summary' => [
                ['icon' => 'check', 'lead' => null, 'text' => 'Le deal continue'],
                ['icon' => 'wallet', 'lead' => null, 'text' => 'Aucun mouvement d\'argent'],
            ],
            'confirm' => [
                'title' => "Donner raison à Aïcha Dossou\u{00A0}?",
                'consequences' => [
                    ['icon' => 'check', 'lead' => null, 'text' => 'Le deal continue. Les délais de la Face ne changent pas.'],
                    ['icon' => 'wallet', 'lead' => null, 'text' => 'Aucun mouvement d\'argent.'],
                    ['icon' => 'check', 'lead' => null, 'text' => 'Nala Cosmétiques peut de nouveau valider la vidéo Avis.'],
                ],
                'submit_label' => 'Confirmer la réception',
            ],
        ], $this->faceOption());
    }

    public function test_either_party_can_be_right_about_a_contested_reception_in_every_form(): void
    {
        $offered = [];
        foreach (array_keys(self::ugcDealForms()) as $name) {
            $dispute = $this->makeDispute($this->makeReceivedDeal(self::ugcDealForms()[$name][0]));
            $listed = collect($this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')->json('data'));
            $offered[$name] = array_column($listed->firstWhere('id', $dispute->uuid)['options'], 'outcome');
        }

        $this->assertSame([
            'booking produit seul' => ['favor_producer', 'favor_face'],
            'booking payant' => ['favor_producer', 'favor_face'],
            'mission produit seul' => ['favor_producer', 'favor_face'],
            'mission payante' => ['favor_producer', 'favor_face'],
        ], $offered);
    }

    public function test_the_consequence_does_not_promise_that_a_suspended_deal_continues(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $this->makeDispute($deal);
        app(UgcSuspensionService::class)->suspendForOverdueShipment($deal->shipment);

        $option = $this->faceOption();

        $this->assertSame('Le deal reste suspendu', $option['summary'][0]['text']);
        $this->assertSame(
            [
                "Le deal reste suspendu\u{00A0}: la suspension en cours n'est pas levée.",
                'Aucun mouvement d\'argent avec cette décision.',
                "Si Aïcha Dossou ne reprend pas le deal avant la fin de sa fenêtre de reprise, le booking sera clos et la commission de 8\u{202F}000\u{00A0}F\u{00A0}CFA sera rendue à Nala Cosmétiques.",
            ],
            array_column($option['confirm']['consequences'], 'text'),
        );
    }

    public function test_the_consequence_says_when_the_deal_ended_in_the_meantime(): void
    {
        $deal = $this->makeReceivedDeal('paid_booking', ['tunnel_status' => UgcTunnelStatus::Completed]);
        $deal->update(['status' => BookingStatus::Completed]);
        $this->makeDispute($deal);

        $option = $this->faceOption();

        $this->assertSame('Le deal est déjà terminé', $option['summary'][0]['text']);
        $this->assertSame(
            ["Le deal est déjà terminé\u{00A0}: il ne change pas.", 'Aucun mouvement d\'argent.'],
            array_column($option['confirm']['consequences'], 'text'),
        );
    }

    // --- Décision ---

    #[DataProvider('ugcDealForms')]
    public function test_the_face_is_right_and_nothing_else_changes(string $form): void
    {
        $deal = $this->makeReceivedDeal($form);
        $dispute = $this->makeDispute($deal);
        $before = $this->dealSnapshot($deal);

        $this->resolve($dispute, notes: '  Les photos montrent bien le coffret.  ')
            ->assertOk()
            ->assertJsonPath('message', 'Décision enregistrée.')
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.options', []);

        $this->assertDatabaseHas('ugc_disputes', [
            'id' => $dispute->id,
            'status' => 'resolved',
            'outcome' => 'favor_face',
            'admin_note' => 'Les photos montrent bien le coffret.',
            'resolved_by_admin_id' => $this->admin->id,
            'resolved_at' => now(),
            'refunded_amount' => 0,
        ]);
        $this->assertSame($before, $this->dealSnapshot($deal));
        $this->assertSame([], $this->listedIds());
        $this->assertOpenCount(0);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invalidNotes(): array
    {
        return [
            'vide' => ['', 'Écrivez un motif d\'au moins 5 caractères.'],
            'trop court' => ['Non.', 'Écrivez un motif d\'au moins 5 caractères.'],
            'espaces seulement' => ['       ', 'Écrivez un motif d\'au moins 5 caractères.'],
            'trop long' => [str_repeat('é', 1001), 'Le motif ne peut pas dépasser 1 000 caractères.'],
        ];
    }

    #[DataProvider('invalidNotes')]
    public function test_an_invalid_decision_note_is_refused(string $notes, string $message): void
    {
        $dispute = $this->makeDispute($this->makeReceivedDeal('paid_booking'));

        $this->resolve($dispute, notes: $notes)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['notes' => $message]);
        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
    }

    public function test_decision_notes_of_5_and_1000_characters_are_accepted(): void
    {
        $this->resolve($this->makeDispute($this->makeReceivedDeal('paid_booking')), notes: 'Vérifié.')->assertOk();
        $this->resolve($this->makeDispute($this->makeReceivedDeal('paid_booking')), notes: 'Lisez')->assertOk();
        $this->resolve($this->makeDispute($this->makeReceivedDeal('paid_booking')), notes: str_repeat('é', 1000))->assertOk();
    }

    public function test_an_unknown_outcome_is_refused(): void
    {
        $dispute = $this->makeDispute($this->makeReceivedDeal('paid_booking'));

        $this->resolve($dispute, 'nobody')->assertUnprocessable()->assertJsonValidationErrors(['outcome']);
    }

    /**
     * Anomalie : la réception aurait dû fermer ce signalement. La page n'offre aucun choix et le
     * serveur refuse les deux, sans tomber en erreur.
     *
     * @return array<string, array{0: string}>
     */
    public static function bothOutcomes(): array
    {
        return ['raison à la Face' => ['favor_face'], 'raison au Producteur' => ['favor_producer']];
    }

    #[DataProvider('bothOutcomes')]
    public function test_a_report_still_open_on_a_received_product_offers_no_decision(string $outcome): void
    {
        $deal = $this->makeReceivedDeal('paid_booking');
        $dispute = $this->makeDispute($deal, UgcDisputeType::ProductNotReceived);
        $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')->assertOk()->assertJsonPath('data.0.options', []);
        $before = $this->dealSnapshot($deal);

        $this->resolve($dispute, $outcome)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_STATUS')
            ->assertJsonPath('error.message', 'Cette décision n\'est pas disponible pour ce litige.');

        $this->assertSame(UgcDisputeStatus::Open, $dispute->fresh()->status);
        $this->assertSame($before, $this->dealSnapshot($deal));
    }

    public function test_a_second_decision_is_refused_and_returns_the_existing_one(): void
    {
        $this->travelTo('2026-12-15 15:00:00');
        $dispute = $this->makeDispute($this->makeReceivedDeal('paid_booking'));
        $this->resolve($dispute, notes: 'Les photos montrent bien le coffret.')->assertOk();
        $other = Admin::factory()->create(['role' => AdminRole::SuperAdmin, 'name' => 'Yao Adjovi']);

        $this->travel(5)->minutes();
        $this->resolve($dispute, notes: 'Ce n\'est pas le bon produit.', as: $other)
            ->assertConflict()
            ->assertJsonPath('error.code', 'CONFLICT')
            ->assertJsonPath('error.message', 'Ce litige vient d\'être tranché par Afi Mensah. Votre décision n\'a pas été enregistrée.')
            ->assertJsonPath('error.dispute.outcome', 'favor_face')
            ->assertJsonPath('error.dispute.outcome_label', 'La Face a raison')
            ->assertJsonPath('error.dispute.admin_note', 'Les photos montrent bien le coffret.')
            ->assertJsonPath('error.dispute.resolved_by_name', 'Afi Mensah')
            ->assertJsonPath('error.dispute.resolved_at', '2026-12-15T15:00:00+00:00');

        $this->assertSame($this->admin->id, $dispute->fresh()->resolved_by_admin_id);
        $this->assertSame('Les photos montrent bien le coffret.', $dispute->fresh()->admin_note);
    }

    public function test_the_existing_decision_wins_over_an_unavailable_choice(): void
    {
        $dispute = $this->makeDispute($this->makeReceivedDeal('paid_booking'));
        $this->resolve($dispute)->assertOk();

        $this->resolve($dispute, 'favor_producer')
            ->assertConflict()
            ->assertJsonPath('error.message', 'Vous avez déjà tranché ce litige.');
    }

    public function test_the_decision_of_a_deleted_admin_is_still_returned(): void
    {
        $dispute = $this->makeDispute($this->makeReceivedDeal('paid_booking'), attributes: [
            'status' => UgcDisputeStatus::Resolved,
            'outcome' => DisputeResolutionOutcome::FavorFace,
            'admin_note' => 'Les photos sont claires.',
            'resolved_at' => now(),
        ]);

        $this->resolve($dispute)
            ->assertConflict()
            ->assertJsonPath('error.message', 'Ce litige vient d\'être tranché par un autre administrateur. Votre décision n\'a pas été enregistrée.')
            ->assertJsonPath('error.dispute.resolved_by_name', null);
    }

    public function test_a_withdrawn_dispute_can_no_longer_be_decided(): void
    {
        $dispute = $this->makeDispute($this->makeReceivedDeal('paid_booking'), attributes: [
            'status' => UgcDisputeStatus::Withdrawn,
            'withdrawn_at' => now(),
        ]);

        $this->resolve($dispute)
            ->assertConflict()
            ->assertJsonPath('error.message', 'Ce litige a été retiré. Votre décision n\'a pas été enregistrée.')
            ->assertJsonPath('error.dispute.status', 'withdrawn');
    }

    private function resolve(
        UgcDispute $dispute,
        string $outcome = 'favor_face',
        string $notes = 'Les photos sont claires.',
        ?Admin $as = null,
    ): TestResponse {
        return $this->actingAs($as ?? $this->admin)
            ->postJson("/api/v1/admin/ugc/disputes/{$dispute->uuid}/resolve", ['outcome' => $outcome, 'notes' => $notes]);
    }

    /**
     * @return array<string, mixed>
     */
    private function listedDispute(): array
    {
        return $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')->assertOk()->json('data.0');
    }

    /**
     * Le choix « La Face a raison » du litige listé.
     *
     * @return array<string, mixed>
     */
    private function faceOption(): array
    {
        return collect($this->listedDispute()['options'])->firstWhere('outcome', 'favor_face');
    }

    /**
     * @return list<string>
     */
    private function listedIds(): array
    {
        return $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes')->assertOk()->json('data.*.id');
    }

    private function assertOpenCount(int $expected): void
    {
        $this->actingAs($this->admin)->getJson('/api/v1/admin/ugc/disputes/count')
            ->assertOk()
            ->assertExactJson(['data' => ['open' => $expected]]);
    }

    /**
     * Tout ce qu'une décision sans argent ne doit pas toucher : deal, envoi (donc délais),
     * séquestre, soldes et journaux d'argent.
     *
     * @return array<string, mixed>
     */
    private function dealSnapshot(Booking|Candidature $deal): array
    {
        $escrow = $deal instanceof Booking ? $deal->escrowTransaction()->first() : $deal->paymentEntry()->first();

        return [
            'deal' => $deal->fresh()->getAttributes(),
            'shipment' => $deal->shipment()->first()->getAttributes(),
            'escrow' => $escrow?->getAttributes(),
            'balances' => [$this->producerUser->fresh()->balance, $this->faceUser->fresh()->balance],
            'wallet_transactions' => DB::table('wallet_transactions')->count(),
            'financial_events' => DB::table('financial_events')->count(),
        ];
    }
}
