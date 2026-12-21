import adminApiClient from './adminApiClient'
import type { FaceSubscriptionTier, FaceVideoView } from '@/features/face/types'

/**
 * Face data from admin API
 */
export interface AdminFacePhoto {
  id: string
  photo_url: string
  thumbnail_url: string
  // Server-side fallback chains (legacy rows / variant job still pending):
  // grid_url → medium → original, large_url → medium → original
  grid_url: string | null
  large_url: string | null
  position: number
}

export interface AdminFaceExperience {
  id: string
  titre: string
  description: string | null
  date_debut: string | null
  date_fin: string | null
  is_ongoing: boolean
  formatted_period: string
}

export interface AdminFaceData {
  id: string
  nom: string
  prenom: string
  username: string
  bio: string | null
  ville: string | null
  pays: string | null
  whatsapp_number: string | null
  categories: Array<{ value: string; label: string }>
  niches: Array<{ value: string; label: string }>
  is_available: boolean
  is_exclusive: boolean
  subscription_tier?: FaceSubscriptionTier
  exclusive_slots_taken?: number
  exclusive_slots_max?: number
  profile_completion_percentage: number
  profile_completion_missing: Array<{ key: string; label: string }>
  profile_completion_is_complete: boolean
  average_rating: number | null
  ratings_count: number | null
  profile_photo_url: string | null
  thumbnail_url: string | null
  presentation_video_url: string | null
  presentation_video_hd_url?: string | null
  presentation_video_thumbnail_url: string | null
  videos?: FaceVideoView[]
  taille: number | null
  poids: number | null
  taille_tshirt: string | null
  taille_veste: string | null
  taille_pantalon: number | null
  pointure: number | null
  tarif_horaire: number | null
  tarif_journalier: number | null
  formatted_tarif_horaire: string | null
  formatted_tarif_journalier: string | null
  formatted_location: string | null
  photos: AdminFacePhoto[]
  experiences: AdminFaceExperience[]
  photos_count: number
  experiences_count: number
  created_at: string
  updated_at: string
  email?: string
  is_active?: boolean
  /** Date de suppression du compte, null tant qu'il existe (admin seulement). */
  anonymized_at?: string | null
}

/**
 * Paginated face list response
 */
interface AdminFaceListResponse {
  data: AdminFaceData[]
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
  }
}

/**
 * Single face detail response
 */
interface AdminFaceDetailResponse {
  data: AdminFaceData
  message: string
}

/**
 * Update face form data
 */
export interface UpdateAdminFaceForm {
  nom?: string
  prenom?: string
  username?: string
  bio?: string | null
  ville?: string | null
  pays?: string | null
  categories?: string[]
  niches?: string[]
  is_available?: boolean
  is_exclusive?: boolean
}

/**
 * Query params for listing faces
 */
export interface AdminFaceListParams {
  page?: number
  search?: string
  category?: string
  is_available?: string
}

/**
 * Admin face management API service
 */
export const adminFacesApi = {
  /**
   * Get paginated list of faces with optional search/filters
   */
  async getFaces(params?: AdminFaceListParams): Promise<AdminFaceListResponse> {
    const response = await adminApiClient.get<AdminFaceListResponse>('/admin/faces', {
      params,
    })
    return response.data
  },

  /**
   * Get a single face by ID
   */
  async getFace(id: string): Promise<AdminFaceDetailResponse> {
    const response = await adminApiClient.get<AdminFaceDetailResponse>(`/admin/faces/${id}`)
    return response.data
  },

  /**
   * Update a face's admin-editable fields
   */
  async updateFace(id: string, data: UpdateAdminFaceForm): Promise<AdminFaceDetailResponse> {
    const response = await adminApiClient.put<AdminFaceDetailResponse>(
      `/admin/faces/${id}`,
      data,
    )
    return response.data
  },

  /**
   * Toggle a face's account activation status
   */
  async toggleActive(id: string): Promise<AdminFaceDetailResponse> {
    const response = await adminApiClient.patch<AdminFaceDetailResponse>(
      `/admin/faces/${id}/toggle-active`,
    )
    return response.data
  },

  /**
   * Delete an account: personal data is erased, payments are kept
   */
  async deleteFace(id: string): Promise<{ message: string; warning: string | null }> {
    const response = await adminApiClient.delete<{ message: string; warning: string | null }>(`/admin/faces/${id}`)
    return response.data
  },
}
