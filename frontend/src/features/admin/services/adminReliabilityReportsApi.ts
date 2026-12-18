import adminApiClient, { getCsrfCookie } from './adminApiClient'
import type { PriceProof, ProductPhoto } from '@/components/ugc/ugc'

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

  async decide(id: string, status: ReliabilityReportDecision, note: string): Promise<AdminReliabilityReport> {
    await getCsrfCookie()
    const response = await adminApiClient.post<{ data: AdminReliabilityReport; message: string }>(
      `/admin/ugc/reliability-reports/${id}/decide`,
      { status, note: note === '' ? null : note },
    )
    return response.data.data
  },
}
