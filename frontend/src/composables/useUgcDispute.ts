import { ref, type Ref } from 'vue'
import { isAxiosError } from 'axios'
import { formatApiError, getApiErrorDetails } from '@/services/errorFormatter'
import {
  ugcDisputeApi,
  type UgcContestPayload,
  type UgcDisputeContext,
  type UgcDisputeResponse,
  type UgcReportPayload,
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

type UgcDisputeOwnerKind = 'booking' | 'candidature'

interface UgcDisputeForm<Payload> {
  isSubmitting: Ref<boolean>
  errors: Ref<UgcContestErrors>
  failure: Ref<string | null>
  submit: (kind: UgcDisputeOwnerKind, ownerId: string, payload: Payload) => Promise<UgcDisputeResult>
}

interface UseUgcDisputeReturn {
  isContesting: Ref<boolean>
  contestErrors: Ref<UgcContestErrors>
  contestFailure: Ref<string | null>
  contest: UgcDisputeForm<UgcContestPayload>['submit']
  isReporting: Ref<boolean>
  reportErrors: Ref<UgcContestErrors>
  reportFailure: Ref<string | null>
  report: UgcDisputeForm<UgcReportPayload>['submit']
  isWithdrawing: Ref<boolean>
  withdrawFailure: Ref<string | null>
  withdraw: (disputeId: string) => Promise<UgcDisputeResult>
}

/** Ouverture d'un litige par l'une des parties : envoi unique, erreurs de saisie à part de la panne. */
function useDisputeForm<Payload>(
  send: (kind: UgcDisputeOwnerKind, ownerId: string, payload: Payload) => Promise<UgcDisputeResponse>,
): UgcDisputeForm<Payload> {
  const isSubmitting = ref(false)
  const errors = ref<UgcContestErrors>({ reason: null, message: null })
  const failure = ref<string | null>(null)

  async function submit(kind: UgcDisputeOwnerKind, ownerId: string, payload: Payload): Promise<UgcDisputeResult> {
    if (isSubmitting.value) return RETRY
    isSubmitting.value = true
    errors.value = { reason: null, message: null }
    failure.value = null

    try {
      return saved(await send(kind, ownerId, payload))
    } catch (error) {
      const details = getApiErrorDetails(error)
      const refused = { reason: details.reason?.[0] ?? null, message: details.message?.[0] ?? null }
      if (refused.reason !== null || refused.message !== null) {
        errors.value = refused
        return RETRY
      }
      return failed(error, failure)
    } finally {
      isSubmitting.value = false
    }
  }

  return { isSubmitting, errors, failure, submit }
}

/**
 * Actions des deux parties sur un litige UGC, pour un booking comme pour une candidature : le
 * Producteur conteste la réception et retire sa contestation, la Face signale un produit non reçu.
 */
export function useUgcDispute(): UseUgcDisputeReturn {
  const contest = useDisputeForm<UgcContestPayload>((...args) => ugcDisputeApi.contest(...args))
  const report = useDisputeForm<UgcReportPayload>((...args) => ugcDisputeApi.report(...args))
  const isWithdrawing = ref(false)
  const withdrawFailure = ref<string | null>(null)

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

  return {
    isContesting: contest.isSubmitting,
    contestErrors: contest.errors,
    contestFailure: contest.failure,
    contest: contest.submit,
    isReporting: report.isSubmitting,
    reportErrors: report.errors,
    reportFailure: report.failure,
    report: report.submit,
    isWithdrawing,
    withdrawFailure,
    withdraw,
  }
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
