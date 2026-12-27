<?php

declare(strict_types=1);

namespace Tests\Feature\Ugc\Concerns;

use App\Enums\CandidatureStatus;
use App\Enums\EscrowStatus;
use App\Enums\MissionStatus;
use App\Enums\PrestationLocation;
use App\Enums\UgcNature;
use App\Enums\UgcTunnelStatus;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Mission;
use App\Models\MissionPaymentCandidature;
use App\Models\Producer;

/**
 * Missions UGC dont la contrepartie est une prestation, et leurs places (#332). Écrites en base : les
 * parties sont passées en argument et l'horloge n'est jamais touchée, donc le trait se combine avec
 * BuildsUgcDisputes et BuildsPaidUgcMissions.
 *
 * Deux formules, montants de la spec #330 :
 * - `prestation_only` : valeur 60 000, 3 places, commission de publication 3 000 (5 %), aucune entry ;
 * - `paid_prestation` : rémunération 40 000 par place, 44 000 payés (+ 10 %), 36 000 de séquestre.
 *
 * Période de validité du jeudi 24 décembre 2026 au mardi 5 janvier 2027 (heure du Bénin, UTC+1) : elle
 * finit le 2027-01-05 23:00:00 UTC, et une place sans passage se clôt le 2027-01-07 23:00:00 UTC. Date
 * limite de candidature et dernier jour pour renoncer : 29 décembre 2026 (7 jours avant le 5 janvier).
 */
trait BuildsPrestationPlaces
{
    /**
     * Les deux formules, à passer à makePrestationMission() ou makePrestationPlace().
     *
     * @return array<string, array{0: string}>
     */
    public static function prestationPlaceForms(): array
    {
        return [
            'mission prestation seule' => ['prestation_only'],
            'mission prestation payante' => ['paid_prestation'],
        ];
    }

    /**
     * Mission prestation publiée, sans aucune place.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function makePrestationMission(string $form, Producer $producer, array $overrides = []): Mission
    {
        $formula = match ($form) {
            'prestation_only' => [
                'budget' => 0,
                'type_compensation' => 'product',
                'montant_remuneration' => null,
                'commission_ugc' => 3000,
                'commission_paid_at' => '2026-12-20 10:00:00',
            ],
            'paid_prestation' => [
                'budget' => 40000,
                'type_compensation' => 'hybrid',
                'montant_remuneration' => 40000,
                'commission_ugc' => null,
                'commission_paid_at' => null,
            ],
            default => throw new \InvalidArgumentException("Forme de prestation inconnue : {$form}"),
        };

        return Mission::query()->create([
            'producer_id' => $producer->id,
            'titre' => 'Appel UGC : soin visage éclat',
            'description' => 'Venez vivre le soin et filmez votre passage.',
            'profil_recherche' => 'Créatrices beauté à Cotonou',
            'date_limite_candidature' => '2026-12-29',
            'nombre_faces_voulu' => 3,
            'type_mission' => 'ugc',
            'genre_voulu' => 'tous',
            'status' => MissionStatus::Published,
            'nom_produit' => 'Soin visage éclat 60 min',
            'valeur_produit' => 60000,
            'nombre_videos' => 2,
            'ugc_nature' => UgcNature::Prestation,
            'prestation_description' => 'Nettoyage, gommage, masque et massage du visage.',
            'prestation_location' => PrestationLocation::OnSite,
            // Public : ville et quartier. L'adresse exacte n'est donnée qu'à une Face confirmée.
            'lieu' => 'Haie Vive, Cotonou',
            'prestation_address' => 'Rue 12.104, Haie Vive, Cotonou',
            'validity_starts_on' => '2026-12-24',
            'validity_ends_on' => '2027-01-05',
            ...$formula,
            ...$overrides,
        ]);
    }

    /**
     * Place confirmée de cette mission, en attente de passage : aucune donnée d'expédition. En mission
     * payante, son séquestre de 36 000 est bloqué.
     *
     * @param  array<string, mixed>  $shipment  Colonnes de l'envoi à remplacer (recu_le, tunnel_status…)
     */
    protected function addPrestationPlace(Mission $mission, Face $face, array $shipment = []): Candidature
    {
        $candidature = Candidature::create([
            'face_id' => $face->id,
            'mission_id' => $mission->id,
            'status' => CandidatureStatus::Confirmed,
            'accepted_at' => '2026-12-22 08:00:00',
            'confirmed_at' => '2026-12-22 08:30:00',
        ]);

        if ((int) $mission->montant_remuneration > 0) {
            MissionPaymentCandidature::create([
                'mission_payment_id' => null,
                'candidature_id' => $candidature->id,
                'face_id' => $face->id,
                'montant_face_recoit' => 36000,
                'escrow_status' => EscrowStatus::Locked,
                'locked_at' => '2026-12-22 08:15:00',
                'fedapay_transaction_id' => '88'.$candidature->id,
            ]);
        }

        $candidature->shipment()->create([
            'tunnel_status' => UgcTunnelStatus::AwaitingVisit,
            ...$shipment,
        ]);

        return $candidature->refresh();
    }

    /**
     * Mission prestation publiée et sa première place confirmée, en attente de passage.
     *
     * @param  array<string, mixed>  $shipment  Colonnes de l'envoi à remplacer
     * @param  array<string, mixed>  $mission  Colonnes de la mission à remplacer
     */
    protected function makePrestationPlace(
        string $form,
        Producer $producer,
        Face $face,
        array $shipment = [],
        array $mission = [],
    ): Candidature {
        return $this->addPrestationPlace($this->makePrestationMission($form, $producer, $mission), $face, $shipment);
    }

    /**
     * Même place, passage confirmé (par défaut le 26 décembre 2026 à 09:20 UTC).
     *
     * @param  array<string, mixed>  $shipment
     * @param  array<string, mixed>  $mission
     */
    protected function makeVisitedPrestationPlace(
        string $form,
        Producer $producer,
        Face $face,
        array $shipment = [],
        array $mission = [],
    ): Candidature {
        return $this->makePrestationPlace($form, $producer, $face, [
            'tunnel_status' => UgcTunnelStatus::Received,
            'recu_le' => '2026-12-26 09:20:00',
            ...$shipment,
        ], $mission);
    }
}
