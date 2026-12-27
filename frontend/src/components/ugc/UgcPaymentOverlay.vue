<script setup lang="ts">
import { formatMoney } from '@/utils/money'
import { computed, watch } from 'vue'
import {
  useUgcCommissionPayment,
  type UgcPaymentOwnerKind,
} from '@/composables/useUgcCommissionPayment'
import { Button } from '@/components/ui/button'
import { X, Loader2, AlertCircle, ShieldCheck, ExternalLink } from 'lucide-vue-next'
import PayTile from './PayTile.vue'
import { prestationCommissionNote } from './prestationCommission'
import { useDismissOnDeactivate } from '@/composables/useDismissOnDeactivate'

const props = withDefaults(
  defineProps<{
    modelValue: boolean
    kind: UgcPaymentOwnerKind
    ownerId: string
    amount: number
    /** Booking avec une rémunération versée à la Face. */
    hasPay?: boolean
    /** Mission prestation : la commission dépend de la venue d'une Face, pas de sa confirmation (#339). */
    prestation?: boolean
  }>(),
  { hasPay: false, prestation: false },
)

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
}>()

// Close when the host page is deactivated by <keep-alive> — the teleported
// overlay would otherwise stay in <body> on top of the next page. (Same
// semantics as before keep-alive: navigating away dismissed the tunnel.)
useDismissOnDeactivate(() => props.modelValue, () => emit('update:modelValue', false))

const { isInitiating, paymentStatus, error, initiate, reset } =
  useUgcCommissionPayment()

const step = computed((): 'select' | 'waiting' | 'failed' => {
  switch (paymentStatus.value) {
    case 'waiting':
      return 'waiting'
    case 'failed':
      return 'failed'
    default:
      return 'select'
  }
})

// RH.2 : un booking avec rémunération règle le total (séquestré) ; sinon seule la commission est payée.
const title = computed((): string =>
  props.kind === 'booking' && props.hasPay ? 'Paiement du règlement' : 'Paiement de la commission',
)

const reassurance = computed((): string => {
  if (props.kind === 'mission') {
    if (props.prestation) return `Paiement sécurisé par FedaPay. ${prestationCommissionNote(props.amount)}`
    return 'Paiement sécurisé par FedaPay. La commission est créditée sur votre portefeuille WeAct si aucune Face ne confirme avant la date limite.'
  }
  return props.hasPay
    ? 'Paiement sécurisé par FedaPay. La rémunération est séquestrée par WeAct et versée à la Face après validation des vidéos.'
    : 'Paiement sécurisé par FedaPay. WeAct ne facture que sa commission, créditée sur votre portefeuille WeAct si la Face refuse.'
})

async function handlePay(): Promise<void> {
  await initiate(props.kind, props.ownerId)
}

function handleRetry(): void {
  reset()
}

function handleClose(): void {
  reset()
  emit('update:modelValue', false)
}

watch(
  () => props.modelValue,
  (isOpen) => {
    if (!isOpen) {
      reset()
    }
  },
)
</script>

<template>
  <Teleport to="body">
    <Transition name="overlay">
      <div
        v-if="modelValue"
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 backdrop-blur-sm"
        data-testid="ugc-payment-overlay"
      >
        <div class="relative mx-4 w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
          <!-- Close (hidden while waiting) -->
          <button
            v-if="step !== 'waiting'"
            class="absolute right-4 top-4 rounded-full p-1 text-gray-400 hover:bg-gray-100 hover:text-gray-600"
            @click="handleClose"
          >
            <X :size="20" />
          </button>

          <!-- Step: select -->
          <div v-if="step === 'select'" class="space-y-5">
            <div class="text-center">
              <h2 class="text-lg font-semibold text-gray-900">{{ title }}</h2>
              <p class="mt-1 text-2xl font-bold text-weact">{{ formatMoney(amount) }}</p>
            </div>

            <div class="space-y-2">
              <PayTile provider="mtn" />
              <PayTile provider="moov" />
              <PayTile provider="fedapay" />
            </div>

            <div class="flex items-start gap-2 rounded-lg bg-weact/[0.04] p-3 text-xs text-gray-600">
              <ShieldCheck :size="16" class="mt-0.5 flex-shrink-0 text-weact" />
              <span>{{ reassurance }}</span>
            </div>

            <div
              v-if="error"
              class="flex items-center gap-2 rounded-lg bg-red-50 p-3 text-sm text-red-600"
            >
              <AlertCircle :size="16" />
              <span>{{ error }}</span>
            </div>

            <Button
              class="w-full"
              :disabled="isInitiating"
              data-testid="ugc-pay-button"
              @click="handlePay"
            >
              <Loader2 v-if="isInitiating" :size="16" class="mr-2 animate-spin" />
              <ExternalLink v-else :size="16" class="mr-2" />
              {{ isInitiating ? 'Chargement...' : 'Payer via FedaPay' }}
            </Button>
          </div>

          <!-- Step: waiting -->
          <div v-else-if="step === 'waiting'" class="space-y-6 text-center">
            <Loader2 :size="32" class="mx-auto animate-spin text-amber-600" />
            <div>
              <h2 class="text-lg font-semibold text-gray-900">Redirection vers FedaPay…</h2>
              <p class="mt-1 text-sm text-gray-500">
                Vous allez être redirigé vers la page de paiement sécurisée. Ne fermez pas cette page.
              </p>
            </div>
            <button
              class="text-sm text-gray-400 underline hover:text-gray-600"
              @click="handleClose"
            >
              Annuler
            </button>
          </div>

          <!-- Step: failed -->
          <div v-else class="space-y-6 text-center">
            <AlertCircle :size="32" class="mx-auto text-red-600" />
            <div>
              <h2 class="text-lg font-semibold text-gray-900">Paiement échoué</h2>
              <p class="mt-1 text-sm text-gray-500">
                {{ error || 'Le paiement n\'a pas pu aboutir. Veuillez réessayer.' }}
              </p>
            </div>
            <Button class="w-full" data-testid="ugc-retry-button" @click="handleRetry">Réessayer</Button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.overlay-enter-active,
.overlay-leave-active {
  transition: opacity 0.2s ease;
}

.overlay-enter-from,
.overlay-leave-to {
  opacity: 0;
}
</style>
