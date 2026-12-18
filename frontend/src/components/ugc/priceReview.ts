import apiClient, { getCsrfCookie } from '@/services/apiClient'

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

/** Demande retenue : en attente de l'admin ou refusée. Ni paiement, ni Face, ni publication. */
export function isHeldForPriceReview<T extends { price_review_status?: PriceReviewStatus | null }>(
  owner: T | null | undefined,
): owner is T & { price_review_status: 'pending' | 'refused' } {
  const status = owner?.price_review_status
  return status === 'pending' || status === 'refused'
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
  payload.price_proof_files.forEach((file) => formData.append('price_proof_files[]', file))
  payload.price_proof_links.forEach((link) => formData.append('price_proof_links[]', link))

  const url = kind === 'booking' ? `/bookings/${id}/price-review/resubmit` : `/producer/missions/${id}/price-review/resubmit`
  const response = await apiClient.post<{ data: T }>(url, formData, { headers: { 'Content-Type': 'multipart/form-data' } })
  return response.data.data
}
