<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { CircleAlert, Clock, Info, Loader2, X } from 'lucide-vue-next'
import { useModalFocusTrap } from '@/composables/useModalFocusTrap'
import { useDismissOnDeactivate } from '@/composables/useDismissOnDeactivate'
import ProductPhotosUpload from './ProductPhotosUpload.vue'
import UgcValueQuestion from './UgcValueQuestion.vue'
import { UGC_FALSE_VISIT_DAYS, UGC_PRESTATION_ON_SITE_DAYS, type PriceValueAnswer } from './ugc'

/**
 * Confirmation de passage d'une prestation, booking (#320, maquette F2) ou place de mission (#336, R1) : 1 ou 2 photos prises sur
 * place et, sur un deal du nouveau régime, la question de valeur. Plein écran au téléphone, fenêtre
 * sur ordinateur. Le bouton reste actif : un envoi incomplet montre ses erreurs à côté des champs.
 */
const props = defineProps<{
  isOpen: boolean
  /** Rappel du deal : « Soin visage éclat 60 min · Spa Lumière ». */
  subtitle: string
  /** Nom connu du Producteur ; null : « Le Producteur ». */
  producerName: string | null
  declaredValue: number | null
  /** Deal du nouveau régime : la question de valeur est obligatoire. */
  asksValue: boolean
  isSubmitting: boolean
  /** Refus du serveur (hors de la période de validité…) : rien n'est enregistré, les photos restent. */
  failure?: string | null
}>()

const emit = defineEmits<{
  close: []
  submit: [payload: { photos: File[]; valueAnswer: PriceValueAnswer | null }]
}>()

const photos = ref<File[]>([])
const valueAnswer = ref<PriceValueAnswer | null>(null)
const photosError = ref<string | null>(null)
const answerError = ref<string | null>(null)

const dialogRef = ref<HTMLDivElement | null>(null)
const { prepareModalFocus, restoreFocus, trapModalFocus } = useModalFocusTrap()

watch(
  () => props.isOpen,
  (open) => {
    if (open) {
      photos.value = []
      valueAnswer.value = null
      photosError.value = null
      answerError.value = null
      void prepareModalFocus(dialogRef)
    } else {
      restoreFocus()
    }
  },
)
onBeforeUnmount(() => {
  if (props.isOpen) restoreFocus()
})
useDismissOnDeactivate(() => props.isOpen, () => emit('close'))

// Une erreur disparaît dès que le champ redevient valable.
watch(photos, (files) => {
  if (files.length > 0) photosError.value = null
})
watch(valueAnswer, () => {
  answerError.value = null
})

async function focusFirstError(): Promise<void> {
  await nextTick()
  const target = photosError.value !== null
    ? dialogRef.value?.querySelector<HTMLElement>('[data-testid="ugc-visit-photos"] button')
    : dialogRef.value?.querySelector<HTMLElement>('[data-testid="ugc-value-question"] input[type="radio"]')
  target?.focus()
}

