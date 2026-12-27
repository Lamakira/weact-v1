import { computed, onDeactivated, onUnmounted, ref, type ComputedRef, type Ref } from 'vue'
import { useRoute, useRouter, type LocationQuery } from 'vue-router'
import { bookingApi } from '@/features/booking/services/bookingApi'
import { BookingStatus } from '@/features/booking/types'
import { missionApi } from '@/features/mission/services/missionApi'
import { MissionStatus } from '@/features/mission/types'
import { candidatureApi } from '@/features/candidature/services/candidatureApi'
import { ugcReliabilityApi } from '@/features/producer/services/ugcReliabilityApi'
import { faceApi } from '@/features/face/services/faceApi'
import { useSubscriptionStatus } from '@/features/face/composables/useSubscriptionStatus'
import {
  clearSubscriptionPaymentSnapshot,
  readSubscriptionPaymentSnapshot,
} from '@/features/face/services/subscriptionPaymentSnapshot'
import { useToast } from '@/composables/useToast'
import {
  captureAnalyticsEvent,
  type AnalyticsPaymentProps,
  type AnalyticsPaymentType,
} from '@/lib/analytics'

const POLL_INTERVAL_MS = 5000
const POLL_TIMEOUT_MS = 120000
// First check is immediate, then one per interval until the timeout is reached.
const MAX_CHECKS = POLL_TIMEOUT_MS / POLL_INTERVAL_MS + 1

/** Query keys owned by the return flow — removed from the URL once it is over. */
const RETURN_QUERY_KEYS = [
  'payment_return',
  'mission',
  'candidature',
  'supplement',
  'fedapay_status',
  'fedapay_reason',
] as const

export const PAYMENT_RETURN_KINDS = [
  'booking',
  'booking_commission',
  'mission_commission',
  'candidature_escrow',
  'mission_selection',
  'subscription',
  'commission_supplement',
] as const

export type PaymentReturnKind = (typeof PAYMENT_RETURN_KINDS)[number]
/** Failure reasons FedaPay can report (whitelisted by the backend). Display only. */
export type PaymentReturnFailureReason = 'insufficient_funds'
/** Nothing is due any more (cancelled supplement): nothing collected, or a payment to give back. */
export type PaymentReturnCancelled = 'cancelled' | 'cancelled_to_refund'
export type PaymentReturnState = 'idle' | 'verifying' | 'confirmed' | 'failed' | 'timeout' | PaymentReturnCancelled
type CheckOutcome = 'settled' | 'failed' | 'pending' | PaymentReturnCancelled

function isCancelledOutcome(outcome: CheckOutcome): outcome is PaymentReturnCancelled {
  return outcome === 'cancelled' || outcome === 'cancelled_to_refund'
}

export interface PaymentReturnIds {
  bookingId?: string | null
  missionId?: string | null
  candidatureId?: string | null
  /** Complément de commission (#318), lu dans `?supplement=`. */
  supplementId?: string | null
}

export interface UsePaymentReturnOptions {
  /** Kinds this page is a destination for; any other `payment_return` is ignored. */
  kinds: PaymentReturnKind[]
  /** Ids known by the page (route params). `?mission=` / `?candidature=` override them. */
  ids?: () => PaymentReturnIds
  /** Called after a confirmed payment, before the success toast (refetch page data). */
  onConfirmed?: (kind: PaymentReturnKind) => void | Promise<void>
  /**
   * Called once the check is over, whatever the outcome (after the URL cleanup): lets
   * the page re-enable its own pending-state evaluation (a late webhook still updates it).
   */
  onFinished?: (kind: PaymentReturnKind, outcome: 'confirmed' | 'failed' | 'timeout' | PaymentReturnCancelled) => void
  /** « Réessayer le paiement » — restarts the payment for this kind. */
  onRetry?: (kind: PaymentReturnKind, ids: PaymentReturnIds) => void
}

interface UsePaymentReturnReturn {
  state: Ref<PaymentReturnState>
  kind: Ref<PaymentReturnKind | null>
  /** Why the payment failed, when FedaPay said so (display only, never changes the outcome). */
  failureReason: Ref<PaymentReturnFailureReason | null>
  /** Complément annulé par un administrateur, et non par le remboursement de la commission (texte seul). */
  cancelledByAdmin: Ref<boolean>
  isVerifying: ComputedRef<boolean>
  /** True when the current URL carries a `payment_return` this page handles. */
  hasPendingReturn: ComputedRef<boolean>
  start: () => Promise<boolean>
  retry: () => void
  dismiss: () => void
}

