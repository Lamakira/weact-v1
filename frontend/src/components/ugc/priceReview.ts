import apiClient, { getCsrfCookie } from '@/services/apiClient'
import { formatApiError, getApiErrorDetails } from '@/services/errorFormatter'

/**
 * Vérification par l'admin d'une demande UGC envoyée sans preuve de prix (#316). Colonne
 * `price_review_status` des bookings et des missions ; null = pas de vérification.
 */
export type PriceReviewStatus = 'pending' | 'approved' | 'refused'

/** Code d'erreur du serveur : commission refusée tant que la demande attend l'admin ou est refusée. */
export const PRICE_REVIEW_PENDING = 'PRICE_REVIEW_PENDING'
/** Code d'erreur du serveur : décision de l'admin sur une demande déjà traitée. */
export const PRICE_REVIEW_ALREADY_DECIDED = 'PRICE_REVIEW_ALREADY_DECIDED'

export const PRICE_REVIEW_LABEL: Record<'pending' | 'refused', string> = {
  pending: 'À vérifier par l’admin',
  refused: 'Refusée',
}

interface PriceReviewOwner {
  /** Statut du booking ou de la mission ; sans lui, seule la vérification compte. */
  status?: string
  price_review_status?: PriceReviewStatus | null
}

/** Statuts d'un booking ou d'une mission pas encore envoyés : close, la demande garde son état de vérification. */
const WAITING_STATUSES = ['pending', 'draft', 'pending_payment']

function isUndecidedOrRefused(status: PriceReviewStatus | null | undefined): status is 'pending' | 'refused' {
  return status === 'pending' || status === 'refused'
}

/** Demande retenue : en attente de l'admin ou refusée. Ni paiement, ni Face, ni publication. */
export function isHeldForPriceReview<T extends PriceReviewOwner>(
  owner: T | null | undefined,
): owner is T & { price_review_status: 'pending' | 'refused' } {
  return isUndecidedOrRefused(owner?.price_review_status)
    && (owner?.status === undefined || WAITING_STATUSES.includes(owner.status))
}

/** Demande close par le temps (booking expiré, mission clôturée) avant d'avoir passé la vérification. */
export function isExpiredPriceReview<T extends PriceReviewOwner>(
  owner: T | null | undefined,
): owner is T & { price_review_status: 'pending' | 'refused' } {
  return isUndecidedOrRefused(owner?.price_review_status) && (owner?.status === 'expired' || owner?.status === 'closed')
}

/** Pourquoi la demande s'est close, vrai quelle que soit la date dépassée. */
export function expiredPriceReviewReason(status: 'pending' | 'refused', noun: 'demande' | 'mission'): string {
  return status === 'pending'
    ? `La vérification de votre ${noun} n'était pas terminée à temps.`
    : `Votre ${noun} refusée n'a pas été corrigée et renvoyée à temps.`
}

/** Refus du renvoi : chaque description à son champ, le reste en bas de la fenêtre. */
export function splitResubmitError(
  error: unknown,
  fallback: string,
): { description: string | null; prestationDescription?: string; failure: string | null } {
  const { description, prestation_description, ...others } = getApiErrorDetails(error)
  const message = description?.[0]
  const prestationDescription = prestation_description?.[0]
  if (!message && !prestationDescription) return { description: null, failure: formatApiError(error, fallback) }
  return { description: message ?? null, prestationDescription, failure: Object.values(others)[0]?.[0] ?? null }
}

export type PriceReviewOwnerKind = 'booking' | 'mission'

/** Action demandée depuis une liste, ouverte sur la page de la demande (`?price_review=…`). */
export type PriceReviewIntent = 'add-proof' | 'resubmit' | 'cancel'

export const PRICE_REVIEW_INTENT_QUERY = 'price_review'

export function priceReviewIntentFrom(value: unknown): PriceReviewIntent | null {
  return value === 'add-proof' || value === 'resubmit' || value === 'cancel' ? value : null
}

export interface PriceReviewResubmitPayload {
  valeur_produit?: number
  description?: string
  /** Mission prestation seulement (#333). */
  prestation_description?: string
  price_proof_files: File[]
  price_proof_links: string[]
}

/**
 * Renvoie une demande corrigée. Avec au moins une preuve, elle part sans l'admin ; sinon elle attend
 * de nouveau sa vérification. Réponse : la ressource booking ou mission à jour.
 */
export async function resubmitPriceReview<T>(kind: PriceReviewOwnerKind, id: string, payload: PriceReviewResubmitPayload): Promise<T> {
  await getCsrfCookie()

  const formData = new FormData()
  if (payload.valeur_produit !== undefined) formData.append('valeur_produit', String(payload.valeur_produit))
  if (payload.description !== undefined) formData.append('description', payload.description)
  if (payload.prestation_description !== undefined) formData.append('prestation_description', payload.prestation_description)
  payload.price_proof_files.forEach((file) => formData.append('price_proof_files[]', file))
  payload.price_proof_links.forEach((link) => formData.append('price_proof_links[]', link))

  const url = kind === 'booking' ? `/bookings/${id}/price-review/resubmit` : `/producer/missions/${id}/price-review/resubmit`
  const response = await apiClient.post<{ data: T }>(url, formData, { headers: { 'Content-Type': 'multipart/form-data' } })
  return response.data.data
}
