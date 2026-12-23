import apiClient from '@/services/apiClient'
import type {
  AcceptCandidatureResult,
  ApplyToMissionData,
  CandidaturePaymentStatusResponse,
  CandidatureResponse,
  CandidatureFilterStatus,
  FaceCandidatureListResponse,
  ProducerCandidatureListResponse,
  CandidateFullProfileResponse,
  ReleaseCandidatureResponse,
  MissionRating,
} from '../types'
import type { ImageSignature } from '@/features/imageContract/types'
import type { ConfirmShipmentPayload, ShipmentResponse } from '@/components/ugc'

/**
 * Candidature API service
 * Endpoints for Face users to manage their candidatures
 */
export const candidatureApi = {
  /**
   * Apply to a mission as a Face
   * @param missionId The mission ID to apply to
   * @param data Optional motivation message
   * @returns Candidature data with success message
   */
  async applyToMission(
    missionId: string,
    data?: ApplyToMissionData,
  ): Promise<CandidatureResponse> {
    const response = await apiClient.post<CandidatureResponse>(
      `/face/missions/${missionId}/apply`,
      data || {},
    )
    return response.data
  },

  /**
   * Get paginated list of Face's candidatures
   * @param page Page number (default 1)
   * @param status Optional status filter
   * @returns Paginated candidatures with mission and producer data
   */
  async getCandidatures(
    page: number = 1,
    status?: CandidatureFilterStatus,
  ): Promise<FaceCandidatureListResponse> {
    const params = new URLSearchParams()
    params.append('page', String(page))
    if (status) {
      params.append('status', status)
    }

    const response = await apiClient.get<FaceCandidatureListResponse>(
      `/face/candidatures?${params.toString()}`,
    )
    return response.data
  },

  /**
   * Get paginated list of candidatures for a Producer's mission
   * @param missionId The mission ID to get candidatures for
   * @param page Page number (default 1)
   * @param status Optional status filter
   * @param candidatureId Candidature to look for : the server answers with its page (page is then ignored)
   * @returns Paginated candidatures with face data
   */
  async getMissionCandidatures(
    missionId: string,
    page: number = 1,
    status?: CandidatureFilterStatus,
    candidatureId?: string,
  ): Promise<ProducerCandidatureListResponse> {
    const params = new URLSearchParams()
    if (candidatureId) params.append('candidature', candidatureId)
    else params.append('page', String(page))
    if (status) {
      params.append('status', status)
    }

    const response = await apiClient.get<ProducerCandidatureListResponse>(
      `/producer/missions/${missionId}/candidatures?${params.toString()}`,
    )
    return response.data
  },

  /**
   * Get candidate's full profile (Producer only)
   * Producers can only view profiles of Faces who applied to their missions
   * @param faceId The Face ID to get profile for
   * @returns Full candidate profile data
   */
  async getCandidateProfile(faceId: string): Promise<CandidateFullProfileResponse> {
    const response = await apiClient.get<CandidateFullProfileResponse>(
      `/producer/candidates/${faceId}`,
    )
    return response.data
  },

  /**
   * Reject a candidature (Producer only)
   * Changes candidature status from "pending" to "rejected"
   * @param candidatureId The candidature ID to reject
   * @returns Updated candidature data with success message
   */
  async rejectCandidature(candidatureId: string): Promise<CandidatureResponse> {
    const response = await apiClient.post<CandidatureResponse>(
      `/producer/candidatures/${candidatureId}/reject`,
    )
    return response.data
  },

  /**
   * Accept a candidature (Producer only — UGC, 8-2/8-3/8-5)
   * Product-only: changes status "pending" → "accepted" (free, no payment).
   * Hybrid (8-5): initiates the FedaPay checkout and surfaces `checkout_url`
   * while the candidature stays "pending" until the webhook/self-heal settles.
   * @param candidatureId The candidature ID to accept
   * @returns Updated candidature data (+ checkout_url for hybrid)
   */
  async acceptCandidature(candidatureId: string): Promise<AcceptCandidatureResult> {
    const response = await apiClient.post<AcceptCandidatureResult>(
      `/producer/candidatures/${candidatureId}/accept`,
    )
    return response.data
  },

  /**
   * Release (unwind) an accepted UGC candidature's slot (Producer — 9-2).
   * Refunds the hybrid escrow (net), cancels the candidature, frees the slot and
   * reopens the mission. Manual lever (the deadline sweep does this after 48h).
   * @param candidatureId The candidature ID to release
   */
  async releaseCandidature(candidatureId: string): Promise<ReleaseCandidatureResponse> {
    const response = await apiClient.post<ReleaseCandidatureResponse>(
      `/producer/candidatures/${candidatureId}/release`,
    )
    return response.data
  },

  /**
   * Poll the self-heal payment status of a hybrid candidature (Producer — 8-5).
   * Re-checks FedaPay actively (resilient to webhook delays) and settles. The
   * overlay polls this until candidature_status === 'accepted' (success) or
   * payment_status === 'failed' (retryable).
   * @param candidatureId The candidature ID to poll
   * @returns Lean payment status payload
   */
  async getCandidaturePaymentStatus(
    candidatureId: string,
  ): Promise<CandidaturePaymentStatusResponse> {
    const response = await apiClient.get<CandidaturePaymentStatusResponse>(
      `/producer/candidatures/${candidatureId}/payment-status`,
    )
    return response.data
  },

  /**
   * Confirme l'expédition vers une Face engagée — candidature confirmée d'une
   * mission UGC (Producteur, 3.2). Un shipment PAR candidature (D-3.1.d).
   */
  async confirmShipment(
    candidatureId: string,
    payload: ConfirmShipmentPayload,
  ): Promise<ShipmentResponse> {
    const response = await apiClient.post<ShipmentResponse>(
      `/producer/candidatures/${candidatureId}/confirm-shipment`,
      payload,
    )
    return response.data
  },

  /**
   * Note une Face après une mission terminée (Producteur, lot C8) — facultatif.
   * Erreurs : RATING_NOT_ALLOWED (403, candidature non terminée), ALREADY_RATED (422).
   */
  async rateCandidature(
    candidatureId: string,
    score: number,
    comment?: string,
  ): Promise<{ data: { score: number; comment: string | null; created_at: string | null }; message: string }> {
    const response = await apiClient.post(`/producer/candidatures/${candidatureId}/rate`, {
      score,
      comment: comment || undefined,
    })
    return response.data
  },

  /**
   * Confirm participation in a mission (Face only)
   * Changes candidature status from "accepted" to "confirmed"
   * @param candidatureId The candidature ID to confirm
   * @param signature Signature du contrat d'image (mission à conditions) ; corps vide sinon
   * @returns Updated candidature data with success message
   */
  async confirmCandidature(candidatureId: string, signature?: ImageSignature): Promise<CandidatureResponse> {
    const url = `/face/candidatures/${candidatureId}/confirm`
    const response = signature
      ? await apiClient.post<CandidatureResponse>(url, { signature })
      : await apiClient.post<CandidatureResponse>(url)
    return response.data
  },

  /**
   * Reconfirm participation on a UGC mission (Face only — 8-2/8-3)
   * Changes candidature status from "accepted" to "confirmed". Separate path
   * from the cash `confirm` which requires a paid MissionPayment.
   * @param candidatureId The candidature ID to reconfirm
   * @param signature Signature du contrat d'image (mission à conditions) ; corps vide sinon
   * @returns Updated candidature data with success message
   */
  async reconfirmCandidature(candidatureId: string, signature?: ImageSignature): Promise<CandidatureResponse> {
    const url = `/face/candidatures/${candidatureId}/reconfirm`
    const response = signature
      ? await apiClient.post<CandidatureResponse>(url, { signature })
      : await apiClient.post<CandidatureResponse>(url)
    return response.data
  },

  /**
   * Cancel a pending candidature (Face only)
   * Changes candidature status from "pending" to "cancelled"
   * @param candidatureId The candidature ID to cancel
   * @returns Success message
   */
  async cancelCandidature(candidatureId: string): Promise<{ message: string }> {
    const response = await apiClient.post<{ message: string }>(
      `/face/candidatures/${candidatureId}/cancel`,
    )
    return response.data
  },

  /**
   * Mission prestation : la Face renonce à sa place confirmée (#337). Refus : `RENOUNCE_TOO_LATE` après le
   * dernier jour, `INVALID_STATUS` sinon (place fermée, passage confirmé, litige ouvert).
   */
  async renouncePlace(candidatureId: string): Promise<{ message: string }> {
    const response = await apiClient.post<{ message: string }>(`/face/candidatures/${candidatureId}/renounce`)
    return response.data
  },

  /**
   * Contest an absence declared by the Producer on a mission (Face only).
   * Window: 72 h after the absence was notified; the endpoint body is empty.
   * @param missionId The mission UUID
   * @param message Explication de la Face (10 à 1000 caractères), lue par l'admin qui tranche
   * @returns Success message
   */
  async contestMissionAbsence(missionId: string, message: string): Promise<{ message: string }> {
    const response = await apiClient.post<{ message: string }>(
      `/face/missions/${missionId}/dispute-attendance`,
      { message },
    )
    return response.data
  },
  /**
   * Noter le producteur à la fin d'une mission (Face uniquement, facultatif, lot C8).
   * @param candidatureId UUID de la candidature terminée
   * @param score Note de 1 à 5
   * @param comment Commentaire facultatif (1000 caractères max)
   */
  async rateProducer(candidatureId: string, score: number, comment?: string): Promise<MissionRating> {
    const response = await apiClient.post<{ data: MissionRating }>(
      `/face/candidatures/${candidatureId}/rate`,
      { score, comment: comment || undefined },
    )
    return response.data.data
  },
}
