<script setup lang="ts">
import { computed, ref } from 'vue'
import { Check, Info, Users } from 'lucide-vue-next'
import { formatPrestationDay } from '@/components/ugc/prestationPeriod'
import { useToast } from '@/composables/useToast'
import { useRenouncePlace } from '../composables/useRenouncePlace'
import { producerInSentence } from '../utils/prestationPlace'
import PrestationPlaceDialog from './PrestationPlaceDialog.vue'

/**
 * « Renoncer à ma place » (#337, maquettes F3 et F4), tant que la Face le peut sans sanction. La page relit la
 * mission après un renoncement, ou après un refus définitif : l'écran n'était plus à jour.
 */
const props = defineProps<{
  candidatureId: string
  prestationName: string | null
  /** Le Producteur dans une phrase (« Spa Lumière »). */
  producerName: string
  /** Dernier jour pour renoncer, inclus (`AAAA-MM-JJ`). */
  until: string
}>()

const emit = defineEmits<{ changed: [] }>()

const toast = useToast()
const { isRenouncing, error, isRefused, renouncePlace, reset } = useRenouncePlace()
const isOpen = ref(false)

const producer = computed(() => producerInSentence(props.producerName))
const subtitle = computed(() => [props.prestationName, producer.value === null ? null : props.producerName].filter(Boolean).join(' · '))
const points = computed(() => [
  { icon: Check, text: `Aucune sanction\u00A0: vous pouvez renoncer jusqu’au ${formatPrestationDay(props.until)}.` },
  { icon: Users, text: 'La place est proposée à une autre Face si les candidatures sont encore ouvertes.' },
  { icon: Info, text: 'Vous ne pourrez pas reprendre cette place.' },
])

function open(): void {
  reset()
  isOpen.value = true
}

function close(): void {
  isOpen.value = false
  if (isRefused.value) emit('changed')
}

async function confirm(): Promise<void> {
  const message = await renouncePlace(props.candidatureId)
  if (message === null) return
  isOpen.value = false
  toast.success(message)
  emit('changed')
}
</script>

<template>
  <div>
    <button
      type="button"
      class="min-h-11 w-full rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 focus-visible:outline-none sm:w-auto"
      data-testid="prestation-renounce-btn"
      @click="open"
    >
      Renoncer à ma place
    </button>
    <PrestationPlaceDialog
      :is-open="isOpen"
      title="Renoncer à votre place&nbsp;?"
      :subtitle="subtitle"
      :text="`${producer ?? 'Le producteur'} sera prévenu et votre place sera fermée.`"
      :points="points"
      confirm-text="Renoncer à ma place"
      cancel-text="Garder ma place"
      danger
      :submitting="isRenouncing"
      :failure="error"
      :refused="isRefused"
      @confirm="confirm"
      @close="close"
    />
  </div>
</template>