function submit(): void {
  if (props.isSubmitting) return
  photosError.value = photos.value.length === 0 ? 'Ajoutez au moins une photo de votre passage.' : null
  answerError.value = props.asksValue && valueAnswer.value === null
    ? 'Dites si la valeur annoncée correspond à la prestation reçue.'
    : null
  if (photosError.value !== null || answerError.value !== null) {
    void focusFirstError()
    return
  }
  emit('submit', { photos: photos.value, valueAnswer: props.asksValue ? valueAnswer.value : null })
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
        aria-labelledby="ugc-visit-title"
        tabindex="-1"
        class="flex h-dvh w-full flex-col bg-white shadow-2xl focus:outline-none sm:h-auto sm:max-h-[92dvh] sm:max-w-[560px] sm:overflow-hidden sm:rounded-2xl"
        data-testid="ugc-visit-dialog"
        @keydown="onKeydown"
      >
        <header class="flex items-start justify-between gap-3 px-4 pt-4 sm:px-6 sm:pt-5">
          <div class="flex min-w-0 flex-col gap-1">
            <h2 id="ugc-visit-title" class="text-lg font-bold leading-6 text-balance text-gray-900">Confirmer mon passage</h2>
            <p class="text-sm leading-5 break-words text-gray-500">{{ subtitle }}</p>
          </div>
          <button
            type="button"
            class="flex h-8 w-8 flex-none items-center justify-center rounded-lg text-gray-600 transition-colors hover:bg-gray-100 hover:text-gray-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 pointer-coarse:h-11 pointer-coarse:w-11"
            aria-label="Fermer"
            :disabled="isSubmitting"
            data-testid="ugc-visit-close"
            @click="requestClose"
          >
            <X class="h-4 w-4" aria-hidden="true" />
          </button>
        </header>

        <form
          id="ugc-visit-form"
          class="min-h-0 flex-1 space-y-5 overflow-y-auto overscroll-contain px-4 py-4 sm:px-6 sm:pt-5 sm:pb-5"
          novalidate
          @submit.prevent="submit"
        >
          <div data-testid="ugc-visit-photos">
            <!-- Même règle que les photos de réception : l'erreur s'affiche dans l'uploader partagé -->
            <ProductPhotosUpload
              v-model="photos"
              :max-photos="2"
              title="Photos de votre passage"
              hint="(obligatoire, 1 ou 2 prises sur place)"
              photo-label="Photo de votre passage"
              limit-noun="photos de votre passage"
              :error="photosError ?? undefined"
            />
          </div>

          <div v-if="asksValue">
            <UgcValueQuestion
              v-model="valueAnswer"
              :producer-name="producerName"
              :declared-value="declaredValue"
              :aria-describedby="answerError ? 'ugc-visit-answer-error' : undefined"
              :aria-invalid="answerError ? 'true' : undefined"
            />
            <p
              v-if="answerError"
              id="ugc-visit-answer-error"
              aria-live="polite"
              class="mt-1.5 flex items-start gap-1.5 text-[13px] leading-[18px] text-red-700"
              data-testid="ugc-visit-answer-error"
            >
              <CircleAlert class="mt-0.5 h-3.5 w-3.5 flex-none" aria-hidden="true" />
              {{ answerError }}
            </p>
            <div
              v-if="valueAnswer === 'no'"
              class="mt-3 flex items-start gap-2.5 rounded-lg border border-gray-200 bg-gray-50 px-3.5 py-3 text-sm leading-5 text-gray-700"
              data-testid="ugc-visit-answer-no"
            >
              <Info class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
              <p class="min-w-0">Un administrateur vérifiera la valeur. Votre deal continue normalement.</p>
            </div>
          </div>

          <section aria-labelledby="ugc-visit-after">
            <h3 id="ugc-visit-after" class="mb-2 text-sm font-semibold leading-5 text-gray-900">Après votre confirmation</h3>
            <p class="flex items-start gap-2.5 text-sm leading-5 text-gray-700">
              <Clock class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
              <span class="min-w-0">
                Vous avez {{ UGC_PRESTATION_ON_SITE_DAYS }}&nbsp;jours pour livrer la vidéo sur place. Votre passage ne
                peut être confirmé qu'une seule fois.
              </span>
            </p>
            <!-- Maquette F2 : le recours du Producteur (#321) -->
            <p class="mt-2 flex items-start gap-2.5 text-sm leading-5 text-gray-700" data-testid="ugc-visit-false-visit-notice">
              <Info class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
              <span class="min-w-0">
                {{ producerName || 'Le Producteur' }} voit vos photos et peut signaler une fausse confirmation pendant
                {{ UGC_FALSE_VISIT_DAYS }}&nbsp;jours.
              </span>
            </p>
          </section>
        </form>

        <footer class="border-t border-gray-100 px-4 pt-3 pb-[calc(1.5rem+env(safe-area-inset-bottom,0px))] sm:px-6 sm:py-4">
          <p v-if="failure" role="alert" class="mb-3 flex items-start gap-1.5 text-sm text-red-700" data-testid="ugc-visit-failure">
            <CircleAlert class="mt-0.5 h-4 w-4 flex-none" aria-hidden="true" />
            {{ failure }}
          </p>
          <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end sm:gap-2.5">
            <button
              type="button"
              class="min-h-11 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:text-gray-400"
              :disabled="isSubmitting"
              data-testid="ugc-visit-cancel"
              @click="requestClose"
            >
              Annuler
            </button>
            <button
              type="submit"
              form="ugc-visit-form"
              class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-weact-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-weact-700 active:bg-weact-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-progress"
              :disabled="isSubmitting"
              data-testid="ugc-visit-submit"
            >
              <Loader2 v-if="isSubmitting" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
              Confirmer mon passage
            </button>
          </div>
        </footer>
      </div>
    </div>
  </Teleport>
</template>
