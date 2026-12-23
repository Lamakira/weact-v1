import apiClient, { getCsrfCookie } from '@/services/apiClient'
import type { Deliverable, Shipment } from './ugc'

/**
 * Litige UGC vu par les deux parties d'un deal : bloc `ugc_dispute` du booking et de la
 * candidature (miroir d'UgcDisputeContextResource) et appels des deux parties.
 *
 * Les statuts, types et raisons restent des `string` ouverts quand l'API peut en ajouter : une
 * valeur inconnue s'affiche par son libellé serveur, sans action ni phrase inventée.
 */

export type UgcDisputeParty = 'producer' | 'face'

/** Code `blocked_reason` d'un droit fermé parce qu'un autre litige du deal est ouvert, et sa phrase. */
export const UGC_DISPUTE_ALREADY_OPEN = 'ugc_dispute_already_open'
export const UGC_DISPUTE_ALREADY_OPEN_TEXT =
  "Un litige est déjà ouvert sur ce deal. Vous pourrez en ouvrir un autre une fois qu'il sera tranché ou retiré."

/** Droit de contester la réception. Producteur seulement. */
export interface UgcDisputeContest {
  allowed: boolean
  deadline_at: string | null
  /** window_expired, recorded_by_admin, already_used, deal_ended, not_received_yet, no_product, ugc_dispute_already_open. */
  blocked_reason: string | null
}

/** Droit de signaler un produit non reçu. Face seulement ; clé absente pour le Producteur. */
export interface UgcDisputeReport {
  allowed: boolean
  available_at: string | null
  /** too_early, already_received, already_used, deal_ended, ugc_dispute_already_open. */
  blocked_reason: string | null
}

/** Droit de signaler un produit abîmé ou différent (#314). Face seulement ; null pour le Producteur. */
export interface UgcDisputeDamage {
  allowed: boolean
  /** Fin des 72 h après la réception ; null avant la réception. */
  deadline_at: string | null
  /** no_product (prestation), window_expired, not_received_yet, already_used, deal_ended, ugc_dispute_already_open. */
  blocked_reason: string | null
}

/**
 * Droit d'ouvrir un litige de prestation (#321) : fausse confirmation de passage (Producteur, 72 h
 * après le passage) ou prestation non assurée (Face, jusqu'à 48 h après la période). Null pour
 * l'autre partie et sur un produit.
 */
export interface UgcDisputePrestationRight {
  allowed: boolean
  /** Fin du droit ; null avant le passage (fausse confirmation). */
  deadline_at: string | null
  /** not_a_prestation, not_visited_yet, visit_confirmed, window_expired, already_used, deal_ended, ugc_dispute_already_open. */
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
  /** reception_contested, product_not_received, product_damaged, false_visit_confirmation, prestation_not_provided. */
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
  /**
   * Booking clos par la décision ou le retrait parce que la Face a supprimé son compte : montant
   * crédité au Producteur. Null sinon ; clé absente pour la Face.
   */
  face_gone_refund?: number | null
  /**
   * La Face a supprimé son compte : retirer ce litige clôt le booking et rend ce montant au Producteur.
   * Null quand le retrait ne clôt rien ; clé absente pour la Face.
   */
  withdrawal_refund?: number | null
  /**
   * Prestation non assurée, Face : la période est finie, retirer ce signalement clôt le booking ou la place
   * de mission (#340) et suspend son accès à l'UGC. Clé absente pour le Producteur.
   */
  withdrawal_closes_booking?: boolean
}

export interface UgcDisputeContext {
  contest: UgcDisputeContest | null
  report?: UgcDisputeReport | null
  damage?: UgcDisputeDamage | null
  /** Prestation, Producteur (#321, #340). */
  false_visit?: UgcDisputePrestationRight | null
  /** Prestation, Face (#321, #340). */
  not_provided?: UgcDisputePrestationRight | null
  /** Du plus récent au plus ancien. */
  disputes: UgcDispute[]
  /** Compte de la Face suspendu, par ce deal ou un autre ; absent pour le Producteur. */
  is_suspended?: boolean
}

