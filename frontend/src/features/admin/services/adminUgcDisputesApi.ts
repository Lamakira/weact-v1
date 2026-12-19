import adminApiClient, { getCsrfCookie } from './adminApiClient'
import type { PriceProof, ProductPhoto } from '@/components/ugc/ugc'
import type { PaginationMeta } from './adminFinanceApi'

export interface AdminUgcDisputeParty {
  id: string | null
  display_name: string
}

export type AdminUgcDisputeIcon = 'check' | 'closed' | 'wallet' | 'fee' | 'person' | 'place' | 'clock' | 'lock'

/** Une ligne « ce qui va se passer » ; `lead` est un début de phrase en gras (un montant). */
export interface AdminUgcDisputeConsequence {
  icon: AdminUgcDisputeIcon
  lead: string | null
  text: string
}

/**
 * Choix offert à l'admin. Textes et montants viennent du serveur : la page les affiche tels
 * quels, sans règle par type de litige.
 */
export interface AdminUgcDisputeOption {
  outcome: string
  title: string
  action_label: string
  /** Vrai : la décision clôt le deal (bouton de confirmation rouge). */
  closes_deal: boolean
  /** Montant rendu par la décision, renvoyé tel quel au serveur à la confirmation. */
  refund_amount: number
  /** Non nul : le serveur refusera ce choix. La raison remplace le bouton. */
  blocked_reason: string | null
  summary: AdminUgcDisputeConsequence[]
  confirm: {
    title: string
    consequences: AdminUgcDisputeConsequence[]
    submit_label: string
    /** Présent quand une partie a supprimé son compte : « Envoyé à Nala Cosmétiques. » */
    note_audience?: string
    /** Présent quand la décision clôt un deal dont une vidéo est validée : elle sera retirée au Producteur. */
    warning?: { title: string; text: string }
  }
}

/** Vidéo du deal, lue par les routes de l'admin : une vidéo retirée au Producteur y reste lisible. */
export interface AdminUgcDisputeVideo {
  id: string
  kind_label: string
  validation_status_label: string
  validated_at: string | null
  /** Retirée au Producteur par un litige qui a clos le deal. */
  withdrawn_at: string | null
  video_url: string
  thumbnail_url: string | null
}

export interface AdminUgcDispute {
  id: string
  type: string
  type_label: string
  status: 'open' | 'resolved' | 'withdrawn'
  status_label: string
  opened_at: string
  opened_by: 'producer' | 'face'
  opened_by_name: string
  reason_label: string
  message: string | null
  /** Vrai quand le texte a été effacé à la suppression du compte de son auteur. */
  message_erased: boolean
  face: AdminUgcDisputeParty
  producer: AdminUgcDisputeParty
  deal: {
    kind: 'booking' | 'mission'
    kind_label: string
    formula_label: string
    /** Fiche admin à ouvrir : le booking, ou la mission d'une candidature. */
    id: string | null
    product_name: string | null
    product_value: number | null
    /** Booking prestation (#321) : pas de colis, une période de validité. Absent des réponses d'avant #321. */
    nature?: 'product' | 'prestation'
    validity_starts_on?: string | null
    validity_ends_on?: string | null
  } | null
  amounts: {
    paid: number | null
    paid_note: string | null
    held: number | null
    held_note: string | null
  } | null
  shipment: {
    /** Null sur une prestation (#321) : rien n'est expédié. */
    transporteur: string | null
    numero_suivi: string | null
    note_envoi: string | null
    shipped_at: string | null
    recu_le: string | null
    step_label: string
    face_deadline_at: string | null
  } | null
  product_photos: ProductPhoto[]
  reception_photos: ProductPhoto[]
  /** Photos d'un produit abîmé ou différent jointes par la Face (#314). Absent des réponses d'avant #314. */
  damage_photos?: ProductPhoto[]
  /** Preuve de prix (#315) du booking, ou de la mission pour une place. */
  price_proofs: PriceProof[]
  /** Absent des réponses d'avant #313. */
  videos?: AdminUgcDisputeVideo[]
  /** Vide dès que le litige n'est plus ouvert. */
  options: AdminUgcDisputeOption[]
  outcome: string | null
  outcome_label: string | null
  admin_note: string | null
  resolved_by_name: string | null
  resolved_at: string | null
  withdrawn_at: string | null
}

/** Ligne de l'historique : litige tranché ou retiré. Parties et formule sont null si le deal a été supprimé. */
export interface AdminUgcDisputeHistoryRow {
  id: string
  type: string
  type_label: string
  deal_kind_label: string | null
  formula_label: string | null
  face: AdminUgcDisputeParty | null
  producer: AdminUgcDisputeParty | null
  status: 'resolved' | 'withdrawn'
  status_label: string
  decision_label: string
  admin_note: string | null
  /** Rendu par la décision ; 0 si elle ne rend rien, et pour un retrait. */
  refunded_amount: number
  closed_at: string | null
  /** Qui a tranché ou retiré ; `name` est null si le compte ou le deal a disparu. */
  closed_by: { role: 'admin' | 'producer' | 'face'; name: string | null }
}

export interface AdminUgcDisputeHistoryPage {
  data: AdminUgcDisputeHistoryRow[]
  meta: PaginationMeta
}

export const adminUgcDisputesApi = {
  /** Litiges tranchés ou retirés, du plus récent au plus ancien, 20 par page. */
  async getHistory(page: number): Promise<AdminUgcDisputeHistoryPage> {
    const response = await adminApiClient.get<AdminUgcDisputeHistoryPage>('/admin/ugc/disputes/history', { params: { page } })
    return { data: response.data.data, meta: response.data.meta }
  },

  /** Litiges ouverts, du plus ancien au plus récent. */
  async getDisputes(): Promise<AdminUgcDispute[]> {
    const response = await adminApiClient.get<{ data: AdminUgcDispute[] }>('/admin/ugc/disputes')
    return response.data.data
  },

  async getOpenCount(): Promise<number> {
    const response = await adminApiClient.get<{ data: { open: number } }>('/admin/ugc/disputes/count')
    return response.data.data.open
  },

  async resolveDispute(id: string, outcome: string, notes: string, expectedRefund: number): Promise<string> {
    await getCsrfCookie()
    const response = await adminApiClient.post<{ data: AdminUgcDispute; message: string }>(
      `/admin/ugc/disputes/${id}/resolve`,
      { outcome, notes, expected_refund: expectedRefund },
    )
    return response.data.message
  },
}
