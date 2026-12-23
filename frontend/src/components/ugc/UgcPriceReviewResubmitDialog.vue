<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { CircleAlert, Loader2, X } from 'lucide-vue-next'
import { useModalFocusTrap } from '@/composables/useModalFocusTrap'
import { useDismissOnDeactivate } from '@/composables/useDismissOnDeactivate'
import { computeUgcCommission } from './ugc'
import { formatMoney } from '@/utils/money'
import PriceProofField from './PriceProofField.vue'
import PriceReviewDescriptionField from './PriceReviewDescriptionField.vue'
import type { PriceReviewOwnerKind, PriceReviewResubmitPayload } from './priceReview'

/**
 * Correction d'une demande UGC retenue par l'admin (#316) : valeur déclarée, description (prestation,
 * mission) et preuves de prix. Avec une preuve, la demande part sans l'admin ; sans preuve, elle
 * attend de nouveau sa vérification. `mode = 'add-proof'` ouvre la même fenêtre pour joindre une preuve.
 */
const props = withDefaults(
  defineProps<{
    isOpen: boolean
    mode: 'add-proof' | 'resubmit'
    /** Rappel de la demande : « Soin visage éclat 60 min ». */
    subtitle: string
    /** Valeur déclarée actuelle, en F CFA. */
    value: number
    /** Description modifiable (prestation ou mission) ; null quand la demande n'en a pas. */
    description?: string | null
    /** Nature de la demande : elle change le message d'une description vidée. */
    kind?: PriceReviewOwnerKind
    /** Description refusée par le serveur : affichée sous son champ. */
    descriptionError?: string | null
    descriptionMax?: number
    /** Mission prestation (#333) : la description de la prestation se corrige à part de celle de la mission. */
    prestationDescription?: string | null
    prestationDescriptionError?: string | null
    /** La commission suit la valeur déclarée (compensation produit seul). */
    commissionFollowsValue?: boolean
    /** Preuves déjà jointes : le total reste de 5 au plus. */
    existingProofs?: number
    isSubmitting: boolean
    failure: string | null
  }>(),
  { description: null, kind: 'booking', descriptionError: null, descriptionMax: 1000, prestationDescription: null, prestationDescriptionError: null, commissionFollowsValue: true, existingProofs: 0 },
)

const emit = defineEmits<{
  close: []
  submit: [payload: PriceReviewResubmitPayload]
}>()

const valueInput = ref('')
const descriptionInput = ref('')
const files = ref<File[]>([])
const links = ref<string[]>([])
const valueError = ref<string | null>(null)
const proofError = ref<string | undefined>(undefined)
const descriptionFieldError = ref<string | null>(null)
const prestationInput = ref('')
const prestationFieldError = ref<string | null>(null)

const dialogRef = ref<HTMLDivElement | null>(null)
const valueRef = ref<HTMLInputElement | null>(null)
const descriptionRef = ref<InstanceType<typeof PriceReviewDescriptionField> | null>(null)
const prestationRef = ref<InstanceType<typeof PriceReviewDescriptionField> | null>(null)
const { prepareModalFocus, restoreFocus, trapModalFocus } = useModalFocusTrap()

// Immédiat : la fenêtre peut être montée déjà ouverte (action choisie depuis la liste).
watch(
  () => props.isOpen,
  (open, wasOpen) => {
    if (open) {
      valueInput.value = String(props.value)
      descriptionInput.value = props.description ?? ''
      files.value = []
      links.value = []
      valueError.value = null
      proofError.value = undefined
      descriptionFieldError.value = null
      prestationInput.value = props.prestationDescription ?? ''
      prestationFieldError.value = null
      void prepareModalFocus(dialogRef)
    } else if (wasOpen) {
      restoreFocus()
    }
  },
  { immediate: true },
)
onBeforeUnmount(() => {
  if (props.isOpen) restoreFocus()
})
watch(
  () => props.descriptionError,
  async (message) => {
    if (!message) return
    descriptionFieldError.value = message
    await nextTick()
    descriptionRef.value?.focus()
  },
)
watch(
  () => props.prestationDescriptionError,
  async (message) => {
    if (!message) return
    prestationFieldError.value = message
    await nextTick()
    // Les deux descriptions refusées : la première garde le focus.
    if (!props.descriptionError) prestationRef.value?.focus()
  },
)
useDismissOnDeactivate(() => props.isOpen, () => emit('close'))