/** Ce qu'un booking et une candidature ont en commun face à un litige. */
export interface UgcDisputedDeal {
  shipment?: Shipment | null
  deliverables?: Deliverable[]
  ugc_dispute?: UgcDisputeContext | null
}

/** Motifs d'une contestation, dans l'ordre du formulaire (miroir d'UgcDisputeReason). */
export const UGC_DISPUTE_REASONS = [
  { value: 'photos_do_not_show_product', label: 'Les photos ne montrent pas mon produit' },
  { value: 'different_product', label: 'Le produit est différent de celui envoyé' },
  { value: 'other', label: 'Autre' },
] as const

export type UgcDisputeReasonCode = (typeof UGC_DISPUTE_REASONS)[number]['value']

/** Motifs d'un produit abîmé ou différent, dans l'ordre du formulaire (miroir d'UgcDisputeReason::forType). */
export const UGC_DAMAGE_REASONS = [
  { value: 'damaged_product', label: 'Le produit est abîmé' },
  { value: 'not_the_announced_product', label: 'Ce n’est pas le produit annoncé' },
  { value: 'missing_part', label: 'Il manque une partie du produit' },
] as const

export type UgcDamageReasonCode = (typeof UGC_DAMAGE_REASONS)[number]['value']

/**
 * Motifs d'une fausse confirmation de passage (#321). `named` : libellé du formulaire, qui nomme la
 * Face (maquette P4) ; le serveur garde un libellé sans nom, lu aussi par la Face.
 */
export const UGC_FALSE_VISIT_REASONS = [
  { value: 'face_did_not_come', label: 'La Face n’est pas venue', named: (face: string) => `${face} n’est pas venue` },
  { value: 'photos_not_from_us', label: 'Ces photos ne viennent pas de chez nous', named: null },
  { value: 'other', label: 'Autre', named: null },
] as const

/** Les mêmes à domicile, où le Producteur se déplace (miroir de UgcDisputeReason::label). */
export const UGC_FALSE_VISIT_HOME_REASONS = [
  { value: 'face_did_not_come', label: 'Le passage n’a pas eu lieu', named: null },
  { value: 'photos_not_from_us', label: 'Ces photos ne viennent pas de notre prestation', named: null },
  { value: 'other', label: 'Autre', named: null },
] as const

/** Motifs d'une prestation non assurée (#321, maquette F6). */
export const UGC_NOT_PROVIDED_REASONS = [
  { value: 'producer_could_not_receive', label: 'Le Producteur n’a pas pu me recevoir', named: null },
  { value: 'producer_unreachable', label: 'Le Producteur ne répond plus pour fixer un créneau', named: null },
  { value: 'place_closed', label: 'L’établissement était fermé', named: null },
  { value: 'other', label: 'Autre', named: null },
] as const

/** À domicile, aucun établissement à trouver fermé. */
export const UGC_NOT_PROVIDED_HOME_REASONS = [
  { value: 'producer_could_not_receive', label: 'Le Producteur n’est pas venu', named: null },
  { value: 'producer_unreachable', label: 'Le Producteur ne répond plus pour fixer un créneau', named: null },
  { value: 'other', label: 'Autre', named: null },
] as const

export type UgcPrestationDisputeKind = 'false_visit' | 'not_provided'

export interface UgcPrestationDisputePayload {
  reason: string
  message: string
}

/** Photos jointes à un signalement de produit abîmé, comme les photos de réception. */
export const UGC_DAMAGE_PHOTOS_MAX = 2

export interface UgcContestPayload {
  reason: UgcDisputeReasonCode
  message: string
}

export interface UgcReportPayload {
  message: string
}

export interface UgcDamagePayload {
  reason: UgcDamageReasonCode
  message: string
  photos: File[]
}

/** Produit signalé abîmé ou différent par la Face, décision attendue : ses délais sont arrêtés. */
export function isDamageReported(dispute: UgcDispute | null): boolean {
  return dispute?.type === 'product_damaged' && dispute.status === 'open'
}