export const PAYMENT_RETURN_MESSAGES = {
  verifying: 'Vérification de votre paiement…',
  timeout:
    'Votre paiement est en cours de confirmation. Vous serez notifié dès qu\'il est validé.',
  failed: 'Paiement annulé ou refusé. Vous pouvez réessayer.',
  failedInsufficientFunds:
    'Paiement refusé : solde insuffisant sur votre compte Mobile Money. Rechargez-le, puis réessayez.',
  cancelled: "Ce complément de commission est annulé\u00A0: vous n'avez rien à payer.",
  cancelled_to_refund:
    'Ce complément de commission est annulé. Votre paiement a été reçu\u00A0: il vous sera rendu.',
  cancelledByAdmin: {
    cancelled: "Ce complément a été annulé par un administrateur. Vous n'avez rien à payer.",
    cancelled_to_refund:
      'Ce complément a été annulé par un administrateur. Votre paiement a été reçu\u00A0: il vous sera rendu.',
  },
} as const

const SUCCESS_MESSAGES: Record<PaymentReturnKind, string> = {
  booking: 'Paiement confirmé. Votre booking est payé.',
  booking_commission: 'Paiement confirmé. La Face va recevoir votre demande.',
  mission_commission: 'Commission payée. Votre mission est publiée.',
  candidature_escrow: 'Paiement confirmé. La candidature est acceptée.',
  mission_selection: 'Paiement confirmé. Votre sélection est validée.',
  subscription: 'Votre abonnement est activé.',
  commission_supplement: 'Complément de commission payé.',
}

const ANALYTICS_PAYMENT_TYPES: Record<PaymentReturnKind, AnalyticsPaymentType> = {
  booking: 'booking',
  booking_commission: 'commission_booking',
  mission_commission: 'commission_mission',
  candidature_escrow: 'sequestre_candidature',
  mission_selection: 'selection_mission',
  subscription: 'abonnement',
  commission_supplement: 'complement_commission',
}

const LATE_CREDIT_MESSAGE =
  "Paiement reçu après l'expiration de votre demande : le montant a été crédité sur votre portefeuille WeAct."

const BOOKING_DEAD_STATUSES: string[] = [
  BookingStatus.REFUSED,
  BookingStatus.EXPIRED,
  BookingStatus.CANCELLED_BY_PRODUCER,
  BookingStatus.CANCELLED_BY_FACE,
]

function firstString(value: LocationQuery[string] | undefined): string | null {
  const v = Array.isArray(value) ? value[0] : value
  return typeof v === 'string' && v !== '' ? v : null
}

/**
 * Handles the browser coming back from a same-tab FedaPay checkout.
 *
 * The backend return handler routes to the initiating page with
 * `?payment_return=<kind>` (+ ids). On mount the page calls `start()`: it polls
 * the endpoint matching the kind every 5 s for up to 120 s (the endpoints
 * self-heal against FedaPay, so a late webhook does not matter), then toasts /
 * surfaces the failure / reports a non-error timeout, and finally strips the
 * return keys from the URL so a reload does not re-run the verification.
 * The only FedaPay-originated values read are `fedapay_status` and `fedapay_reason`
 * (whitelisted by the backend), used purely as display hints (fail fast on
 * canceled/declined, say why when it was an insufficient balance); the
 * payment state itself is only ever decided by the server endpoints.
 */