const isAddProof = computed(() => props.mode === 'add-proof')
const title = computed(() => (isAddProof.value ? 'Ajouter une preuve de prix' : 'Corriger et renvoyer'))
const parsedValue = computed(() => {
  const digits = valueInput.value.replace(/[\s\u00A0\u202F]/g, '')
  return /^\d+$/.test(digits) ? Number(digits) : null
})
const hasProof = computed(() => files.value.length + links.value.length > 0)
const commission = computed(() => (parsedValue.value && parsedValue.value > 0 ? computeUgcCommission(parsedValue.value) : null))

/** Message du serveur à la création de la même demande. */
const descriptionRequired = computed(() =>
  props.kind === 'mission' ? 'La description est obligatoire.' : 'La description de la prestation est obligatoire.',
)
const isDescriptionEmptied = computed(
  () => props.description !== null && props.description.trim() !== '' && descriptionInput.value.trim() === '',
)
const isPrestationEmptied = computed(() => props.prestationDescription !== null && prestationInput.value.trim() === '')

/** Ce qui se passe à l'envoi, selon la présence d'une preuve. */
const outcome = computed(() =>
  hasProof.value
    ? 'Avec une preuve, votre demande part sans attendre l’administrateur.'
    : 'Sans preuve, un administrateur vérifie de nouveau votre demande avant de l’envoyer.',
)

async function submit(): Promise<void> {
  if (props.isSubmitting) return
  valueError.value = parsedValue.value === null || parsedValue.value < 1 ? 'Indiquez la valeur en F CFA, en chiffres.' : null
  proofError.value = isAddProof.value && !hasProof.value ? 'Joignez au moins une preuve de prix.' : undefined
  descriptionFieldError.value = isDescriptionEmptied.value ? descriptionRequired.value : null
  prestationFieldError.value = isPrestationEmptied.value ? 'La description de la prestation est obligatoire.' : null
  if (valueError.value !== null || descriptionFieldError.value !== null || prestationFieldError.value !== null) {
    await nextTick()
    if (valueError.value !== null) valueRef.value?.focus()
    else (descriptionFieldError.value !== null ? descriptionRef.value : prestationRef.value)?.focus()
    return
  }
  if (proofError.value !== undefined) return

  const payload: PriceReviewResubmitPayload = { price_proof_files: files.value, price_proof_links: links.value }
  if (parsedValue.value !== props.value) payload.valeur_produit = parsedValue.value ?? undefined
  if (props.description !== null && descriptionInput.value.trim() !== (props.description ?? '').trim()) {
    payload.description = descriptionInput.value.trim()
  }
  if (props.prestationDescription !== null && prestationInput.value.trim() !== props.prestationDescription.trim()) {
    payload.prestation_description = prestationInput.value.trim()
  }
  emit('submit', payload)
}

function requestClose(): void {
  if (!props.isSubmitting) emit('close')
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    event.stopPropagation()
    requestClose()
  } else if (event.key === 'Tab') {
    trapModalFocus(event, dialogRef.value)
  }
}
</script>

