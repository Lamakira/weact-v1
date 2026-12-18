import apiClient, { getCsrfCookie } from '@/services/apiClient'
import type { UgcPreferenceResponse } from '../ugcPreference'
import type {
  FaceProfileResponse,
  FacePhotosResponse,
  FacePhotoResponse,
  PresentationVideoResponse,
  FaceVideoType,
  FaceVideosListResponse,
  FaceVideoUploadResponse,
  FaceVideoDeleteResponse,
  VideoUploadProgress,
  BioLocationResponse,
  PhysicalCharacteristicsResponse,
  PhysicalCharacteristicsPayload,
  CategoryNicheResponse,
  CategoryOption,
  NicheOption,
  ExperienceResponse,
  ExperiencesListResponse,
  ExperienceFormData,
  TarifsResponse,
  TarifsFormData,
  AvailabilityResponse,
  AvailabilityFormData,
  LanguesResponse,
  ProfileCompletionResponse,
  BasicInfoResponse,
  BasicInfoFormData,
  PersonalInfoResponse,
  PersonalInfoFormData,
  FaceSubscriptionPlan,
  SubscriptionStatusResponse,
  SubscriptionInitiatePaymentResponse,
  SubscriptionVerifyPaymentResponse,
  SubscriptionCancelPendingResponse,
  SubscriptionResumePaymentResponse,
} from '../types'
import type {
  PriceValueAnswer,
  ShipmentResponse,
  DeliverableResponse,
  UgcUploadProgress,
  UgcSuspensionStatusResponse,
  UgcSuspensionActionResponse,
} from '@/components/ugc'

/**
 * Délai accordé aux envois vidéo, au lieu des 30 s du client API : une vidéo
 * de plusieurs dizaines de Mo dépasse largement ce délai sur une connexion
 * mobile ordinaire.
 */
const VIDEO_UPLOAD_TIMEOUT_MS = 600_000

/**
 * Face API service
 */