export function usePaymentReturn(options: UsePaymentReturnOptions): UsePaymentReturnReturn {
  const route = useRoute()
  const router = useRouter()
  const toast = useToast()
  const subscriptionStatus = options.kinds.includes('subscription')
    ? useSubscriptionStatus()
    : null

  const state = ref<PaymentReturnState>('idle')
  const kind = ref<PaymentReturnKind | null>(null)
  const failureReason = ref<PaymentReturnFailureReason | null>(null)
  const cancelledByAdmin = ref(false)

  let timer: ReturnType<typeof setTimeout> | null = null
  let cancelled = false
  let lastIds: PaymentReturnIds = {}
  let startPath: string | undefined
  let lateCredit = false

  const isVerifying = computed(() => state.value === 'verifying')

  function requestedKind(): PaymentReturnKind | null {
    const raw = firstString(route.query.payment_return)
    if (!raw) return null
    const candidate = raw as PaymentReturnKind
    return options.kinds.includes(candidate) ? candidate : null
  }

  const hasPendingReturn = computed(() => requestedKind() !== null)

  function resolveIds(): PaymentReturnIds {
    const base = options.ids?.() ?? {}
    return {
      bookingId: base.bookingId ?? null,
      missionId: firstString(route.query.mission) ?? base.missionId ?? null,
      candidatureId: firstString(route.query.candidature) ?? base.candidatureId ?? null,
      supplementId: firstString(route.query.supplement) ?? base.supplementId ?? null,
    }
  }

  async function check(k: PaymentReturnKind, ids: PaymentReturnIds): Promise<CheckOutcome> {
    switch (k) {
      case 'booking': {
        const { data } = await bookingApi.checkPaymentStatus(ids.bookingId as string)
        if (data.status === BookingStatus.ACCEPTED) return 'pending'
        return BOOKING_DEAD_STATUSES.includes(data.status) ? 'failed' : 'settled'
      }
      case 'booking_commission': {
        const { data, commission_payment_status } = await bookingApi.checkCommissionStatus(
          ids.bookingId as string,
        )
        if (data.status === BookingStatus.COMMISSION_PAID) return 'settled'
        // Paiement approuvé après l'expiration de la demande : crédité sur le wallet.
        if (commission_payment_status === 'credited') {
          lateCredit = true
          return 'settled'
        }
        if (commission_payment_status === 'failed') return 'failed'
        if (BOOKING_DEAD_STATUSES.includes(data.status)) return 'failed'
        return data.status === BookingStatus.PENDING ? 'pending' : 'settled'
      }
      case 'mission_commission': {
        const { data, commission_payment_status } = await missionApi.getCommissionStatus(
          ids.missionId as string,
        )
        if (data.status === MissionStatus.PUBLISHED) return 'settled'
        if (commission_payment_status === 'failed') return 'failed'
        return 'pending'
      }
      case 'candidature_escrow': {
        const res = await candidatureApi.getCandidaturePaymentStatus(ids.candidatureId as string)
        if (res.data.candidature_status === 'accepted' || res.data.payment_status === 'paid') {
          return 'settled'
        }
        // Webhook already resolved the failure (entry removed) or provider terminal status.
        if (res.data.payment_status === 'failed' || !res.data.is_trackable) return 'failed'
        return 'pending'
      }
      case 'mission_selection': {
        const { data } = await missionApi.getPaymentStatus(ids.missionId as string)
        if (data.status === 'paid') return 'settled'
        if (data.status === 'failed' || data.status === 'refunded') return 'failed'
        if (!data.has_payment || !data.is_trackable) return 'failed'
        return 'pending'
      }
      case 'commission_supplement': {
        const { data, payment_status } = await ugcReliabilityApi.getSupplementStatus(ids.supplementId as string)
        // Rendu avec la commission du deal : il a été payé avant, le paiement est réglé.
        if (data.status === 'paid' || data.status === 'refunded') return 'settled'
        cancelledByAdmin.value = data.cancelled_by_admin
        // Commission du deal rendue ou annulation par un administrateur : le complément n'est plus dû, l'état est final.
        if (payment_status === 'cancelled' || payment_status === 'cancelled_to_refund') return payment_status
        return payment_status === 'failed' ? 'failed' : 'pending'
      }
      case 'subscription': {
        const verify = await faceApi.verifySubscriptionPayment()
        await subscriptionStatus?.refreshStatus()
        if (verify.data.status === 'failed') return 'failed'

        const current = subscriptionStatus?.current.value
        if (current?.status === 'failed') return 'failed'

        const snapshot = readSubscriptionPaymentSnapshot()
        if (snapshot === null) {
          // No pre-redirect snapshot (storage cleared / other device): trust only
          // verify-payment's own answer about the row it just processed.
          return verify.data.status === 'active' ? 'settled' : 'pending'
        }

        // The status endpoint reports the OLD active row for a renewal/upgrade whose
        // payment failed: only a change vs the snapshot proves the activation.
        if (current?.status !== 'active') return 'pending'
        const expiresMovedForward =
          current.expires_at !== null &&
          (snapshot.expires_at === null ||
            new Date(current.expires_at).getTime() > new Date(snapshot.expires_at).getTime())
        return current.tier !== snapshot.tier || expiresMovedForward ? 'settled' : 'pending'
      }
    }
  }

  function clearTimer(): void {
    if (timer !== null) {
      clearTimeout(timer)
      timer = null
    }
  }

  async function cleanUrl(startPath: string | undefined): Promise<void> {
    // Only strip the params while still on the route that started the check
    // (keep-alive / navigation must never get another route's query replaced).
    if (route.path !== startPath) return
    const query = { ...route.query }
    for (const key of RETURN_QUERY_KEYS) delete query[key]
    await router.replace({ query })
  }

  async function finish(k: PaymentReturnKind, outcome: PaymentReturnState): Promise<void> {
    clearTimer()
    state.value = outcome
    if (k === 'subscription') clearSubscriptionPaymentSnapshot()
    if (outcome === 'confirmed') {
      const analytics: AnalyticsPaymentProps = { type: ANALYTICS_PAYMENT_TYPES[k] }
      if (k === 'subscription') {
        const tier = subscriptionStatus?.current.value?.tier
        if (tier === 'starter' || tier === 'pro' || tier === 'elite') analytics.palier = tier
      }
      captureAnalyticsEvent('paiement_confirme', analytics)
      try {
        await options.onConfirmed?.(k)
      } catch {
        // The payment IS confirmed — a failed refetch must not turn it into an error.
      }
      if (cancelled) return
      if (k === 'booking_commission' && lateCredit) {
        toast.info(LATE_CREDIT_MESSAGE)
      } else {
        toast.success(SUCCESS_MESSAGES[k])
      }
    }
    await cleanUrl(startPath)
    options.onFinished?.(k, outcome as 'confirmed' | 'failed' | 'timeout' | PaymentReturnCancelled)
  }

  async function runCheck(k: PaymentReturnKind, ids: PaymentReturnIds, attempt: number): Promise<void> {
    if (cancelled) return
    let outcome: CheckOutcome = 'pending'
    try {
      outcome = await check(k, ids)
    } catch {
      // Transient error: keep polling.
    }
    if (cancelled) return

    if (outcome === 'settled') return finish(k, 'confirmed')
    if (outcome === 'failed' || isCancelledOutcome(outcome)) return finish(k, outcome)
    if (attempt >= MAX_CHECKS) return finish(k, 'timeout')

    timer = setTimeout(() => {
      void runCheck(k, ids, attempt + 1)
    }, POLL_INTERVAL_MS)
  }

  async function start(): Promise<boolean> {
    const k = requestedKind()
    if (!k) return false
    if (state.value === 'verifying') return true

    cancelled = false
    kind.value = k
    failureReason.value =
      firstString(route.query.fedapay_reason) === 'insufficient_funds' ? 'insufficient_funds' : null
    lateCredit = false
    lastIds = resolveIds()
    startPath = route.path
    // Display hint only (never a state change): FedaPay says the user cancelled or was
    // declined. The server is still asked ONCE (a crafted link must not show a false
    // failure, and the self-heal endpoints also clean the server side up): settled →
    // success, nothing due any more → said so, anything else → failure right away instead of polling to the timeout.
    // `approved` / absent / unknown keep the normal polling.
    const hint = firstString(route.query.fedapay_status)
    state.value = 'verifying'
    if (hint === 'canceled' || hint === 'declined') {
      let outcome: CheckOutcome = 'failed'
      try {
        outcome = await check(k, lastIds)
      } catch {
        // Unreachable server: trust the hint for display only.
      }
      if (cancelled) return true
      await finish(k, outcome === 'settled' ? 'confirmed' : isCancelledOutcome(outcome) ? outcome : 'failed')
      return true
    }
    await runCheck(k, lastIds, 1)
    return true
  }

  function dismiss(): void {
    clearTimer()
    state.value = 'idle'
    failureReason.value = null
  }

  function retry(): void {
    const k = kind.value
    state.value = 'idle'
    failureReason.value = null
    if (k) options.onRetry?.(k, lastIds)
  }

  onUnmounted(() => {
    cancelled = true
    clearTimer()
  })

  // Under <keep-alive> the page survives a navigation: stop polling when it is
  // deactivated (a late webhook still finishes the payment server-side).
  onDeactivated(() => {
    cancelled = true
    clearTimer()
    if (state.value === 'verifying') state.value = 'idle'
  })

  return { state, kind, failureReason, cancelledByAdmin, isVerifying, hasPendingReturn, start, retry, dismiss }
}
