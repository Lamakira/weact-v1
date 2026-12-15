<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc\Concerns;

use App\Enums\CandidatureStatus;
use App\Enums\CompensationType;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Mission;
use App\Models\MissionPaymentCandidature;
use App\Models\Producer;
use App\Models\User;

/**
 * Fixtures des tests de suppression d'une mission UGC par son Producteur : mission publiée avec une
 * place restante, une Face confirmée, et son séquestre hybride verrouillé (part nette : 14 250).
 */
trait BuildsDeletableUgcMissions
{
    protected const ESCROW_NET = 14250;

    protected const REFUSAL = 'Un produit a déjà été envoyé à une Face : cette mission ne peut plus être supprimée. Vous pouvez la clôturer pour ne plus recevoir de candidatures.';

    protected function makeProducerUser(): User
    {
        return User::factory()->create([
            'userable_type' => Producer::class,
            'userable_id' => Producer::factory()->create()->id,
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    protected function makeHybridMission(User $producerUser, array $overrides = []): Mission
    {
        return Mission::query()->create(array_merge([
            'producer_id' => $producerUser->userable_id,
            'titre' => 'Appel UGC',
            'description' => 'Brief',
            'profil_recherche' => 'Créatrices',
            'budget' => 15000,
            'date_limite_candidature' => now()->addWeeks(2),
            'nombre_faces_voulu' => 2,
            'type_mission' => MissionType::Ugc->value,
            'genre_voulu' => 'tous',
            'status' => MissionStatus::Published,
            'type_compensation' => CompensationType::Hybrid->value,
            'nom_produit' => 'Sneakers',
            'valeur_produit' => 50000,
            'nombre_videos' => 3,
            'montant_remuneration' => 15000,
        ], $overrides));
    }

    /** @param  array<string, mixed>  $overrides */
    protected function makeProductOnlyMission(User $producerUser, array $overrides = []): Mission
    {
        return $this->makeHybridMission($producerUser, array_merge([
            'type_compensation' => CompensationType::Product->value,
            'nombre_videos' => 2,
            'montant_remuneration' => null,
            'commission_ugc' => 5000,
            'commission_paid_at' => now()->subDays(3),
        ], $overrides));
    }

    protected function makeConfirmedCandidature(Mission $mission): Candidature
    {
        $face = Face::factory()->create();
        User::factory()->create(['userable_type' => Face::class, 'userable_id' => $face->id]);

        return Candidature::factory()->create([
            'mission_id' => $mission->id,
            'face_id' => $face->id,
            'status' => CandidatureStatus::Confirmed,
        ]);
    }

    protected function lockEscrow(Candidature $candidature): MissionPaymentCandidature
    {
        return MissionPaymentCandidature::query()->create([
            'mission_payment_id' => null,
            'candidature_id' => $candidature->id,
            'face_id' => $candidature->face_id,
            'montant_face_recoit' => self::ESCROW_NET,
            'escrow_status' => EscrowStatus::Locked,
            'locked_at' => now(),
            'fedapay_transaction_id' => '99'.$candidature->id,
        ]);
    }
}
