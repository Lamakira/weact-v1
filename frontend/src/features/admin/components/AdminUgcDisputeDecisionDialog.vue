<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { CircleAlert, Loader2, Video, X } from 'lucide-vue-next'
import { useModalFocusTrap } from '@/composables/useModalFocusTrap'
import { formatNumber } from '@/utils/money'
import type { AdminUgcDisputeOption } from '../services/adminUgcDisputesApi'
import AdminUgcDisputeConsequences from './AdminUgcDisputeConsequences.vue'

/** Confirmation d'une décision. Monté seulement quand un choix est en cours. */
const MIN_LENGTH = 5
const MAX_LENGTH = 1000

const props = defineProps<{
  option: AdminUgcDisputeOption
  isSubmitting: boolean
  /** Motif refusé par le serveur, affiché sous le champ. */
  noteError: string | null
  /** Échec de l'envoi : la décision n'est pas enregistrée. */
  submitError: string | null
}>()

const emit = defineEmits<{
  close: []
  confirm: [notes: string]
}>()

const note = ref('')
const localError = ref<string | null>(null)
const dialogRef = ref<HTMLDivElement | null>(null)
const fieldRef = ref<HTMLTextAreaElement | null>(null)
const consequencesRef = ref<HTMLHeadingElement | null>(null)
const { prepareModalFocus, restoreFocus, trapModalFocus } = useModalFocusTrap()

onMounted(() => prepareModalFocus(dialogRef))
onBeforeUnmount(restoreFocus)

// Le montant a changé pendant la confirmation : le focus quitte le bouton et revient aux
// conséquences, pour qu'une seconde frappe ne confirme pas un texte non relu.
watch(() => props.option, async () => {
  await nextTick()
  consequencesRef.value?.focus()
})

/** Même comptage que le serveur : en caractères, pas en unités UTF-16. */
const length = computed(() => [...note.value.trim()].length)
const fieldError = computed(() => localError.value ?? props.noteError)

