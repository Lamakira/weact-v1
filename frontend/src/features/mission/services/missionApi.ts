import apiClient, { getCsrfCookie } from '@/services/apiClient'
import type {
  CreateMissionData,
  MissionResponse,
  MissionListParams,
  MissionsListResponse,
  PaginatedMissionsResponse,
  UpdateMissionData,
} from '../types'
import type {
  AttendanceFormResponse,
  ValidateAttendancePayload,
  ValidateAttendanceResponse,
} from '../types/attendance'

interface MissionPaymentData {
  payment_id: number
  montant_total: number
  nombre_faces: number
  checkout_url: string
  status: string
}

interface ConfirmSelectionResponse {
  data: MissionPaymentData
  message: string
}

export interface PaymentStatusData {
  has_payment: boolean
  /**
   * True only when the mission payment is still pending AND a FedaPay
   * transaction id is on file. Drives the SPA's decision to start polling
   * and to render the "Paiement en attente de confirmation..." banner.
   * See FIX-19.3 — Guard false pending payment UI.
   */
  is_trackable: boolean
  payment_id?: number
  status?: string
  paid_at?: string | null
  montant_total?: number
  /** Échéance de paiement de la sélection (ISO 8601) ; null hors paiement en attente. */
  expires_at?: string | null
  mission_status: string
}

export interface CancelSelectionResponse {
  data: { mission_status: string }
  message: string
}

export interface PaymentStatusResponse {
  data: PaymentStatusData
}

/**
 * Mission API service
 */
