<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { CircleAlert, Loader2, Lock, TriangleAlert, Wallet } from 'lucide-vue-next'
import PaymentReturnBanner from '@/components/payment/PaymentReturnBanner.vue'
import { usePaymentReturn } from '@/composables/usePaymentReturn'
import { getApiErrorMessage } from '@/features/auth/services/authApi'
import { redirectToCheckout } from '@/lib/redirectToCheckout'
import { useCheckoutRedirect } from '@/lib/useCheckoutRedirect'
import { formatBusinessDay } from '@/lib/dates'
import { formatMoney } from '@/utils/money'
import { ugcReliabilityApi, type CommissionSupplement, type UgcReliabilityStanding } from '../services/ugcReliabilityApi'

/**
 * Sanctions de fiabilité du Producteur (#318, maquette P6), en tête du tableau de bord :
 * l'avertissement après un premier écart prouvé, le complément de commission à payer (FedaPay,
 * même onglet, vérifié au retour) et le blocage des nouveaux UGC. Rien n'est affiché quand aucune
 * sanction ne s'applique ; une lecture en échec le dit, avec « Réessayer » (distinct du « rien à
 * signaler »).
 */
const route = useRoute()
const standing = ref<UgcReliabilityStanding | null>(null)
const loadFailed = ref(false)
const isRetrying = ref(false)
const payingId = ref<string | null>(null)
const payError = ref<string | null>(null)
/** Complément dont le lancement du paiement a échoué : l'erreur s'affiche sous lui seul. */
const payErrorId = ref<string | null>(null)

const paymentReturn = usePaymentReturn({
  kinds: ['commission_supplement'],
  onConfirmed: load,
  // Complément annulé entre-temps : il quitte la liste avec son bouton de paiement.
  onFinished: (_kind, outcome) => {
    if (outcome === 'cancelled' || outcome === 'cancelled_to_refund') void load()
  },
  onRetry: (_kind, ids) => {
    if (ids.supplementId) void pay(ids.supplementId)
  },
})

// Retour de FedaPay par le bouton Précédent (bfcache) : sortir de l'état « redirection ».
useCheckoutRedirect(() => {
  payingId.value = null
})

onMounted(async () => {
  await load()
  if (route.query.payment_return !== undefined) await paymentReturn.start()
})

async function load(): Promise<void> {
  try {
    standing.value = await ugcReliabilityApi.getStanding()
    loadFailed.value = false
  } catch {
    // Le serveur refuse toujours une création interdite ; ici on dit seulement que la lecture a échoué.
    loadFailed.value = standing.value === null
  }
}

async function retry(): Promise<void> {
  isRetrying.value = true
  try {
    await load()
  } finally {
    isRetrying.value = false
  }
}

const warning = computed(() => standing.value?.warning ?? null)
const supplements = computed(() => standing.value?.supplements ?? [])
const blockedUntil = computed(() => standing.value?.blocked_until ?? null)
const hasSomething = computed(() => warning.value !== null || supplements.value.length > 0 || blockedUntil.value !== null)

const warningText = computed(() => {
  const w = warning.value
  if (w === null) return ''
  const name = w.product_name ? `«\u00A0${w.product_name}\u00A0»` : 'produit'
  const values = w.declared_value !== null && w.actual_value !== null
    ? ` (déclaré ${formatMoney(w.declared_value)}, valeur réelle ${formatMoney(w.actual_value)})`
    : ''
  const until = w.counts_until ? ` d'ici le ${formatBusinessDay(w.counts_until)}` : ''
  return `Un administrateur a constaté un écart entre la valeur déclarée et la valeur réelle de votre ${name}${values}. Au prochain écart prouvé${until}, vous ne pourrez plus proposer d'UGC.`
})

function supplementText(supplement: CommissionSupplement): string {
  const rest = "Tant que le complément n'est pas payé, vous ne pouvez proposer aucun nouvel UGC. Vos deals en cours continuent."
  // Commission rendue depuis : rien n'est dit « payé ».
  if (supplement.commission_paid === null || supplement.commission_due === null) return rest
  return `La commission aurait dû être de ${formatMoney(supplement.commission_due)} sur la valeur réelle\u00A0; vous avez payé ${formatMoney(supplement.commission_paid)}. ${rest}`
}

async function pay(id: string): Promise<void> {
  if (payingId.value !== null) return
  payingId.value = id
  payError.value = null
  payErrorId.value = null
  try {
    const { checkout_url } = await ugcReliabilityApi.paySupplement(id)
    redirectToCheckout(checkout_url, { type: 'complement_commission' })
  } catch (error) {
    payError.value = getApiErrorMessage(error)
    payErrorId.value = id
    payingId.value = null
  }
}
</script>

