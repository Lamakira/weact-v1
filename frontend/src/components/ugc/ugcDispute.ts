import apiClient, { getCsrfCookie } from '@/services/apiClient'

/**
 * Litige UGC vu par les deux parties d'un deal : bloc `ugc_dispute` du booking et de la
 * candidature (miroir d'UgcDisputeContextResource) et appels du Producteur.
 *
 * Les statuts, types et raisons restent des `string` ouverts quand l'API peut en ajouter : une
 * valeur inconnue s'affiche par son libellé serveur, sans action ni phrase inventée.
 */

export type UgcDisputeParty = 'producer' | 'face'

/** Droit de contester la réception. Producteur seulement. */
export interface UgcDisputeContest {
  allowed: boolean
  deadline_at: string | null
  /** window_expired, recorded_by_admin, already_used, deal_ended, not_received_yet. */
  blocked_reason: string | null
}

/** Droit de signaler un produit non reçu. Face seulement ; absent tant que l'API ne l'expose pas. */
export interface UgcDisputeReport {
  allowed: boolean
  available_at: string | null
  /** too_early, already_received, already_used, deal_ended. */
  blocked_reason: string | null
}

/** Bilan d'argent d'un deal clos par litige. Producteur seulement. */
export interface UgcDisputeBalance {
  /** Rendu par la décision (0 compris). */
  refunded: number
  /** Rendu avant elle, par exemple à la suspension de la Face. */
  already_refunded: number
  /** Gardé par WeAct ; null en produit seul. */
  kept: number | null
  /** Payé pour ce deal ; null pour une mission produit seul. */
  paid: number | null
}

/** Place d'une mission après la clôture du deal. Producteur seulement. */
export interface UgcDisputePlace {
  reopened: boolean
  apply_until: string | null
}

export interface UgcDispute {
  id: string
  /** reception_contested, product_not_received. */
  type: string
  type_label: string
  /** open, resolved, withdrawn. */
  status: string
  status_label: string
  opened_by: UgcDisputeParty
  is_author: boolean
  reason: string | null
  reason_label: string
  /** Clé absente pour l'autre partie ; null si le message a été effacé. */
  message?: string | null
  opened_at: string
  withdrawn_at: string | null
  resolved_at: string | null
  /** favor_face, favor_producer. */
  outcome: string | null
  admin_note: string | null
  amounts: UgcDisputeBalance | null
  place: UgcDisputePlace | null
}

export interface UgcDisputeContext {
  contest: UgcDisputeContest | null
  report?: UgcDisputeReport | null
  /** Du plus récent au plus ancien. */
  disputes: UgcDispute[]
}

/** Motifs d'une contestation, dans l'ordre du formulaire (miroir d'UgcDisputeReason). */
export const UGC_DISPUTE_REASONS = [
  { value: 'photos_do_not_show_product', label: 'Les photos ne montrent pas mon produit' },
  { value: 'different_product', label: 'Le produit est différent de celui envoyé' },
  { value: 'other', label: 'Autre' },
] as const

export type UgcDisputeReasonCode = (typeof UGC_DISPUTE_REASONS)[number]['value']

export interface UgcContestPayload {
  reason: UgcDisputeReasonCode
  message: string
}

export interface UgcDisputeResponse {
  data: UgcDisputeContext
  message: string
}

/** Litige à afficher : le plus récent. Un deal n'en a jamais deux ouverts à la fois. */
export function currentDispute(context: UgcDisputeContext | null | undefined): UgcDispute | null {
  return context?.disputes[0] ?? null
}

export function isReceptionContested(dispute: UgcDispute | null): boolean {
  return dispute?.type === 'reception_contested' && dispute.status === 'open'
}

/** Ancre du litige d'une candidature : une page mission en porte plusieurs (miroir d'UgcDisputeNotices). */
const CANDIDATURE_ANCHOR_PREFIX = 'litige-ugc-'

export function candidatureDisputeAnchor(candidatureId: string): string {
  return `${CANDIDATURE_ANCHOR_PREFIX}${candidatureId}`
}

/** Candidature désignée par l'ancre d'une URL ; null pour toute autre ancre. */
export function candidatureIdFromHash(hash: string): string | null {
  const prefix = `#${CANDIDATURE_ANCHOR_PREFIX}`
  return hash.startsWith(prefix) && hash.length > prefix.length ? hash.slice(prefix.length) : null
}

export const ugcDisputeApi = {
  /** Conteste la réception d'un booking ou d'une candidature (uuid). */
  async contest(
    kind: 'booking' | 'candidature',
    ownerId: string,
    payload: UgcContestPayload,
  ): Promise<UgcDisputeResponse> {
    await getCsrfCookie()
    const path = kind === 'booking' ? 'bookings' : 'candidatures'
    const response = await apiClient.post<UgcDisputeResponse>(`/producer/${path}/${ownerId}/disputes`, payload)
    return response.data
  },

  /** Retire définitivement sa contestation. */
  async withdraw(disputeId: string): Promise<UgcDisputeResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<UgcDisputeResponse>(`/producer/disputes/${disputeId}/withdraw`)
    return response.data
  },
}
