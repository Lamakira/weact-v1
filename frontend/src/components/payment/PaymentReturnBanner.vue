<script setup lang="ts">
import { computed } from 'vue'
import { AlertCircle, Info, Loader2 } from 'lucide-vue-next'
import {
  PAYMENT_RETURN_MESSAGES,
  type PaymentReturnFailureReason,
  type PaymentReturnState,
} from '@/composables/usePaymentReturn'

const props = defineProps<{
  state: PaymentReturnState
  failureReason?: PaymentReturnFailureReason | null
  /** Complément de commission annulé par un administrateur. */
  cancelledByAdmin?: boolean
}>()

const emit = defineEmits<{
  retry: []
  dismiss: []
}>()

/** Fin sans échec : rien à réessayer. */
const infoMessage = computed(() => {
  const { state } = props
  if (state !== 'timeout' && state !== 'cancelled' && state !== 'cancelled_to_refund') return null
  if (props.cancelledByAdmin && state !== 'timeout') return PAYMENT_RETURN_MESSAGES.cancelledByAdmin[state]
  return PAYMENT_RETURN_MESSAGES[state]
})
</script>

<template>
  <div
    v-if="state === 'verifying'"
    class="mb-4 flex items-start gap-2 rounded-lg border border-blue-200 bg-blue-50 p-3 text-sm text-blue-800"
    role="status"
    data-testid="payment-return-verifying"
  >
    <Loader2 class="mt-0.5 h-4 w-4 flex-shrink-0 animate-spin" />
    <span>{{ PAYMENT_RETURN_MESSAGES.verifying }}</span>
  </div>

  <div
    v-else-if="state === 'failed'"
    class="mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700"
    role="alert"
    data-testid="payment-return-failed"
  >
    <div class="flex items-start gap-2">
      <AlertCircle class="mt-0.5 h-4 w-4 flex-shrink-0" />
      <span>{{
        failureReason === 'insufficient_funds'
          ? PAYMENT_RETURN_MESSAGES.failedInsufficientFunds
          : PAYMENT_RETURN_MESSAGES.failed
      }}</span>
    </div>
    <div class="mt-3 flex gap-3">
      <button
        type="button"
        class="rounded-md bg-red-600 px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-red-700"
        data-testid="payment-return-retry"
        @click="emit('retry')"
      >
        Réessayer le paiement
      </button>
      <button
        type="button"
        class="rounded-md px-4 py-2 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-100"
        data-testid="payment-return-dismiss"
        @click="emit('dismiss')"
      >
        Fermer
      </button>
    </div>
  </div>

  <div
    v-else-if="infoMessage"
    class="mb-4 flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800"
    role="status"
    :data-testid="`payment-return-${state}`"
  >
    <Info class="mt-0.5 h-4 w-4 flex-shrink-0" />
    <span>{{ infoMessage }}</span>
    <button
      type="button"
      class="ml-auto text-xs font-semibold underline"
      data-testid="payment-return-dismiss"
      @click="emit('dismiss')"
    >
      Fermer
    </button>
  </div>
</template>
