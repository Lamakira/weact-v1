<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc;

use App\Enums\CandidatureStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ugc\Concerns\BuildsPaidUgcMissions;
use Tests\TestCase;

/** « Libérer la place » : la réponse dit l'argent rendu et gardé, et n'en parle pas quand rien ne bouge. */
class ProducerReleaseMessageTest extends TestCase
{
    use BuildsPaidUgcMissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProducer();
    }

    /** @return array<string, array{0: CandidatureStatus}> */
    public static function places(): array
    {
        return ['acceptée' => [CandidatureStatus::Accepted], 'confirmée' => [CandidatureStatus::Confirmed]];
    }

    #[DataProvider('places')]
    public function test_a_paid_place_says_what_is_credited_and_what_weact_keeps(CandidatureStatus $status): void
    {
        $place = $this->place($this->paidMission(), $status);
        $this->entry($place);

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/release")
            ->assertOk()
            ->assertJsonPath('data.message', "La place a été libérée. 36\u{202F}000\u{00A0}F\u{00A0}CFA ont été crédités sur votre portefeuille. WeAct garde 8\u{202F}000\u{00A0}F\u{00A0}CFA sur les 44\u{202F}000\u{00A0}F\u{00A0}CFA payés.");

        $this->assertSame(36000, $this->balance());
    }

    #[DataProvider('places')]
    public function test_a_product_only_place_says_nothing_about_money(CandidatureStatus $status): void
    {
        $place = $this->place($this->productMission(), $status);

        $this->actingAs($this->producerUser)->postJson("/api/v1/producer/candidatures/{$place->uuid}/release")
            ->assertOk()
            ->assertJsonPath('data.message', 'La place a été libérée.');
    }
}