<template>
  <Teleport to="body">
    <div v-if="isOpen" class="fixed inset-0 z-[200] bg-black/50 sm:flex sm:items-center sm:justify-center sm:p-4">
      <div
        ref="dialogRef"
        role="dialog"
        aria-modal="true"
        aria-labelledby="price-review-resubmit-title"
        tabindex="-1"
        class="flex h-dvh w-full flex-col bg-white shadow-2xl focus:outline-none sm:h-auto sm:max-h-[92dvh] sm:max-w-[560px] sm:overflow-hidden sm:rounded-2xl"
        data-testid="price-review-resubmit-dialog"
        @keydown="onKeydown"
      >
        <header class="flex items-center gap-3 border-b border-gray-200 px-4 py-3 sm:items-start sm:justify-between sm:border-b-0 sm:px-6 sm:pt-5 sm:pb-0">
          <h2 id="price-review-resubmit-title" class="min-w-0 text-lg font-bold leading-6 text-gray-900">{{ title }}</h2>
          <button
            type="button"
            class="flex h-8 w-8 flex-none items-center justify-center rounded-lg text-gray-600 transition-colors hover:bg-gray-100 hover:text-gray-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 max-sm:order-first max-sm:-ml-2 pointer-coarse:h-11 pointer-coarse:w-11"
            aria-label="Fermer"
            :disabled="isSubmitting"
            @click="requestClose"
          >
            <X class="h-4 w-4 max-sm:h-5 max-sm:w-5" aria-hidden="true" />
          </button>
        </header>

        <form
          class="min-h-0 flex-1 space-y-5 overflow-y-auto overscroll-contain px-4 py-4 sm:px-6 sm:pt-0.5 sm:pb-5"
          novalidate
          @submit.prevent="submit"
        >
          <p class="text-sm leading-5 break-words text-gray-500">{{ subtitle }}</p>

          <div>
            <label for="price-review-value" class="block text-sm font-bold leading-5 text-gray-900">Valeur déclarée (F CFA)</label>
            <input
              id="price-review-value"
              ref="valueRef"
              v-model="valueInput"
              type="text"
              inputmode="numeric"
              autocomplete="off"
              class="mt-1.5 block w-full rounded-lg border bg-white px-3 py-2 text-base tabular-nums text-gray-900 focus-visible:outline-none focus-visible:ring-2 sm:text-sm"
              :class="valueError ? 'border-red-600 focus-visible:ring-red-600' : 'border-gray-500 focus-visible:ring-weact-600'"
              :aria-invalid="valueError ? 'true' : undefined"
              :aria-describedby="valueError ? 'price-review-value-error price-review-value-hint' : 'price-review-value-hint'"
              :readonly="isSubmitting"
              data-testid="price-review-value"
            />
            <p v-if="valueError" id="price-review-value-error" class="mt-1.5 flex items-start gap-1.5 text-[13px] leading-[18px] text-red-700">
              <CircleAlert class="mt-0.5 h-3.5 w-3.5 flex-none" aria-hidden="true" />
              {{ valueError }}
            </p>
            <p id="price-review-value-hint" class="mt-1.5 text-[13px] leading-[18px] text-gray-500" data-testid="price-review-commission">
              <template v-if="commissionFollowsValue && commission !== null">
                Commission UGC&nbsp;: {{ formatMoney(commission) }}, calculée sur cette valeur.
              </template>
              <template v-else>Le prix habituel, tel que vous le vendez.</template>
            </p>
          </div>

          <PriceReviewDescriptionField
            v-if="description !== null"
            id="price-review-description"
            ref="descriptionRef"
            v-model="descriptionInput"
            :label="prestationDescription === null ? 'Description' : 'Description de la mission'"
            :max="descriptionMax"
            :error="descriptionFieldError"
            :readonly="isSubmitting"
          />

          <PriceReviewDescriptionField
            v-if="prestationDescription !== null"
            id="price-review-prestation-description"
            ref="prestationRef"
            v-model="prestationInput"
            label="Description de la prestation"
            :max="1000"
            :error="prestationFieldError"
            :readonly="isSubmitting"
          />

          <div>
            <PriceProofField v-model:files="files" v-model:links="links" :error="proofError" />
            <p v-if="existingProofs > 0" class="mt-1.5 text-[13px] leading-[18px] text-gray-500">
              Déjà jointes&nbsp;: {{ existingProofs }}. Cinq preuves au plus en tout.
            </p>
          </div>

          <p class="rounded-lg bg-gray-50 px-3.5 py-3 text-sm leading-5 text-gray-700" data-testid="price-review-outcome">{{ outcome }}</p>
        </form>

        <footer class="border-t border-gray-200 px-4 pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom,0px))] sm:px-6 sm:py-4">
          <p v-if="failure" role="alert" class="mb-3 flex items-start gap-1.5 text-sm text-red-700" data-testid="price-review-failure">
            <CircleAlert class="mt-0.5 h-4 w-4 flex-none" aria-hidden="true" />
            {{ failure }}
          </p>
          <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end sm:gap-2.5">
            <button
              type="button"
              class="min-h-10 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:text-gray-400 max-sm:min-h-11"
              :disabled="isSubmitting"
              @click="requestClose"
            >
              Annuler
            </button>
            <button
              type="button"
              class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-weact-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-weact-700 active:bg-weact-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-progress max-sm:min-h-11"
              :disabled="isSubmitting"
              data-testid="price-review-submit"
              @click="submit"
            >
              <Loader2 v-if="isSubmitting" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
              Renvoyer la demande
            </button>
          </div>
        </footer>
      </div>
    </div>
  </Teleport>
</template>