/** Litige d'une prestation (#321), quel que soit son état. */
export function isPrestationDispute(dispute: UgcDispute | null): boolean {
  return dispute?.type === 'false_visit_confirmation' || dispute?.type === 'prestation_not_provided'
}

/** Prestation signalée non assurée par la Face (#321), décision attendue : son passage ne se confirme plus. */
export function isNotProvidedReported(dispute: UgcDispute | null): boolean {
  return dispute?.type === 'prestation_not_provided' && dispute.status === 'open'
}

/** Produit signalé non reçu par la Face, décision attendue. */
export function isNotReceivedReported(dispute: UgcDispute | null): boolean {
  return dispute?.type === 'product_not_received' && dispute.status === 'open'
}

/** Réception enregistrée par décision de l'administrateur : la Face n'a rien confirmé, il n'y a pas de photo. */
export function isReceptionRecordedByAdmin(context: UgcDisputeContext | null | undefined): boolean {
  return (
    context?.contest?.blocked_reason === 'recorded_by_admin'
    || !!context?.disputes.some(
      (dispute) => dispute.type === 'product_not_received' && dispute.outcome === 'favor_producer',
    )
  )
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

/** Ancre du litige sur la page d'un booking, cible des notifications (miroir d'UgcDisputeNotices). */
export const DISPUTE_ANCHOR = 'litige-ugc'
/** Ancre du litige d'une candidature : une page mission en porte plusieurs. */
const CANDIDATURE_ANCHOR_PREFIX = `${DISPUTE_ANCHOR}-`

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

  /** Retire définitivement sa contestation (Producteur) ou son signalement de produit abîmé (Face). */
  async withdraw(disputeId: string, side: UgcDisputeParty = 'producer'): Promise<UgcDisputeResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<UgcDisputeResponse>(`/${side}/disputes/${disputeId}/withdraw`)
    return response.data
  },

  /** La Face signale un produit abîmé ou différent, avec 1 ou 2 photos. */
  async reportDamage(
    kind: 'booking' | 'candidature',
    ownerId: string,
    payload: UgcDamagePayload,
  ): Promise<UgcDisputeResponse> {
    await getCsrfCookie()
    const path = kind === 'booking' ? 'bookings' : 'candidatures'
    const form = new FormData()
    form.append('reason', payload.reason)
    form.append('message', payload.message)
    payload.photos.forEach((photo) => form.append('damage_photos[]', photo))
    const response = await apiClient.post<UgcDisputeResponse>(`/face/${path}/${ownerId}/disputes/damaged`, form, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })
    return response.data
  },

  /**
   * Litige d'une prestation : fausse confirmation (Producteur) ou prestation non assurée (Face), sur un booking
   * (#321) ou une place de mission (#340).
   */
  async reportPrestation(
    kind: UgcPrestationDisputeKind,
    ownerId: string,
    payload: UgcPrestationDisputePayload,
    owner: 'booking' | 'candidature' = 'booking',
  ): Promise<UgcDisputeResponse> {
    await getCsrfCookie()
    const deal = `${owner === 'booking' ? 'bookings' : 'candidatures'}/${ownerId}`
    const path = kind === 'false_visit'
      ? `/producer/${deal}/disputes/false-visit`
      : `/face/${deal}/disputes/not-provided`
    const response = await apiClient.post<UgcDisputeResponse>(path, payload)
    return response.data
  },

  /** La Face signale un produit non reçu sur un booking ou une candidature (uuid). */
  async report(
    kind: 'booking' | 'candidature',
    ownerId: string,
    payload: UgcReportPayload,
  ): Promise<UgcDisputeResponse> {
    await getCsrfCookie()
    const path = kind === 'booking' ? 'bookings' : 'candidatures'
    const response = await apiClient.post<UgcDisputeResponse>(`/face/${path}/${ownerId}/disputes`, payload)
    return response.data
  },
}