<template>
  <div v-if="hasSomething || loadFailed || paymentReturn.state.value !== 'idle'" class="space-y-3" data-testid="ugc-reliability-panel">
    <PaymentReturnBanner
      :state="paymentReturn.state.value"
      :failure-reason="paymentReturn.failureReason.value"
      :cancelled-by-admin="paymentReturn.cancelledByAdmin.value"
      @retry="paymentReturn.retry"
      @dismiss="paymentReturn.dismiss"
    />

    <p
      v-if="loadFailed"
      role="alert"
      class="flex flex-wrap items-center gap-x-2 gap-y-1 rounded-lg border border-line bg-white px-3.5 py-3 text-dash text-ink-2"
      data-testid="ugc-reliability-error"
    >
      <CircleAlert class="h-4 w-4 flex-none text-red-700" aria-hidden="true" />
      <span>Impossible de vérifier vos sanctions UGC.</span>
      <button
        type="button"
        class="inline-flex min-h-11 items-center gap-1.5 rounded-sm font-semibold text-weact-700 hover:text-weact-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 md:min-h-6"
        :disabled="isRetrying"
        :aria-busy="isRetrying"
        data-testid="ugc-reliability-retry"
        @click="retry"
      >
        <Loader2 v-if="isRetrying" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
        Réessayer
      </button>
    </p>

    <div
      v-if="warning"
      class="flex items-start gap-2.5 rounded-lg border border-amber-300 bg-amber-100 px-3.5 py-3 text-dash text-amber-800"
      data-testid="ugc-reliability-warning"
    >
      <TriangleAlert class="mt-0.5 h-4 w-4 flex-none" aria-hidden="true" />
      <p class="min-w-0">
        <strong class="mb-0.5 block font-semibold">Avertissement</strong>
        {{ warningText }}
      </p>
    </div>

    <section
      v-for="supplement in supplements"
      :key="supplement.id"
      class="space-y-4 rounded-[14px] border border-line bg-white p-5 shadow-sm"
      :aria-labelledby="`supplement-title-${supplement.id}`"
      data-testid="ugc-reliability-supplement"
    >
      <div class="flex items-start gap-3">
        <Wallet class="mt-0.5 h-5 w-5 flex-none text-amber-800" aria-hidden="true" />
        <div class="min-w-0 space-y-1.5">
          <h3 :id="`supplement-title-${supplement.id}`" class="text-[15px] font-semibold text-ink">Complément de commission à payer</h3>
          <p v-if="supplement.product_name" class="break-words text-dash font-medium text-ink" data-testid="ugc-reliability-supplement-deal">{{ supplement.product_name }}</p>
          <p class="text-dash text-ink-2 text-pretty">{{ supplementText(supplement) }}</p>
        </div>
      </div>
      <dl class="space-y-2 rounded-lg bg-gray-50 px-3.5 py-3 text-dash">
        <div v-if="supplement.commission_due !== null" class="flex justify-between gap-4">
          <dt class="flex-none text-ink-2">Commission sur la valeur réelle</dt>
          <dd class="min-w-0 text-right font-medium tabular-nums text-ink">{{ formatMoney(supplement.commission_due) }}</dd>
        </div>
        <div v-if="supplement.commission_paid !== null" class="flex justify-between gap-4">
          <dt class="flex-none text-ink-2">Déjà payée</dt>
          <dd class="min-w-0 text-right font-medium tabular-nums text-ink">{{ formatMoney(supplement.commission_paid) }}</dd>
        </div>
        <div class="flex justify-between gap-4">
          <dt class="flex-none text-ink-2">Complément</dt>
          <dd class="min-w-0 text-right tabular-nums text-ink"><strong>{{ formatMoney(supplement.amount) }}</strong></dd>
        </div>
      </dl>
      <div class="space-y-2">
        <button
          type="button"
          class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-weact-600 px-4 text-dash font-semibold text-white transition-colors hover:bg-weact-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-progress"
          :disabled="payingId !== null"
          :aria-busy="payingId === supplement.id"
          data-testid="ugc-reliability-pay"
          @click="pay(supplement.id)"
        >
          <Loader2 v-if="payingId === supplement.id" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
          Payer {{ formatMoney(supplement.amount) }}
        </button>
        <p v-if="payError && payingId === null && payErrorId === supplement.id" role="alert" class="flex items-start gap-1.5 text-dash text-red-700" data-testid="ugc-reliability-pay-error">
          <CircleAlert class="mt-0.5 h-4 w-4 flex-none" aria-hidden="true" />
          {{ payError }}
        </p>
      </div>
    </section>

    <section
      v-if="blockedUntil"
      class="flex items-start gap-3 rounded-[14px] border border-line bg-white p-5 shadow-sm"
      aria-labelledby="ugc-reliability-blocked-title"
      data-testid="ugc-reliability-blocked"
    >
      <Lock class="mt-0.5 h-5 w-5 flex-none text-red-800" aria-hidden="true" />
      <div class="min-w-0 space-y-1.5">
        <h3 id="ugc-reliability-blocked-title" class="text-[15px] font-semibold text-ink">Vous ne pouvez plus proposer d'UGC</h3>
        <p class="text-dash text-ink-2 text-pretty">
          {{ standing?.gaps_in_window }}&nbsp;écarts de valeur ont été prouvés en 12&nbsp;mois. Vous pourrez de nouveau en proposer le {{ formatBusinessDay(blockedUntil) }}. Vos deals en cours continuent normalement.
        </p>
      </div>
    </section>
  </div>
</template>
