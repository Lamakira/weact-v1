<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { CircleAlert, Loader2, X } from 'lucide-vue-next'
import { useModalFocusTrap } from '@/composables/useModalFocusTrap'
import { formatMoney, formatNumber } from '@/utils/money'
import { SUPPLEMENT_NOTE_MAX, SUPPLEMENT_NOTE_MIN } from '../services/adminReliabilityReportsApi'

/** Annulation d'un complément de commission à payer, avec un motif réservé aux administrateurs. Montée seulement à l'ouverture, par-dessus la fiche du signalement. */
const props = defineProps<{
  producerName: string
  amount: number
  isSubmitting: boolean
  /** Motif refusé par le serveur, affiché sous le champ. */
  noteError: string | null
  /** Échec de l'envoi : rien n'est enregistré. */
  submitError: string | null
}>()

const emit = defineEmits<{
  close: []
  confirm: [note: string]
}>()

const note = ref('')
const localError = ref<string | null>(null)
const dialogRef = ref<HTMLDivElement | null>(null)
const fieldRef = ref<HTMLTextAreaElement | null>(null)
const { prepareModalFocus, restoreFocus, trapModalFocus } = useModalFocusTrap()

onMounted(() => prepareModalFocus(dialogRef))
onBeforeUnmount(restoreFocus)

/** Même comptage que le serveur : en caractères, pas en unités UTF-16. */
const length = computed(() => [...note.value.trim()].length)
const fieldError = computed(() => localError.value ?? props.noteError)

function validate(): string | null {
  if (length.value < SUPPLEMENT_NOTE_MIN) return `Écrivez un motif d'au moins ${SUPPLEMENT_NOTE_MIN} caractères.`
  if (length.value > SUPPLEMENT_NOTE_MAX) return `Le motif ne peut pas dépasser ${formatNumber(SUPPLEMENT_NOTE_MAX)} caractères.`
  return null
}

async function submit(): Promise<void> {
  if (props.isSubmitting) return
  localError.value = validate()
  if (localError.value !== null) {
    await nextTick()
    fieldRef.value?.focus()
    return
  }
  emit('confirm', note.value.trim())
}

function onInput(): void {
  if (localError.value !== null) localError.value = validate()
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
  } else if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
    void submit()
  }
}
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 z-[200] bg-black/50 sm:flex sm:items-center sm:justify-center sm:p-4">
      <div
        ref="dialogRef"
        role="dialog"
        aria-modal="true"
        aria-labelledby="supplement-cancel-title"
        tabindex="-1"
        class="flex h-dvh w-full flex-col bg-white text-dash shadow-2xl focus:outline-none sm:h-auto sm:max-h-[92dvh] sm:max-w-[540px] sm:overflow-hidden sm:rounded-2xl"
        data-testid="supplement-cancel-dialog"
        @keydown="onKeydown"
      >
        <header class="flex items-center gap-3 border-b border-line px-4 py-3 sm:items-start sm:justify-between sm:border-b-0 sm:px-6 sm:pt-5 sm:pb-0">
          <div class="min-w-0">
            <h2 id="supplement-cancel-title" class="break-words text-lg font-semibold text-ink">Annuler le complément&nbsp;?</h2>
            <p class="mt-0.5 break-words text-dash text-ink-2">{{ producerName }} · {{ formatMoney(amount) }}</p>
          </div>
          <button
            type="button"
            class="flex h-8 w-8 flex-none items-center justify-center rounded-lg text-ink-2 transition-colors hover:bg-gray-100 hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 max-sm:order-first max-sm:-ml-2 pointer-coarse:h-11 pointer-coarse:w-11"
            aria-label="Fermer"
            :disabled="isSubmitting"
            @click="requestClose"
          >
            <X class="h-4 w-4 max-sm:h-5 max-sm:w-5" aria-hidden="true" />
          </button>
        </header>

        <div class="min-h-0 flex-1 space-y-4 overflow-y-auto overscroll-contain px-4 py-4 sm:px-6 sm:py-5">
          <div>
            <label for="supplement-cancel-note" class="block text-dash font-semibold text-ink">Motif de l'annulation</label>
            <p id="supplement-cancel-hint" class="mt-1 text-xs text-ink-2">Visible des administrateurs seulement.</p>
            <textarea
              id="supplement-cancel-note"
              ref="fieldRef"
              v-model="note"
              name="supplement-cancel-note"
              rows="4"
              required
              class="mt-2 block w-full rounded-lg border bg-white px-3 py-2 text-base text-ink focus-visible:outline-none focus-visible:ring-2 sm:text-dash"
              :class="fieldError ? 'border-red-600 focus-visible:ring-red-600' : 'border-gray-500 focus-visible:ring-weact-600'"
              :aria-invalid="fieldError ? 'true' : undefined"
              :aria-describedby="fieldError ? 'supplement-cancel-error supplement-cancel-hint' : 'supplement-cancel-hint'"
              :readonly="isSubmitting"
              data-testid="supplement-cancel-note"
              @input="onInput"
            />
            <p v-if="fieldError" id="supplement-cancel-error" class="mt-1.5 flex items-start gap-1.5 text-xs text-red-700">
              <CircleAlert class="mt-px h-3.5 w-3.5 flex-none" aria-hidden="true" />
              {{ fieldError }}
            </p>
            <p class="mt-1.5 flex justify-between text-xs text-ink-2">
              <span>Obligatoire</span>
              <span :class="{ 'font-semibold text-red-700': length > SUPPLEMENT_NOTE_MAX }" data-testid="supplement-cancel-count">
                {{ formatNumber(length) }} / {{ formatNumber(SUPPLEMENT_NOTE_MAX) }}
              </span>
            </p>
          </div>

          <p class="text-ink-2">{{ producerName }} n'a plus rien à payer pour ce complément de {{ formatMoney(amount) }}. L'écart prouvé reste compté sur 12&nbsp;mois.</p>
        </div>

        <footer class="border-t border-line px-4 pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom,0px))] sm:px-6 sm:py-4">
          <p v-if="submitError" role="alert" class="mb-3 flex items-start gap-1.5 text-dash text-red-700" data-testid="supplement-cancel-failure">
            <CircleAlert class="mt-0.5 h-4 w-4 flex-none" aria-hidden="true" />
            {{ submitError }}
          </p>
          <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end sm:gap-2.5">
            <button
              type="button"
              class="min-h-10 rounded-lg border border-gray-300 px-4 text-dash font-semibold text-ink transition-colors hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:text-gray-400 max-sm:min-h-11 pointer-coarse:min-h-11"
              :disabled="isSubmitting"
              @click="requestClose"
            >
              Garder le complément
            </button>
            <button
              type="button"
              class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-red-600 px-4 text-dash font-semibold text-white transition-colors hover:bg-red-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red-600 focus-visible:ring-offset-2 disabled:cursor-progress max-sm:min-h-11 pointer-coarse:min-h-11"
              :disabled="isSubmitting"
              data-testid="supplement-cancel-submit"
              @click="submit"
            >
              <Loader2 v-if="isSubmitting" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
              Annuler le complément
            </button>
          </div>
        </footer>
      </div>
    </div>
  </Teleport>
</template>
