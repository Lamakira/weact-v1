import { ref, type Ref } from 'vue'
import { isAxiosError } from 'axios'
import { bookingApi } from '@/features/booking/services/bookingApi'
import { candidatureApi } from '@/features/candidature/services/candidatureApi'
import { faceApi } from '@/features/face/services/faceApi'
import { getApiErrorMessage } from '@/features/auth/services/authApi'
import type { ConfirmShipmentPayload, PriceValueAnswer, Shipment, ShipmentResponse, UgcDisputeContext } from '@/components/ugc'

export type UgcShipmentOwnerKind = 'booking' | 'candidature'

/** Réception ou passage confirmé : l'envoi à jour, et les droits de litige que cette confirmation change. */
export interface UgcConfirmation {
  shipment: Shipment
  dispute: UgcDisputeContext | null
}

interface UseUgcShipmentReturn {
  isSubmitting: Ref<boolean>
  error: Ref<string | null>
  errorCode: Ref<string | null>
  confirmShipment: (
    kind: UgcShipmentOwnerKind,
    ownerId: string,
    payload: ConfirmShipmentPayload,
  ) => Promise<Shipment | null>
  confirmReceipt: (shipmentId: string, photos: File[], valueAnswer?: PriceValueAnswer | null) => Promise<UgcConfirmation | null>
  confirmVisit: (shipmentId: string, photos: File[], valueAnswer?: PriceValueAnswer | null) => Promise<UgcConfirmation | null>
  clearError: () => void
}

function toConfirmation(response: ShipmentResponse): UgcConfirmation {
  return { shipment: response.data, dispute: response.ugc_dispute ?? null }
}

/**
 * Confirmation d'expédition UGC, dual-owner booking|candidature (3.2).
 * Calque useUgcCommissionPayment (placement) + useBookingActions (erreurs) :
 * le code d'envelope (ALREADY_SHIPPED…) est exposé pour le routing d'erreur.
 */
export function useUgcShipment(): UseUgcShipmentReturn {
  const isSubmitting = ref(false)
  const error = ref<string | null>(null)
  const errorCode = ref<string | null>(null)

  function clearError(): void {
    error.value = null
    errorCode.value = null
  }

  function extractErrorCode(err: unknown): string | null {
    return isAxiosError(err)
      ? (((err.response?.data as { error?: { code?: string } } | undefined)?.error?.code) ?? null)
      : null
  }

  async function confirmShipment(
    kind: UgcShipmentOwnerKind,
    ownerId: string,
    payload: ConfirmShipmentPayload,
  ): Promise<Shipment | null> {
    isSubmitting.value = true
    clearError()

    try {
      const response =
        kind === 'booking'
          ? await bookingApi.confirmShipment(ownerId, payload)
          : await candidatureApi.confirmShipment(ownerId, payload)

      return response.data
    } catch (err) {
      error.value = getApiErrorMessage(err)
      errorCode.value = extractErrorCode(err)
      return null
    } finally {
      isSubmitting.value = false
    }
  }

  /**
   * « Produit reçu » (3.4) — même état isSubmitting/error/errorCode que confirmShipment.
   * Les 1-2 photos de réception (spec réception) sont transmises en FormData par faceApi.
   */
  async function confirmReceipt(
    shipmentId: string,
    photos: File[],
    valueAnswer?: PriceValueAnswer | null,
  ): Promise<UgcConfirmation | null> {
    isSubmitting.value = true
    clearError()

    try {
      const response = valueAnswer
        ? await faceApi.confirmShipmentReceipt(shipmentId, photos, valueAnswer)
        : await faceApi.confirmShipmentReceipt(shipmentId, photos)
      return toConfirmation(response)
    } catch (err) {
      error.value = getApiErrorMessage(err)
      errorCode.value = extractErrorCode(err)
      return null
    } finally {
      isSubmitting.value = false
    }
  }

  /**
   * Confirmation de passage d'une prestation, booking (#320) ou place de mission (#336) — même état que confirmReceipt. Codes
   * d'erreur : VISIT_TOO_EARLY, VISIT_TOO_LATE, ALREADY_VISITED, INVALID_STATUS.
   */
  async function confirmVisit(
    shipmentId: string,
    photos: File[],
    valueAnswer?: PriceValueAnswer | null,
  ): Promise<UgcConfirmation | null> {
    isSubmitting.value = true
    clearError()

    try {
      const response = valueAnswer
        ? await faceApi.confirmVisit(shipmentId, photos, valueAnswer)
        : await faceApi.confirmVisit(shipmentId, photos)
      return toConfirmation(response)
    } catch (err) {
      error.value = getApiErrorMessage(err)
      errorCode.value = extractErrorCode(err)
      return null
    } finally {
      isSubmitting.value = false
    }
  }

  return { isSubmitting, error, errorCode, confirmShipment, confirmReceipt, confirmVisit, clearError }
}
