import apiClient, { getCsrfCookie } from '@/services/apiClient'
import type {
  CreateBookingData,
  BookingResponse,
  BookingListResponse,
  BookingFilterStatus,
  BookingListOptions,
  CancellationReasonValue,
  BookingRatingResponse,
} from '../types'
import type { ImageSignature } from '@/features/imageContract/types'
import type { ConfirmShipmentPayload, ShipmentResponse } from '@/components/ugc'

/**
 * Booking API service
 */
export const bookingApi = {
  /**
   * Get paginated list of authenticated user's bookings
   */
  async getBookings(
    page: number = 1,
    status?: BookingFilterStatus,
    options: BookingListOptions = {},
  ): Promise<BookingListResponse> {
    const params = new URLSearchParams()
    params.append('page', String(page))
    if (status) {
      params.append('status', status)
    }
    if (options.sort) {
      params.append('sort', options.sort)
      params.append('direction', options.direction ?? 'asc')
    }
    if (options.perPage) {
      params.append('per_page', String(options.perPage))
    }
    const response = await apiClient.get<BookingListResponse>(`/bookings?${params.toString()}`)
    return response.data
  },

  /**
   * Create a new booking request.
   *
   * Avec des photos produit (spec photos produit), le payload passe en
   * FormData multipart : les champs scalaires deviennent des strings (les
   * FormRequests Laravel valident les strings numériques) et chaque fichier
   * part sous `product_photos[]`. Sans photo, l'envoi JSON reste inchangé.
   */
  async createBooking(data: CreateBookingData): Promise<BookingResponse> {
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
      const response = await apiClient.post<BookingResponse>('/bookings', fields)
      return response.data
    }

    const formData = new FormData()
    Object.entries(scalars).forEach(([key, value]) => {
      if (value !== undefined && value !== null) {
        formData.append(key, String(value))
      }
    })
    // Autorisation d'image : champs imbriqués en notation à crochets (`image_terms[supports][]`).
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

    const response = await apiClient.post<BookingResponse>('/bookings', formData, {
      headers: {
        'Content-Type': 'multipart/form-data',
      },
    })
    return response.data
  },

  /**
   * Fetch a single booking by ID
   */
  async fetchBooking(id: string): Promise<BookingResponse> {
    const response = await apiClient.get<BookingResponse>(`/bookings/${id}`)
    return response.data
  },

  /**
   * Accept a pending booking (Face only).
   * Booking à contrat d'image : `signature` (nom + code reçu par e-mail) est obligatoire.
   */
  async acceptBooking(id: string, signature?: ImageSignature): Promise<BookingResponse> {
    await getCsrfCookie()
    const response = signature
      ? await apiClient.post<BookingResponse>(`/bookings/${id}/accept`, { signature })
      : await apiClient.post<BookingResponse>(`/bookings/${id}/accept`)
    return response.data
  },

  /**
   * Refuse a booking (Face only)
   */
  async refuseBooking(id: string, reason?: string): Promise<BookingResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<BookingResponse>(`/bookings/${id}/refuse`, {
      cancellation_reason: reason || undefined,
    })
    return response.data
  },

  /**
   * Cancel a booking (Producer or Face, depending on status/role)
   */
  async cancelBooking(
    id: string,
    cancellationReason: CancellationReasonValue,
    customReason?: string,
  ): Promise<BookingResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<BookingResponse>(`/bookings/${id}/cancel`, {
      cancellation_reason: cancellationReason,
      custom_cancellation_reason: customReason || undefined,
    })
    return response.data
  },

  /**
   * Confirm booking completion (Face or Producer)
   */
  async confirmBooking(id: string): Promise<BookingResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<BookingResponse>(`/bookings/${id}/confirm`)
    return response.data
  },

  /**
   * Submit a rating for a completed booking.
   */
  async rateBooking(bookingId: string, score: number, comment?: string): Promise<BookingRatingResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<BookingRatingResponse>(`/bookings/${bookingId}/rate`, {
      score,
      comment: comment || undefined,
    })
    return response.data
  },

  /**
   * Report a Face no-show on a paid booking (Producer only)
   */
  async reportNoShow(bookingId: string): Promise<BookingResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<BookingResponse>(`/bookings/${bookingId}/report-no-show`)
    return response.data
  },

  /**
   * Contest a no-show report / late Producer cancellation within the 72 h window (Face only)
   */
  async contestBooking(bookingId: string, message: string): Promise<BookingResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<BookingResponse>(`/bookings/${bookingId}/contest`, { message })
    return response.data
  },

  /**
   * Check Fedapay transaction status and process if approved.
   * Fallback polling when webhook delivery is unreliable (sandbox/ngrok).
   */
  async checkPaymentStatus(id: string): Promise<BookingResponse> {
    const response = await apiClient.get<BookingResponse>(`/bookings/${id}/payment-status`)
    return response.data
  },

  /**
   * Initiate payment for an accepted booking (Producer only).
   * Returns the booking and a FedaPay hosted checkout URL.
   */
  async payBooking(bookingId: string): Promise<BookingResponse & { checkout_url: string }> {
    await getCsrfCookie()
    const response = await apiClient.post<BookingResponse & { checkout_url: string }>(
      `/bookings/${bookingId}/pay`,
    )
    return response.data
  },

  /**
   * Initiate the WeAct commission payment for a pending UGC booking (Producer only).
   * Charges `commission_ugc` only — no escrow. Returns the booking + FedaPay checkout URL.
   */
  async payCommission(bookingId: string): Promise<BookingResponse & { checkout_url: string }> {
    await getCsrfCookie()
    const response = await apiClient.post<BookingResponse & { checkout_url: string }>(
      `/bookings/${bookingId}/pay-commission`,
    )
    return response.data
  },

  /**
   * Poll FedaPay and settle the UGC commission if approved (fallback when the
   * webhook is delayed). Idempotent server-side. Booking settles to `commission_paid`.
   */
  async checkCommissionStatus(
    bookingId: string,
  ): Promise<BookingResponse & { commission_payment_status?: 'paid' | 'pending' | 'failed' | 'credited' }> {
    const response = await apiClient.get<
      BookingResponse & { commission_payment_status?: 'paid' | 'pending' | 'failed' | 'credited' }
    >(`/bookings/${bookingId}/commission-status`)
    return response.data
  },

  /**
   * Confirme l'expédition du produit d'un booking UGC accepté (Producteur, 3.2).
   * 201 → ShipmentResource ; 422 ALREADY_SHIPPED → refetch côté appelant (D-3.2.e).
   */
  async confirmShipment(bookingId: string, payload: ConfirmShipmentPayload): Promise<ShipmentResponse> {
    await getCsrfCookie()
    const response = await apiClient.post<ShipmentResponse>(
      `/producer/bookings/${bookingId}/confirm-shipment`,
      payload,
    )
    return response.data
  },
}