function validate(): string | null {
  if (length.value < MIN_LENGTH) return `Écrivez un motif d'au moins ${MIN_LENGTH} caractères.`
  if (length.value > MAX_LENGTH) return `Le motif ne peut pas dépasser ${formatNumber(MAX_LENGTH)} caractères.`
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
  // L'erreur affichée disparaît dès que le motif redevient valable.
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
        aria-labelledby="ugc-decision-title"
        tabindex="-1"
        class="flex h-dvh w-full flex-col bg-white text-dash shadow-2xl focus:outline-none sm:h-auto sm:max-h-[92dvh] sm:max-w-[540px] sm:overflow-hidden sm:rounded-2xl"
        data-testid="ugc-decision-dialog"
        @keydown="onKeydown"
      >
        <header class="flex items-center gap-3 border-b border-line px-4 py-3 sm:items-start sm:justify-between sm:border-b-0 sm:px-6 sm:pt-5 sm:pb-0">
          <h2 id="ugc-decision-title" class="min-w-0 break-words text-lg font-semibold text-ink">{{ option.confirm.title }}</h2>
          <button
            type="button"
            class="flex h-8 w-8 flex-none items-center justify-center rounded-lg text-ink-2 transition-colors hover:bg-gray-100 hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 max-sm:order-first max-sm:-ml-2 pointer-coarse:h-11 pointer-coarse:w-11"
            aria-label="Fermer"
            :disabled="isSubmitting"
            data-testid="ugc-decision-close"
            @click="requestClose"
          >
            <X class="h-4 w-4 max-sm:h-5 max-sm:w-5" aria-hidden="true" />
          </button>
        </header>

        <div class="min-h-0 flex-1 space-y-5 overflow-y-auto overscroll-contain px-4 py-4 sm:px-6 sm:py-5">
          <div
            v-if="option.confirm.warning"
            class="flex items-start gap-2.5 rounded-lg border border-amber-300 bg-amber-100 px-3.5 py-3 text-dash text-amber-800"
            data-testid="ugc-decision-video-warning"
          >
            <Video class="mt-0.5 h-4 w-4 flex-none" aria-hidden="true" />
            <div class="min-w-0">
              <p class="font-semibold">{{ option.confirm.warning.title }}</p>
              <p class="mt-0.5">{{ option.confirm.warning.text }}</p>
            </div>
          </div>

          <section v-if="option.confirm.consequences.length > 0">
            <h3 ref="consequencesRef" tabindex="-1" class="mb-2 text-dash font-semibold text-ink rounded-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2">Ce qui va se passer</h3>
            <AdminUgcDisputeConsequences :lines="option.confirm.consequences" />
          </section>

          <div>
            <label for="ugc-decision-note" class="block text-dash font-semibold text-ink">Motif de la décision</label>
            <p id="ugc-decision-hint" class="mt-1 text-xs text-ink-2">
              {{ option.confirm.note_audience ?? 'Envoyé aux deux parties.' }} Entre {{ MIN_LENGTH }} et {{ formatNumber(MAX_LENGTH) }} caractères.
            </p>
            <textarea
              id="ugc-decision-note"
              ref="fieldRef"
              v-model="note"
              name="decision-note"
              rows="4"
              required
              class="mt-2 block w-full rounded-lg border bg-white px-3 py-2 text-base text-ink focus-visible:outline-none focus-visible:ring-2 sm:text-dash"
              :class="fieldError ? 'border-red-600 focus-visible:ring-red-600' : 'border-gray-500 focus-visible:ring-weact-600'"
              :aria-invalid="fieldError ? 'true' : undefined"
              :aria-describedby="fieldError ? 'ugc-decision-error ugc-decision-hint' : 'ugc-decision-hint'"
              :readonly="isSubmitting"
              @input="onInput"
              data-testid="ugc-decision-note"
            />
            <p v-if="fieldError" id="ugc-decision-error" class="mt-1.5 flex items-start gap-1.5 text-xs text-red-700">
              <CircleAlert class="mt-px h-3.5 w-3.5 flex-none" aria-hidden="true" />
              {{ fieldError }}
            </p>
            <p class="mt-1.5 flex justify-between text-xs text-ink-2">
              <span>Obligatoire</span>
              <span>{{ formatNumber(length) }} / {{ formatNumber(MAX_LENGTH) }}</span>
            </p>
          </div>

          <p class="font-semibold text-ink">Cette décision est définitive.</p>
        </div>

        <footer class="border-t border-line px-4 pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom,0px))] sm:px-6 sm:py-4">
          <p v-if="submitError" role="alert" class="mb-3 flex items-start gap-1.5 text-dash text-red-700">
            <CircleAlert class="mt-0.5 h-4 w-4 flex-none" aria-hidden="true" />
            {{ submitError }}
          </p>
          <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end sm:gap-2.5">
            <button
              type="button"
              class="min-h-10 rounded-lg border border-gray-300 px-4 text-dash font-semibold text-ink transition-colors hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:text-gray-400 max-sm:min-h-11 pointer-coarse:min-h-11"
              :disabled="isSubmitting"
              data-testid="ugc-decision-cancel"
              @click="requestClose"
            >
              Annuler
            </button>
            <button
              type="button"
              class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg px-4 text-dash font-semibold text-white transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-progress max-sm:min-h-11 pointer-coarse:min-h-11"
              :class="option.closes_deal
                ? 'bg-red-600 hover:bg-red-700 focus-visible:ring-red-600'
                : 'bg-weact-600 hover:bg-weact-700 focus-visible:ring-weact-600'"
              :disabled="isSubmitting"
              data-testid="ugc-decision-submit"
              @click="submit"
            >
              <Loader2 v-if="isSubmitting" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
              {{ option.confirm.submit_label }}
            </button>
          </div>
        </footer>
      </div>
    </div>
  </Teleport>
</template>
