import adminApiClient, { getCsrfCookie } from './adminApiClient'
import type { PriceProof } from '@/components/ugc/ugc'
import { businessTodayIso, formatBusinessShortDateTime } from '@/lib/dates'

/**
 * Demandes UGC envoyées sans preuve de prix, à vérifier par l'admin avant le paiement de la
 * commission (#316) : bookings et missions, les plus récentes en premier.
 */
export interface AdminUgcPriceReview {
  id: string
  /** Empreinte de ce que l'admin a lu, renvoyée avec sa décision. */
  version: string
  kind: 'booking' | 'mission'
  nature: 'product' | 'prestation'
  title: string
  product_name: string
  description: string | null
  declared_value: number
  type_compensation: 'product' | 'hybrid' | null
  montant_remuneration: number | null
  commission_ugc: number | null
  producer: { name: string }
  /** Booking seulement. */
  face: { name: string } | null
  /** Mission seulement : nombre de places. */
  places: number | null
  /** Mission seulement : dernier jour de candidature (AAAA-MM-JJ), encore permis. */
  candidature_deadline: string | null
  /** Prestation seulement. */
  prestation: {
    /** Mission : ce que chaque Face reçoit, à côté du texte de l'appel (`description`). */
    description?: string | null
    location: string | null
    location_label: string | null
    address: string | null
    validity_starts_on: string | null
    validity_ends_on: string | null
  } | null
  price_proofs: PriceProof[]
  price_review_status: 'pending' | 'approved' | 'refused' | null
  submitted_at: string | null
  created_at: string | null
  acceptance_window_days: number
  /** Booking validé : heures laissées au Producteur pour régler la commission. */
  payment_window_hours: number
  /** Écarts prouvés du Producteur sur 12 mois (signalements de fiabilité). */
  proven_gaps: number
}

/** Code d'erreur du serveur (409) : la demande a changé depuis son affichage. */
export const PRICE_REVIEW_STALE = 'PRICE_REVIEW_STALE'

/** Limite du motif de refus, comme le serveur (RefuseUgcPriceReviewRequest::NOTE_MAX). */
export const PRICE_REVIEW_NOTE_MAX = 1000

function path(review: Pick<AdminUgcPriceReview, 'id' | 'kind'>, action: 'approve' | 'refuse'): string {
  return `/admin/ugc/price-reviews/${review.kind === 'booking' ? 'bookings' : 'missions'}/${review.id}/${action}`
}

export const adminUgcPriceReviewsApi = {
  async getReviews(): Promise<AdminUgcPriceReview[]> {
    const response = await adminApiClient.get<{ data: AdminUgcPriceReview[] }>('/admin/ugc/price-reviews')
    return response.data.data
  },

  /** Compteur du menu, sans charger les demandes. */
  async getOpenCount(): Promise<number> {
    const response = await adminApiClient.get<{ data: { open: number } }>('/admin/ugc/price-reviews/count')
    return response.data.data.open
  },

  /** La version affichée part avec la décision : demande changée entre-temps, le serveur refuse (PRICE_REVIEW_STALE). */
  async approve(review: Pick<AdminUgcPriceReview, 'id' | 'kind' | 'version'>): Promise<string> {
    await getCsrfCookie()
    const response = await adminApiClient.post<{ message: string }>(path(review, 'approve'), { version: review.version })
    return response.data.message
  },

  async refuse(review: Pick<AdminUgcPriceReview, 'id' | 'kind' | 'version'>, note: string): Promise<string> {
    await getCsrfCookie()
    const response = await adminApiClient.post<{ message: string }>(path(review, 'refuse'), { version: review.version, note })
    return response.data.message
  },
}

/** « Il y a 2 h », « Hier à 18:40 », sinon « 21 décembre à 10:20 », à l'heure du Bénin. */
export function formatSubmittedAt(iso: string, now: Date = new Date()): string {
  const minutes = Math.floor((now.getTime() - new Date(iso).getTime()) / 60000)
  const day = businessTodayIso(new Date(iso))
  const today = businessTodayIso(now)
  const yesterday = businessTodayIso(new Date(now.getTime() - 24 * 60 * 60 * 1000))

  if (minutes < 1) return 'À l’instant'
  if (minutes < 60) return `Il y a ${minutes}\u00A0min`
  if (day === today) return `Il y a ${Math.floor(minutes / 60)}\u00A0h`
  const time = formatBusinessShortDateTime(iso)
  if (day === yesterday) return `Hier à ${time.split(' à ')[1]}`
  return time
}
