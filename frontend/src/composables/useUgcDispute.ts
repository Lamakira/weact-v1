import { ref, type Ref } from 'vue'
import { isAxiosError } from 'axios'
import { formatApiError, getApiErrorDetails } from '@/services/errorFormatter'
import {
  ugcDisputeApi,
  type UgcContestPayload,
  type UgcDisputeContext,
  type UgcDisputeResponse,
} from '@/components/ugc/ugcDispute'

/** Erreurs de saisie renvoyées par le serveur, champ par champ. */
export interface UgcContestErrors {
  reason: string | null
  message: string | null
}

/**
 * - `saved` : enregistré, `context` est le bloc à jour.
 * - `stale` : le litige a changé entre-temps ; `message` dit pourquoi, à l'appelant de recharger.
 * - `retry` : rien n'est enregistré et la saisie est à garder ; l'erreur est dans les refs.
 */
export type UgcDisputeResult =
  | { kind: 'saved'; context: UgcDisputeContext; message: string }
  | { kind: 'stale'; context: UgcDisputeContext | null; message: string }
  | { kind: 'retry' }

const RETRY: UgcDisputeResult = { kind: 'retry' }
/** Refus qui tiennent à l'état du litige ou du deal, pas à la saisie ni au réseau. */
const STALE_STATUSES = [403, 404, 409, 422]

interface UseUgcDisputeReturn {
  isContesting: Ref<boolean>
  contestErrors: Ref<UgcContestErrors>
  contestFailure: Ref<string | null>
  contest: (kind: 'booking' | 'candidature', ownerId: string, payload: UgcContestPayload) => Promise<UgcDisputeResult>
  isWithdrawing: Ref<boolean>
  withdrawFailure: Ref<string | null>
  withdraw: (disputeId: string) => Promise<UgcDisputeResult>
}

/** Actions du Producteur sur un litige UGC, pour un booking comme pour une candidature. */
export function useUgcDispute(): UseUgcDisputeReturn {
  const isContesting = ref(false)
  const contestErrors = ref<UgcContestErrors>({ reason: null, message: null })
  const contestFailure = ref<string | null>(null)
  const isWithdrawing = ref(false)
  const withdrawFailure = ref<string | null>(null)

  async function contest(
    kind: 'booking' | 'candidature',
    ownerId: string,
    payload: UgcContestPayload,
  ): Promise<UgcDisputeResult> {
    if (isContesting.value) return RETRY
    isContesting.value = true
    contestErrors.value = { reason: null, message: null }
    contestFailure.value = null

    try {
      return saved(await ugcDisputeApi.contest(kind, ownerId, payload))
    } catch (error) {
      const details = getApiErrorDetails(error)
      const errors = { reason: details.reason?.[0] ?? null, message: details.message?.[0] ?? null }
      if (errors.reason !== null || errors.message !== null) {
        contestErrors.value = errors
        return RETRY
      }
      return failed(error, contestFailure)
    } finally {
      isContesting.value = false
    }
  }

  async function withdraw(disputeId: string): Promise<UgcDisputeResult> {
    if (isWithdrawing.value) return RETRY
    isWithdrawing.value = true
    withdrawFailure.value = null

    try {
      return saved(await ugcDisputeApi.withdraw(disputeId))
    } catch (error) {
      return failed(error, withdrawFailure)
    } finally {
      isWithdrawing.value = false
    }
  }

  return { isContesting, contestErrors, contestFailure, contest, isWithdrawing, withdrawFailure, withdraw }
}

function saved(response: UgcDisputeResponse): UgcDisputeResult {
  return { kind: 'saved', context: response.data, message: response.message }
}

function failed(error: unknown, failure: Ref<string | null>): UgcDisputeResult {
  const message = formatApiError(error)
  const response = isAxiosError<{ error?: { ugc_dispute?: UgcDisputeContext } }>(error) ? error.response : undefined
  if (response && STALE_STATUSES.includes(response.status)) {
    return { kind: 'stale', context: response.data?.error?.ugc_dispute ?? null, message }
  }
  failure.value = message
  return RETRY
}
