import adminApiClient from './adminApiClient'

/**
 * Producer data from admin API
 */
export interface AdminProducerMission {
  id: string
  title: string
  status: string
  status_label: string
  created_at: string
}

export interface AdminProducerData {
  id: string
  type: string
  agency_name: string | null
  first_name: string | null
  last_name: string | null
  display_name: string
  bio: string | null
  /** Admin-only (never exposed to Faces or the public). */
  whatsapp_number?: string | null
  has_whatsapp?: boolean
  profile_photo_url: string | null
  thumbnail_url: string | null
  agency_logo_url: string | null
  agency_logo_thumbnail_url: string | null
  average_rating: number | null
  ratings_count: number
  missions_count?: number
  missions?: AdminProducerMission[]
  created_at: string
  updated_at: string
  email?: string
  is_active?: boolean
  /** Date de suppression du compte, null tant qu'il existe (admin seulement). */
  anonymized_at?: string | null
}

/**
 * Paginated producer list response
 */
export interface AdminProducerListResponse {
  data: AdminProducerData[]
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
  }
}

/**
 * Single producer detail response
 */
export interface AdminProducerDetailResponse {
  data: AdminProducerData
  message: string
}

/**
 * Update producer form data
 */
export interface UpdateAdminProducerForm {
  type?: string
  agency_name?: string | null
  first_name?: string | null
  last_name?: string | null
  bio?: string | null
}

/**
 * Query params for listing producers
 */
export interface AdminProducerListParams {
  page?: number
  search?: string
  type?: string
}

/**
 * Admin producer management API service
 */
export const adminProducersApi = {
  /**
   * Get paginated list of producers with optional search/filters
   */
  async getProducers(params?: AdminProducerListParams): Promise<AdminProducerListResponse> {
    const response = await adminApiClient.get<AdminProducerListResponse>('/admin/producers', {
      params,
    })
    return response.data
  },

  /**
   * Get a single producer by ID
   */
  async getProducer(id: string): Promise<AdminProducerDetailResponse> {
    const response = await adminApiClient.get<AdminProducerDetailResponse>(
      `/admin/producers/${id}`,
    )
    return response.data
  },

  /**
   * Update a producer's admin-editable fields
   */
  async updateProducer(
    id: string,
    data: UpdateAdminProducerForm,
  ): Promise<AdminProducerDetailResponse> {
    const response = await adminApiClient.put<AdminProducerDetailResponse>(
      `/admin/producers/${id}`,
      data,
    )
    return response.data
  },

  /**
   * Toggle a producer's account activation status
   */
  async toggleActive(id: string): Promise<AdminProducerDetailResponse> {
    const response = await adminApiClient.patch<AdminProducerDetailResponse>(
      `/admin/producers/${id}/toggle-active`,
    )
    return response.data
  },

  /**
   * Delete an account: personal data is erased, payments are kept
   */
  async deleteProducer(id: string): Promise<{ message: string; warning: string | null }> {
    const response = await adminApiClient.delete<{ message: string; warning: string | null }>(`/admin/producers/${id}`)
    return response.data
  },
}