export const faceApi = {
  /**
   * Get the current face profile
   */
  async getProfile(): Promise<FaceProfileResponse> {
    const response = await apiClient.get<FaceProfileResponse>('/face/profile')
    return response.data
  },

  /**
   * Upload a profile photo
   * @param photo The photo file to upload
   */
  async uploadProfilePhoto(photo: File): Promise<FaceProfileResponse> {
    await getCsrfCookie()

    const formData = new FormData()
    formData.append('photo', photo)

    const response = await apiClient.post<FaceProfileResponse>('/face/profile/photo', formData, {
      headers: {
        'Content-Type': 'multipart/form-data',
      },
    })
    return response.data
  },

  /**
   * Delete the profile photo
   */
  async deleteProfilePhoto(): Promise<FaceProfileResponse> {
    await getCsrfCookie()
    const response = await apiClient.delete<FaceProfileResponse>('/face/profile/photo')
    return response.data
  },

  /**
   * Get all album photos
   */
  async getAlbumPhotos(): Promise<FacePhotosResponse> {
    const response = await apiClient.get<FacePhotosResponse>('/face/album')
    return response.data
  },

  /**
   * Add a photo to the album
   * @param photo The photo file to upload
   */
  async addAlbumPhoto(photo: File): Promise<FacePhotoResponse> {
    await getCsrfCookie()

    const formData = new FormData()
    formData.append('photo', photo)

    const response = await apiClient.post<FacePhotoResponse>('/face/album', formData, {
      headers: {
        'Content-Type': 'multipart/form-data',
      },
    })
    return response.data
  },

  /**
   * Delete an album photo
   * @param photoId The ID of the photo to delete
   */
  async deleteAlbumPhoto(photoId: string): Promise<void> {
    await getCsrfCookie()
    await apiClient.delete(`/face/album/${photoId}`)
  },

  /**
   * Reorder album photos
   * @param order Array of photo IDs in the new order
   */
  async reorderAlbumPhotos(order: string[]): Promise<FacePhotosResponse> {
    await getCsrfCookie()
    const response = await apiClient.put<FacePhotosResponse>('/face/album/reorder', { order })
    return response.data
  },

  /**
   * Get the current presentation video info
   */
  async getPresentationVideo(): Promise<PresentationVideoResponse> {
    const response = await apiClient.get<PresentationVideoResponse>('/face/presentation-video')
    return response.data
  },

  /**
   * Upload a presentation video
   * @param video The video file to upload
   * @param onProgress Optional callback for upload progress
   */
  async uploadPresentationVideo(
    video: File,
    onProgress?: (progress: VideoUploadProgress) => void,
  ): Promise<PresentationVideoResponse> {
    await getCsrfCookie()

    const formData = new FormData()
    formData.append('video', video)

    const response = await apiClient.post<PresentationVideoResponse>(
      '/face/presentation-video',
      formData,
      {
        headers: {
          'Content-Type': 'multipart/form-data',
        },
        timeout: VIDEO_UPLOAD_TIMEOUT_MS,
        onUploadProgress: (progressEvent) => {
          if (onProgress && progressEvent.total) {
            onProgress({
              loaded: progressEvent.loaded,
              total: progressEvent.total,
              percentage: Math.round((progressEvent.loaded * 100) / progressEvent.total),
            })
          }
        },
      },
    )
    return response.data
  },

  /**
   * Delete the presentation video
   */
  async deletePresentationVideo(): Promise<{ message: string }> {
    await getCsrfCookie()
    const response = await apiClient.delete<{ message: string }>('/face/presentation-video')
    return response.data
  },

  /**
   * List the authenticated Face's portfolio videos (acting + ugc).
   */
  async listFaceVideos(): Promise<FaceVideosListResponse> {
    const response = await apiClient.get<FaceVideosListResponse>('/face/videos')
    return response.data
  },

  /**
   * Upload a typed portfolio video (acting or ugc).
   */
  async uploadFaceVideo(
    type: FaceVideoType,
    file: File,
    onProgress?: (progress: VideoUploadProgress) => void,
  ): Promise<FaceVideoUploadResponse> {
    await getCsrfCookie()

    const formData = new FormData()
    formData.append('type', type)
    formData.append('video', file)

    const response = await apiClient.post<FaceVideoUploadResponse>('/face/videos', formData, {
      headers: {
        'Content-Type': 'multipart/form-data',
      },
      timeout: VIDEO_UPLOAD_TIMEOUT_MS,
      onUploadProgress: (progressEvent) => {
        if (onProgress && progressEvent.total) {
          onProgress({
            loaded: progressEvent.loaded,
            total: progressEvent.total,
            percentage: Math.round((progressEvent.loaded * 100) / progressEvent.total),
          })
        }
      },
    })
    return response.data
  },

  /**
   * Delete one of the authenticated Face's portfolio videos by uuid.
   */
  async deleteFaceVideo(uuid: string): Promise<FaceVideoDeleteResponse> {
    await getCsrfCookie()
    const response = await apiClient.delete<FaceVideoDeleteResponse>(`/face/videos/${uuid}`)
    return response.data
  },

  /**
   * Get the current bio and location info
   */
  async getBioLocation(): Promise<BioLocationResponse> {
    const response = await apiClient.get<BioLocationResponse>('/face/bio-location')
    return response.data
  },

  /**
   * Update bio and/or location
   * @param data The bio and location data to update
   */
  async updateBioLocation(data: {
    bio?: string | null
    ville?: string | null
    pays?: string | null
  }): Promise<BioLocationResponse> {
    await getCsrfCookie()
    const response = await apiClient.put<BioLocationResponse>('/face/bio-location', data)
    return response.data
  },

  /**
   * Get the current physical characteristics
   */
  async getPhysicalCharacteristics(): Promise<PhysicalCharacteristicsResponse> {
    const response = await apiClient.get<PhysicalCharacteristicsResponse>(
      '/face/physical-characteristics',
    )
    return response.data
  },

  /**
   * Update physical characteristics
   * @param data The physical characteristics data to update
   */
  async updatePhysicalCharacteristics(data: Partial<PhysicalCharacteristicsPayload>): Promise<PhysicalCharacteristicsResponse> {
    await getCsrfCookie()
    const response = await apiClient.put<PhysicalCharacteristicsResponse>(
      '/face/physical-characteristics',
      data,
    )
    return response.data
  },

  /**
   * Get the current category and niche
   */
  async getCategoryNiche(): Promise<CategoryNicheResponse> {
    const response = await apiClient.get<CategoryNicheResponse>('/face/category-niche')
    return response.data
  },

  /**
   * Update categories and/or niches (multi-select arrays)
   * @param data The categories and niches arrays to update
   */
  async updateCategoryNiche(data: {
    categories?: string[] | null
    niches?: string[] | null
  }): Promise<CategoryNicheResponse> {
    await getCsrfCookie()
    const response = await apiClient.put<CategoryNicheResponse>('/face/category-niche', data)
    return response.data
  },

  /**
   * Get category options for dropdown
   */
  async getCategoryOptions(): Promise<{ data: CategoryOption[] }> {
    const response = await apiClient.get<{ data: CategoryOption[] }>('/face/options/categories')
    return response.data
  },

  /**
   * Get niche options for dropdown
   */
  async getNicheOptions(): Promise<{ data: NicheOption[] }> {
    const response = await apiClient.get<{ data: NicheOption[] }>('/face/options/niches')
    return response.data
  },

  /**
   * Get all experiences
   */
  async getExperiences(): Promise<ExperiencesListResponse> {
    const response = await apiClient.get<ExperiencesListResponse>('/face/experiences')
    return response.data
  },

  /**
   * Create a new experience
   * @param data The experience data to create
   */
  async createExperience(data: ExperienceFormData): Promise<ExperienceResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<ExperienceResponse>('/face/experiences', data)
    return response.data
  },

  /**
   * Get a single experience
   * @param id The experience ID
   */
  async getExperience(id: string): Promise<ExperienceResponse> {
    const response = await apiClient.get<ExperienceResponse>(`/face/experiences/${id}`)
    return response.data
  },

  /**
   * Update an experience
   * @param id The experience ID
   * @param data The experience data to update
   */
  async updateExperience(id: string, data: ExperienceFormData): Promise<ExperienceResponse> {
    await getCsrfCookie()
    const response = await apiClient.put<ExperienceResponse>(`/face/experiences/${id}`, data)
    return response.data
  },

  /**
   * Delete an experience
   * @param id The experience ID
   */
  async deleteExperience(id: string): Promise<{ message: string }> {
    await getCsrfCookie()
    const response = await apiClient.delete<{ message: string }>(`/face/experiences/${id}`)
    return response.data
  },

  /**
   * Get the current tarifs
   */
  async getTarifs(): Promise<TarifsResponse> {
    const response = await apiClient.get<TarifsResponse>('/face/tarifs')
    return response.data
  },

  /**
   * Update tarifs
   * @param data The tarifs data to update
   */
  async updateTarifs(data: TarifsFormData): Promise<TarifsResponse> {
    await getCsrfCookie()
    const response = await apiClient.put<TarifsResponse>('/face/tarifs', data)
    return response.data
  },

  /**
   * Get the current availability status
   */
  async getAvailability(): Promise<AvailabilityResponse> {
    const response = await apiClient.get<AvailabilityResponse>('/face/availability')
    return response.data
  },

  /**
   * Update availability status
   * @param data The availability data to update
   */
  async updateAvailability(data: AvailabilityFormData): Promise<AvailabilityResponse> {
    await getCsrfCookie()
    const response = await apiClient.put<AvailabilityResponse>('/face/availability', data)
    return response.data
  },

  /**
   * Préférence « UGC payants uniquement » (palier Pro et Élite)
   */
  async getUgcPreference(): Promise<UgcPreferenceResponse> {
    const response = await apiClient.get<UgcPreferenceResponse>('/face/ugc-preference')
    return response.data
  },

  async updateUgcPreference(ugcPaidOnly: boolean): Promise<UgcPreferenceResponse> {
    await getCsrfCookie()
    const response = await apiClient.put<UgcPreferenceResponse>('/face/ugc-preference', {
      ugc_paid_only: ugcPaidOnly,
    })
    return response.data
  },

  /**
   * Get the current profile completion status
   */
  async getProfileCompletion(): Promise<ProfileCompletionResponse> {
    const response = await apiClient.get<ProfileCompletionResponse>('/face/profile-completion')
    return response.data
  },

  /**
   * Get the current basic info (nom, prenom, username)
   */
  async getBasicInfo(): Promise<BasicInfoResponse> {
    const response = await apiClient.get<BasicInfoResponse>('/face/basic-info')
    return response.data
  },

  /**
   * Update basic info (nom, prenom, username)
   * @param data The basic info data to update
   */
  async updateBasicInfo(data: BasicInfoFormData): Promise<BasicInfoResponse> {
    await getCsrfCookie()
    const response = await apiClient.put<BasicInfoResponse>('/face/basic-info', data)
    return response.data
  },

  /**
   * Get the current langues
   */
  async getLangues(): Promise<LanguesResponse> {
    const response = await apiClient.get<LanguesResponse>('/face/langues')
    return response.data
  },

  /**
   * Update langues
   * @param langues The languages array to save
   */
  async updateLangues(langues: string[] | null): Promise<LanguesResponse> {
    await getCsrfCookie()
    const response = await apiClient.put<LanguesResponse>('/face/langues', { langues })
    return response.data
  },

  /**
   * Get the current personal info (sexe, date_naissance, nationalite, pays)
   */
  async getPersonalInfo(): Promise<PersonalInfoResponse> {
    const response = await apiClient.get<PersonalInfoResponse>('/face/personal-info')
    return response.data
  },

  /**
   * Update personal info (sexe, date_naissance, nationalite, pays)
   * @param data The personal info data to update
   */
  async updatePersonalInfo(data: PersonalInfoFormData): Promise<PersonalInfoResponse> {
    await getCsrfCookie()
    const response = await apiClient.put<PersonalInfoResponse>('/face/personal-info', data)
    return response.data
  },

  /**
   * Get the Face's current subscription status (FP-2.3 tier-aware contract)
   */
  async getSubscriptionStatus(): Promise<SubscriptionStatusResponse> {
    const response = await apiClient.get<SubscriptionStatusResponse>('/face/subscription-status')
    return response.data
  },

  /**
   * Get the Face's UGC soft-suspension status (écran 10A, story 5.2).
   * Server-authoritative + suspension-aware — never the cached capabilities (D-2.2.b).
   */
  async getUgcSuspensionStatus(): Promise<UgcSuspensionStatusResponse> {
    const response = await apiClient.get<UgcSuspensionStatusResponse>('/face/ugc/suspension')
    return response.data
  },

  /**
   * « Terminer en retard » (UGC 5.4) — rouvre le tunnel du deal suspendu pour
   * ré-autoriser l'upload (POST resume, story 5.3). 200 → { message } ; 422 →
   * enveloppe ErrorCodes (window_closed / already_resumed / deal_unavailable / no_active).
   */
  async resumeUgcSuspension(): Promise<UgcSuspensionActionResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<UgcSuspensionActionResponse>('/face/ugc/suspension/resume')
    return response.data
  },

  /**
   * « Faire appel » (UGC 5.4) — ouvre un appel none→pending (POST appeal, story 5.3).
   * 200 → { message } ; 422 → enveloppe (appeal_exists / no_active_suspension).
   */
  async appealUgcSuspension(): Promise<UgcSuspensionActionResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<UgcSuspensionActionResponse>('/face/ugc/suspension/appeal')
    return response.data
  },

  /**
   * Initiate a tiered annual payment via Fedapay hosted checkout (FP-2.5 contract)
   */
  async initiateSubscriptionPayment(
    plan: FaceSubscriptionPlan,
  ): Promise<SubscriptionInitiatePaymentResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<SubscriptionInitiatePaymentResponse>(
      '/face/subscription/initiate-payment',
      { plan },
    )
    return response.data
  },

  /**
   * Verify a pending subscription payment (FP-2.5 polling fallback)
   */
  async verifySubscriptionPayment(): Promise<SubscriptionVerifyPaymentResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<SubscriptionVerifyPaymentResponse>(
      '/face/subscription/verify-payment',
    )
    return response.data
  },

  /**
   * Cancel the Face's own pending subscription payment (FP-2.8.1 contract,
   * surfaced to UI by FP-2.15.1)
   */
  async cancelPendingSubscription(): Promise<SubscriptionCancelPendingResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<SubscriptionCancelPendingResponse>(
      '/face/subscription/cancel-pending',
    )
    return response.data
  },

  /**
   * Resume the Face's existing pending payment by asking the backend to
   * regenerate a fresh Fedapay checkout URL (and auto-reconcile if Fedapay
   * has already approved / declined / canceled / expired the transaction).
   */
  async resumePendingSubscription(): Promise<SubscriptionResumePaymentResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<SubscriptionResumePaymentResponse>(
      '/face/subscription/resume-payment',
    )
    return response.data
  },

  /**
   * « Produit reçu » (UGC 3.4) — confirme la réception du colis d'un deal UGC.
   * Endpoint owner-agnostic (binding Shipment, D-3.3.b). 200 → ShipmentResource
   * à jour (recu_le + unboxing_deadline_at) ; 422 ALREADY_RECEIVED → refetch
   * côté appelant (D-3.4.d).
   *
   * Spec réception : 1-2 photos du produit reçu obligatoires — envoyées en
   * FormData multipart sous `reception_photos[]` (calque createBooking/uploadDeliverable).
   * `value_answer` : réponse à la question de valeur (#317), obligatoire sur un deal du nouveau régime.
   */
  async confirmShipmentReceipt(
    shipmentId: string,
    photos: File[],
    valueAnswer?: PriceValueAnswer,
  ): Promise<ShipmentResponse> {
    await getCsrfCookie()

    const formData = new FormData()
    photos.forEach((photo) => formData.append('reception_photos[]', photo))
    // Question de valeur (#317) : seulement sur un deal du nouveau régime.
    if (valueAnswer) formData.append('value_answer', valueAnswer)

    const response = await apiClient.post<ShipmentResponse>(
      `/face/shipments/${shipmentId}/confirm-receipt`,
      formData,
      {
        headers: {
          'Content-Type': 'multipart/form-data',
        },
      },
    )
    return response.data
  },

  /**
   * Confirmation de passage d'un booking prestation (#320) : 1 ou 2 photos prises sur place, et la
   * question de valeur sur un deal du nouveau régime. Remplace la réception d'un produit.
   */
  async confirmVisit(shipmentId: string, photos: File[], valueAnswer?: PriceValueAnswer): Promise<ShipmentResponse> {
    await getCsrfCookie()

    const formData = new FormData()
    photos.forEach((photo) => formData.append('visit_photos[]', photo))
    if (valueAnswer) formData.append('value_answer', valueAnswer)

    const response = await apiClient.post<ShipmentResponse>(`/face/shipments/${shipmentId}/confirm-visit`, formData, {
      headers: {
        'Content-Type': 'multipart/form-data',
      },
    })
    return response.data
  },

  /**
   * Upload de la vidéo livrable Unboxing (UGC 4.2). Endpoint owner-agnostic
   * (binding Shipment, 4.1). 201 → DeliverableResource (PAS le shipment) :
   * l'appelant refetch le deal pour lire le nouveau tunnel_status (D-4.2.d).
   * 422 ALREADY_UPLOADED / INVALID_STATUS / errors.video.
   */
  async uploadDeliverable(
    shipmentId: string,
    video: File,
    onProgress?: (progress: UgcUploadProgress) => void,
  ): Promise<DeliverableResponse> {
    await getCsrfCookie()

    const formData = new FormData()
    formData.append('video', video)

    const response = await apiClient.post<DeliverableResponse>(
      `/face/shipments/${shipmentId}/deliverables`,
      formData,
      {
        headers: { 'Content-Type': 'multipart/form-data' },
        timeout: VIDEO_UPLOAD_TIMEOUT_MS,
        onUploadProgress: (progressEvent) => {
          if (onProgress && progressEvent.total) {
            onProgress({
              loaded: progressEvent.loaded,
              total: progressEvent.total,
              percentage: Math.round((progressEvent.loaded * 100) / progressEvent.total),
            })
          }
        },
      },
    )
    return response.data
  },
}
