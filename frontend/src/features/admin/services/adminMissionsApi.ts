import adminApiClient from './adminApiClient'
import type { PriceProof } from '@/components/ugc/ugc'
import type { UgcNature } from '@/features/booking/types'
import type { PriceReviewStatus } from '@/components/ugc/priceReview'

/**
 * Producer data nested in mission response
 */
export interface AdminMissionProducer {
  id: string
  type: string
  agency_name: string | null
  first_name: string
  last_name: string
  display_name: string
  profile_photo_url: string | null
  thumbnail_url: string | null
}

/**
 * Mission data from admin API
 */
export interface AdminMissionData {
  id: string
  titre: string
  description: string | null
  date_tournage: string | null
  profil_recherche: string | null
  budget: number | null
  date_limite_candidature: string | null
  nombre_faces_voulu: number | null
  type_mission: string | null
  type_mission_label: string | null
  type_mission_autre: string | null
  genre_voulu: string | null
  genre_voulu_label: string | null
  lieu: string | null
  duree: string | null
  status: string
  status_label: string
  /** Vérification du prix par l'admin (#316), et motif d'un refus. */
  price_review_status?: PriceReviewStatus | null
  price_review_note?: string | null
  is_accepting_candidatures: boolean
  candidatures_count: number
  /** Preuve de prix (#315) : régime de la mission, et preuves sur le détail seulement. */
  price_proof_required?: boolean
  price_proofs?: PriceProof[]
  /** Mission UGC (#341) : nature, formule, valeur ; le reste pour une prestation seulement. */
  ugc_nature?: UgcNature | null
  type_compensation?: string | null
  nom_produit?: string | null
  valeur_produit?: number | null
  prestation_description?: string | null
  prestation_location_label?: string | null
  prestation_address?: string | null
  validity_starts_on?: string | null
  validity_ends_on?: string | null
  producer: AdminMissionProducer | null
  created_at: string
  updated_at: string
}

/**
 * Paginated mission list response
 */
export interface AdminMissionListResponse {
  data: AdminMissionData[]
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
  }
}

/**
 * Single mission detail response
 */
export interface AdminMissionDetailResponse {
  data: AdminMissionData
  message: string
}

/**
 * Query params for listing missions
 */
export interface AdminMissionListParams {
  page?: number
  search?: string
  status?: string
  type_mission?: string
}

/**
 * Admin mission management API service (read-only)
 */
export const adminMissionsApi = {
  /**
   * Get paginated list of missions with optional search/filters
   */
  async getMissions(params?: AdminMissionListParams): Promise<AdminMissionListResponse> {
    const response = await adminApiClient.get<AdminMissionListResponse>('/admin/missions', {
      params,
    })
    return response.data
  },

  /**
   * Get a single mission by ID
   */
  async getMission(id: string): Promise<AdminMissionDetailResponse> {
    const response = await adminApiClient.get<AdminMissionDetailResponse>(`/admin/missions/${id}`)
    return response.data
  },
}
