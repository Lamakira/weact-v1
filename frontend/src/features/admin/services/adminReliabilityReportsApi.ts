import adminApiClient, { getCsrfCookie } from './adminApiClient'
import type { PriceProof, ProductPhoto } from '@/components/ugc/ugc'

/** Limites du motif d'annulation d'un complément, comme le serveur. */
export const SUPPLEMENT_NOTE_MIN = 5
export const SUPPLEMENT_NOTE_MAX = 1000

export interface AdminCommissionSupplement {
  id: string
  amount: number
  /** `refunded` : payé, puis rendu au Producteur avec la commission du deal. */
  status: 'pending' | 'paid' | 'cancelled' | 'refunded'
  paid_at: string | null
  cancelled_at: string | null
  refunded_at: string | null
  /** Faux : annulé parce que la commission du deal a été rendue. */
  cancelled_by_admin: boolean
  /** Motif de l'administrateur, jamais montré au Producteur. */
  cancel_note: string | null
  can_cancel: boolean
}

/** Signalement de fiabilité (#317) : une Face a répondu « Non » à la question de valeur. */
export type ReliabilityReportStatus = 'open' | 'proven' | 'not_proven'
export type ReliabilityReportDecision = Exclude<ReliabilityReportStatus, 'open'>

export interface AdminReliabilityReport {
  id: string
  status: ReliabilityReportStatus
  status_label: string
  reported_at: string
  declared_value: number | null
  /** Réponse de la Face, toujours « Non » pour un signalement. */
  answer_label: string
  face: { id: string | null; display_name: string }
  producer: { id: string | null; display_name: string }
  /** Null si le deal a disparu. `commission` : null pour une mission payante (payée par place). */
  deal: {
    kind: 'booking' | 'mission'
    kind_label: string
    id: string | null
    product_name: string | null
    commission: number | null
  } | null
  price_proofs: PriceProof[]
  reception_photos: ProductPhoto[]
  admin_note: string | null
  decided_at: string | null
  decided_by_name: string | null
  /** Valeur réelle constatée par l'admin pour un écart prouvé (#318). */
  actual_value: number | null
  /** Écarts prouvés du Producteur sur les 12 derniers mois (colonne de la liste). */
  gaps_in_window: number
  /** Complément de commission dû après une sous-déclaration prouvée ; annulé si la commission du deal est rendue. */
  supplement: AdminCommissionSupplement | null
  /** Le deal peut devoir un complément : booking UGC produit seul dont la commission est payée. */
  supplement_applies: boolean
  /** Grille de la commission UGC, lue au serveur, pour annoncer le complément avant d'enregistrer. */
  commission_rule: {
    rate: number
    floor: number
    /** Sous ce montant, aucun complément n'est demandé. */
    supplement_min: number
  }
}

export interface AdminReliabilityReportList {
  data: AdminReliabilityReport[]
  meta: { open: number }
}

export const adminReliabilityReportsApi = {
  /** Les ouverts d'abord (plus anciens en premier), puis les derniers classés. */
  async getReports(): Promise<AdminReliabilityReportList> {
    const response = await adminApiClient.get<AdminReliabilityReportList>('/admin/ugc/reliability-reports')
    return { data: response.data.data, meta: response.data.meta }
  },

  /** Compteur du menu, sans charger les signalements. */
  async getOpenCount(): Promise<number> {
    const response = await adminApiClient.get<{ data: { open: number } }>('/admin/ugc/reliability-reports/count')
    return response.data.data.open
  },

  /** `actualValue` : la valeur réelle, exigée pour un écart prouvé (#318), jamais envoyée sinon. */
  async decide(id: string, status: ReliabilityReportDecision, note: string, actualValue: number | null = null): Promise<AdminReliabilityReport> {
    await getCsrfCookie()
    const response = await adminApiClient.post<{ data: AdminReliabilityReport; message: string }>(
      `/admin/ugc/reliability-reports/${id}/decide`,
      { status, note: note === '' ? null : note, ...(status === 'proven' ? { actual_value: actualValue } : {}) },
    )
    return response.data.data
  },

  /** Annule un complément encore à payer. `id` : celui du signalement. */
  async cancelSupplement(id: string, note: string): Promise<AdminReliabilityReport> {
    await getCsrfCookie()
    const response = await adminApiClient.post<{ data: AdminReliabilityReport; message: string }>(
      `/admin/ugc/reliability-reports/${id}/supplement/cancel`,
      { note },
    )
    return response.data.data
  },
}
