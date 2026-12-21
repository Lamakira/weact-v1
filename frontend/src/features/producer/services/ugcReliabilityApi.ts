import apiClient, { getCsrfCookie } from '@/services/apiClient'

/** Complément de commission dû après une sous-déclaration prouvée (#318). */
export interface CommissionSupplement {
  id: string
  amount: number
  /** `cancelled` : plus rien à payer ; `refunded` : payé, puis rendu avec la commission du deal (jamais dans `supplements`). */
  status: 'pending' | 'paid' | 'cancelled' | 'refunded'
  paid_at: string | null
  product_name: string | null
  declared_value: number | null
  actual_value: number | null
  /** Null quand la commission du deal a été rendue depuis : elle n'est jamais présentée comme payée. */
  commission_paid: number | null
  commission_due: number | null
  /** Vrai : annulé par un administrateur ; faux : parce que la commission du deal a été rendue. */
  cancelled_by_admin: boolean
}

/**
 * Paiement d'un complément lu au retour de FedaPay. Finaux quand le complément est annulé : `cancelled`
 * (rien d'encaissé) et `cancelled_to_refund` (paiement encaissé, à rendre au Producteur).
 */
export type SupplementPaymentStatus = 'paid' | 'pending' | 'failed' | 'cancelled' | 'cancelled_to_refund'

/** Sanctions de fiabilité du Producteur connecté (maquette P6). */
export interface UgcReliabilityStanding {
  can_create: boolean
  /** Phrase du refus de création d'un UGC, null si rien ne bloque. */
  refusal: string | null
  gaps_in_window: number
  /** Premier écart prouvé des 12 mois : l'avertissement. Null dès que le blocage prend le relais. */
  warning: {
    product_name: string | null
    declared_value: number | null
    actual_value: number | null
    /** Fin de la période où un nouvel écart bloquerait. */
    counts_until: string | null
  } | null
  /** Fin du blocage dû à deux écarts sur 12 mois. */
  blocked_until: string | null
  supplements: CommissionSupplement[]
}

/** Code d'erreur d'une création d'UGC refusée par les sanctions de fiabilité. */
export const UGC_CREATION_BLOCKED = 'UGC_CREATION_BLOCKED'

export const ugcReliabilityApi = {
  async getStanding(): Promise<UgcReliabilityStanding> {
    const response = await apiClient.get<{ data: UgcReliabilityStanding }>('/producer/ugc/reliability')
    return response.data.data
  },

  async paySupplement(id: string): Promise<{ data: CommissionSupplement; checkout_url: string }> {
    await getCsrfCookie()
    const response = await apiClient.post<{ data: CommissionSupplement; checkout_url: string }>(
      `/producer/ugc/commission-supplements/${id}/pay`,
    )
    return response.data
  },

  /** Secours du webhook au retour de FedaPay. */
  async getSupplementStatus(id: string): Promise<{ data: CommissionSupplement; payment_status: SupplementPaymentStatus }> {
    const response = await apiClient.get<{ data: CommissionSupplement; payment_status: SupplementPaymentStatus }>(
      `/producer/ugc/commission-supplements/${id}/status`,
    )
    return response.data
  },
}