export const missionApi = {
  /**
   * Get all missions for the authenticated producer
   * @returns List of missions ordered by most recent first
   */
  async getMissions(): Promise<MissionsListResponse> {
    const response = await apiClient.get<MissionsListResponse>('/producer/missions')
    return response.data
  },

  /**
   * Paginated, sortable and filterable list of the producer's missions.
   * Always sends page + per_page: that is what opts in to pagination server-side
   * (without them the endpoint keeps returning the full array).
   */
  async getMissionsPage(params: MissionListParams): Promise<PaginatedMissionsResponse> {
    const query = new URLSearchParams()
    query.append('page', String(params.page))
    query.append('per_page', String(params.perPage))
    if (params.status) {
      query.append('status', params.status)
    }
    if (params.sort) {
      query.append('sort', params.sort)
      query.append('direction', params.direction ?? 'asc')
    }
    const response = await apiClient.get<PaginatedMissionsResponse>(
      `/producer/missions?${query.toString()}`,
    )
    return response.data
  },

  /**
   * Get a mission by ID
   * @param id The mission ID
   */
  async getMission(id: string): Promise<MissionResponse> {
    const response = await apiClient.get<MissionResponse>(`/producer/missions/${id}`)
    return response.data
  },

  /**
   * Create a new mission.
   *
   * Avec des photos produit (spec photos produit), le payload passe en
   * FormData multipart : les champs scalaires deviennent des strings (les
   * FormRequests Laravel valident les strings numériques) et chaque fichier
   * part sous `product_photos[]`. Sans photo, l'envoi JSON reste inchangé.
   */
  async createMission(data: CreateMissionData): Promise<MissionResponse> {
    await getCsrfCookie()

    const { product_photos, price_proof_files, price_proof_links, image_terms, signature, ...scalars } = data
    const fields = {
      ...scalars,
      ...(price_proof_links && price_proof_links.length > 0 ? { price_proof_links } : {}),
      ...(image_terms ? { image_terms } : {}),
      ...(signature ? { signature } : {}),
    }
    const hasFiles = (product_photos?.length ?? 0) > 0 || (price_proof_files?.length ?? 0) > 0
    if (!hasFiles) {
      const response = await apiClient.post<MissionResponse>('/producer/missions', fields)
      return response.data
    }

    const formData = new FormData()
    Object.entries(scalars).forEach(([key, value]) => {
      if (value !== undefined && value !== null) {
        formData.append(key, String(value))
      }
    })
    // Autorisation d'image : champs imbriqués en notation à crochets (`image_terms[supports][]`),
    // jamais passés par String(value) (ils partiraient en `[object Object]`).
    if (image_terms) {
      formData.append('image_terms[finalite]', image_terms.finalite)
      image_terms.supports.forEach((support) => formData.append('image_terms[supports][]', support))
      formData.append('image_terms[territoire]', image_terms.territoire)
      formData.append('image_terms[duree_annees]', String(image_terms.duree_annees))
    }
    if (signature) {
      formData.append('signature[name]', signature.name)
      formData.append('signature[code]', signature.code)
    }
    product_photos?.forEach((file) => formData.append('product_photos[]', file))
    // Preuve de prix (#315) : fichiers et liens en tableaux à crochets.
    price_proof_files?.forEach((file) => formData.append('price_proof_files[]', file))
    price_proof_links?.forEach((link) => formData.append('price_proof_links[]', link))

    const response = await apiClient.post<MissionResponse>('/producer/missions', formData, {
      headers: {
        'Content-Type': 'multipart/form-data',
      },
    })
    return response.data
  },

  /**
   * Update an existing mission
   * @param id The mission ID
   * @param data The mission data to update
   */
  async updateMission(id: string, data: UpdateMissionData): Promise<MissionResponse> {
    await getCsrfCookie()

    const response = await apiClient.put<MissionResponse>(`/producer/missions/${id}`, data)
    return response.data
  },

  /**
   * Delete a mission
   * @param id The mission ID to delete
   */
  async deleteMission(id: string): Promise<{ message: string }> {
    await getCsrfCookie()

    const response = await apiClient.delete<{ message: string }>(`/producer/missions/${id}`)
    return response.data
  },

  /**
   * Close a mission to stop accepting new candidatures
   * @param id The mission ID to close
   */
  async closeMission(id: string): Promise<MissionResponse> {
    await getCsrfCookie()

    const response = await apiClient.post<MissionResponse>(`/producer/missions/${id}/close`)
    return response.data
  },

  /**
   * Reopen a closed mission to accept candidatures again
   * @param id The mission ID to reopen
   */
  async reopenMission(id: string): Promise<MissionResponse> {
    await getCsrfCookie()

    const response = await apiClient.post<MissionResponse>(`/producer/missions/${id}/reopen`)
    return response.data
  },

  /**
   * Add places to a UGC mission (free, reopens it if it was closed)
   * @param id The mission ID
   * @param places Number of places to add (1 to 20)
   */
  async addPlaces(id: string, places: number): Promise<MissionResponse> {
    await getCsrfCookie()

    const response = await apiClient.post<MissionResponse>(`/producer/missions/${id}/add-places`, { places })
    return response.data
  },

  /**
   * Mark a mission as completed
   * @param id The mission ID to complete
   */
  async completeMission(id: string): Promise<MissionResponse> {
    await getCsrfCookie()

    const response = await apiClient.post<MissionResponse>(`/producer/missions/${id}/complete`)
    return response.data
  },

  /**
   * Get the attendance validation form for a mission (FIX-26.7)
   * @param missionUuid The mission UUID
   */
  async getAttendanceForm(missionUuid: string): Promise<AttendanceFormResponse> {
    const response = await apiClient.get<AttendanceFormResponse>(
      `/producer/missions/${missionUuid}/attendance-form`
    )
    return response.data
  },

  /**
   * Submit Producer attendance decisions for a mission (FIX-26.7)
   * @param missionUuid The mission UUID
   * @param payload The entries decisions
   */
  async validateAttendance(
    missionUuid: string,
    payload: ValidateAttendancePayload
  ): Promise<ValidateAttendanceResponse> {
    await getCsrfCookie()

    const response = await apiClient.post<ValidateAttendanceResponse>(
      `/producer/missions/${missionUuid}/validate-attendance`,
      payload
    )
    return response.data
  },

  /**
   * Confirm face selection and initiate payment
   */
  async confirmSelection(missionId: string, candidatureIds: string[]): Promise<ConfirmSelectionResponse> {
    await getCsrfCookie()

    const response = await apiClient.post<ConfirmSelectionResponse>(
      `/producer/missions/${missionId}/confirm-selection`,
      { candidature_ids: candidatureIds }
    )
    return response.data
  },

  /**
   * « Modifier la sélection » : annule le paiement en attente et rouvre la sélection.
   */
  /**
   * Lot B4 : donne une place libérée (Face sélectionnée non confirmée) à une candidature non
   * retenue de la mission. Aucun paiement : l'argent de la place est repris.
   */
  async replaceFreedPlace(missionId: string, candidatureId: string): Promise<{ message: string }> {
    await getCsrfCookie()

    const response = await apiClient.post<{ message: string }>(
      `/producer/missions/${missionId}/freed-places/replace`,
      { candidature_id: candidatureId },
    )
    return response.data
  },

  async cancelSelection(missionId: string): Promise<CancelSelectionResponse> {
    await getCsrfCookie()

    const response = await apiClient.post<CancelSelectionResponse>(
      `/producer/missions/${missionId}/cancel-selection`
    )
    return response.data
  },

  /**
   * Poll payment status for a mission
   */
  async getPaymentStatus(missionId: string): Promise<PaymentStatusResponse> {
    const response = await apiClient.get<PaymentStatusResponse>(
      `/producer/missions/${missionId}/payment-status`
    )
    return response.data
  },

  /**
   * Initiate the WeAct commission payment to publish a UGC mission (Producer only).
   * Charges `commission_ugc` only. Returns the mission + FedaPay checkout URL.
   */
  async payCommission(missionId: string): Promise<MissionResponse & { checkout_url: string }> {
    await getCsrfCookie()

    const response = await apiClient.post<MissionResponse & { checkout_url: string }>(
      `/producer/missions/${missionId}/pay-commission`,
    )
    return response.data
  },

  /**
   * Poll FedaPay and publish the UGC mission if the commission is approved
   * (fallback when the webhook is delayed). Idempotent. Mission settles to `published`.
   */
  async getCommissionStatus(
    missionId: string,
  ): Promise<MissionResponse & { commission_payment_status?: 'paid' | 'pending' | 'failed' }> {
    const response = await apiClient.get<
      MissionResponse & { commission_payment_status?: 'paid' | 'pending' | 'failed' }
    >(`/producer/missions/${missionId}/commission-status`)
    return response.data
  },
}
