<?php

declare(strict_types=1);

namespace App\Services\Ugc;

class UgcCommissionService
{
    /**
     * Commission WeAct sur une dotation UGC PRODUIT SEUL : max(plancher, round(valeur * taux)).
     * Assise sur la valeur produit UNIQUEMENT (jamais sur le cash de la rémunération).
     */
    public function compute(int $valeurProduit): int
    {
        $rate = (float) config('ugc.commission_rate');
        $floor = (int) config('ugc.commission_floor');

        return max($floor, (int) round($valeurProduit * $rate));
    }

    /**
     * Montants d'un booking UGC produit seul pour une valeur déclarée : le Producteur paie la seule
     * commission, la Face ne reçoit rien en argent. Seul calcul, à la création comme au renvoi d'une
     * demande retenue par la vérification de prix (#316).
     *
     * @return array{commission_ugc: int, montant_total_producteur: int, montant_face_recoit: int}
     */
    public function productOnlyAmounts(int $valeurProduit): array
    {
        $commission = $this->compute($valeurProduit);

        return [
            'commission_ugc' => $commission,
            'montant_total_producteur' => $commission,
            'montant_face_recoit' => 0,
        ];
    }
}
