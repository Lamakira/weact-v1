<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { CircleAlert, Gavel, Info, Loader2, Pause, X } from 'lucide-vue-next'
import { useModalFocusTrap } from '@/composables/useModalFocusTrap'
import { useDismissOnDeactivate } from '@/composables/useDismissOnDeactivate'
import type { UgcContestErrors } from '@/composables/useUgcDispute'
import { formatBusinessDateTime } from '@/lib/dates'
import { formatNumber } from '@/utils/money'
import ProductPhotosUpload from './ProductPhotosUpload.vue'
import {
  UGC_DAMAGE_PHOTOS_MAX,
  UGC_DAMAGE_REASONS,
  type UgcDamagePayload,
  type UgcDamageReasonCode,
} from './ugcDispute'
import { formatPausedDuration } from './ugcDisputeText'

/**
 * Signalement d'un produit abîmé ou différent par la Face (#314, maquettes F4) : un motif, 1 ou 2
 * photos et un message. Plein écran au téléphone, fenêtre sur ordinateur. Reste monté : fermer la
 * fenêtre garde le brouillon jusqu'à l'envoi.
 */
const MAX_LENGTH = 1000

const props = defineProps<{
  isOpen: boolean
  /** Rappel du deal : « Coffret karité · Nala Cosmétiques ». */
  subtitle: string
  /** Le Producteur dans une phrase : « Nala Cosmétiques », ou « le Producteur ». */
  producerName: string
  /** Fin des 72 h après la réception (API). */
  deadlineAt: string | null
  /** Vidéo attendue (« Unboxing », « Avis ») et son échéance (API), pour dire le temps qui attendra la Face. */
  video: { kind: string; deadlineAt: string } | null
  isSubmitting: boolean
  /** Saisie refusée par le serveur, champ par champ. */
  serverErrors: UgcContestErrors
  /** Échec de l'envoi : rien n'est enregistré. */
  failure: string | null
}>()

const emit = defineEmits<{
  close: []
  submit: [payload: UgcDamagePayload]
}>()

const reason = ref<UgcDamageReasonCode | null>(null)
const photos = ref<File[]>([])
const message = ref('')
const errors = reactive<Required<UgcContestErrors>>({ reason: null, message: null, photos: null })

const dialogRef = ref<HTMLDivElement | null>(null)
const messageRef = ref<HTMLTextAreaElement | null>(null)
const photosRef = ref<HTMLDivElement | null>(null)
const { prepareModalFocus, restoreFocus, trapModalFocus } = useModalFocusTrap()

/** Temps qui attendra la Face, lu à l'ouverture de la fenêtre. */
const openedAt = ref(Date.now())

watch(
  () => props.isOpen,
  (open) => {
    if (open) {
      openedAt.value = Date.now()
      void prepareModalFocus(dialogRef)
    } else restoreFocus()
  },
)
onBeforeUnmount(() => {
  if (props.isOpen) restoreFocus()
})
useDismissOnDeactivate(() => props.isOpen, () => emit('close'))

const timeLeft = computed(() => {
  if (!props.video) return null
  const seconds = Math.floor((new Date(props.video.deadlineAt).getTime() - openedAt.value) / 1000)
  return seconds > 0 ? formatPausedDuration(seconds, 'long') : null
})
/** Même comptage que le serveur : en caractères, pas en unités UTF-16. */
const length = computed(() => [...message.value.trim()].length)

function messageError(): string | null {
  if (length.value === 0) return "Écrivez un message pour que l'administrateur puisse trancher."
  if (length.value > MAX_LENGTH) return `Le message ne peut pas dépasser ${formatNumber(MAX_LENGTH)} caractères.`
  return null
}

async function focusFirstError(): Promise<void> {
  await nextTick()
  if (errors.reason !== null) dialogRef.value?.querySelector<HTMLInputElement>('input[type="radio"]')?.focus()
  else if (errors.photos !== null) photosRef.value?.querySelector<HTMLButtonElement>('button')?.focus()
  else if (errors.message !== null) messageRef.value?.focus()
}

watch(
  () => props.serverErrors,
  (server) => {
    if (server.reason === null && server.message === null && !server.photos) return
    Object.assign(errors, { reason: server.reason, message: server.message, photos: server.photos ?? null })
    void focusFirstError()
  },
)

// Une erreur disparaît dès que le champ redevient valable.
watch(reason, () => {
  errors.reason = null
})
watch(photos, (files) => {
  if (files.length > 0) errors.photos = null
})
watch(message, () => {
  if (errors.message !== null) errors.message = messageError()
})

function submit(): void {
  if (props.isSubmitting) return
  errors.reason = reason.value === null ? 'Choisissez un motif.' : null
  errors.photos = photos.value.length === 0 ? 'Ajoutez une photo qui montre le problème.' : null
  errors.message = messageError()
  if (reason.value === null || errors.photos !== null || errors.message !== null) {
    void focusFirstError()
    return
  }
  emit('submit', { reason: reason.value, message: message.value.trim(), photos: [...photos.value] })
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
    submit()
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
        aria-labelledby="ugc-damage-form-title"
        tabindex="-1"
        class="flex h-dvh w-full flex-col bg-white shadow-2xl focus:outline-none sm:h-auto sm:max-h-[92dvh] sm:max-w-[560px] sm:overflow-hidden sm:rounded-2xl"
        data-testid="ugc-damage-dialog"
        @keydown="onKeydown"
      >
        <header class="flex items-center gap-3 border-b border-gray-200 px-4 py-3 sm:items-start sm:justify-between sm:border-b-0 sm:px-6 sm:pt-5 sm:pb-0">
          <h2 id="ugc-damage-form-title" class="min-w-0 text-lg font-bold leading-6 text-balance text-gray-900">
            Signaler un produit abîmé ou différent
          </h2>
          <button
            type="button"
            class="flex h-8 w-8 flex-none items-center justify-center rounded-lg text-gray-600 transition-colors hover:bg-gray-100 hover:text-gray-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 max-sm:order-first max-sm:-ml-2 pointer-coarse:h-11 pointer-coarse:w-11"
            aria-label="Fermer"
            :disabled="isSubmitting"
            @click="requestClose"
            data-testid="ugc-damage-close"
          >
            <X class="h-4 w-4 max-sm:h-5 max-sm:w-5" aria-hidden="true" />
          </button>
        </header>

        <form
          id="ugc-damage-form"
          class="min-h-0 flex-1 space-y-5 overflow-y-auto overscroll-contain px-4 py-4 sm:px-6 sm:pt-0.5 sm:pb-5"
          novalidate
          @submit.prevent="submit"
        >
          <p class="text-sm leading-5 break-words text-gray-500">{{ subtitle }}</p>

          <fieldset
            role="radiogroup"
            aria-labelledby="ugc-damage-reason-legend"
            aria-required="true"
            :aria-invalid="errors.reason ? 'true' : undefined"
            :aria-describedby="errors.reason ? 'ugc-damage-reason-error' : undefined"
          >
            <legend id="ugc-damage-reason-legend" class="mb-2 text-sm font-bold leading-5 text-gray-900">Quel est le problème&nbsp;?</legend>
            <div class="space-y-2">
              <label
                v-for="option in UGC_DAMAGE_REASONS"
                :key="option.value"
                class="flex min-h-11 cursor-pointer items-center gap-2.5 rounded-lg border px-3 py-2 text-sm leading-5 text-gray-900 transition-colors has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-weact-600 has-[:focus-visible]:ring-offset-2"
                :class="reason === option.value ? 'border-weact-600 bg-weact-50' : 'border-gray-300 bg-white hover:bg-gray-50'"
              >
                <input
                  v-model="reason"
                  type="radio"
                  name="ugc-damage-reason"
                  :value="option.value"
                  class="h-[18px] w-[18px] flex-none accent-weact-600 focus:outline-none"
                  :disabled="isSubmitting"
                  :data-testid="`ugc-damage-reason-${option.value}`"
                />
                <span class="min-w-0">{{ option.label }}</span>
              </label>
            </div>
            <p v-if="errors.reason" id="ugc-damage-reason-error" class="mt-1.5 flex items-start gap-1.5 text-[13px] leading-[18px] text-red-700">
              <CircleAlert class="mt-0.5 h-3.5 w-3.5 flex-none" aria-hidden="true" />
              {{ errors.reason }}
            </p>
          </fieldset>

          <div ref="photosRef">
            <ProductPhotosUpload
              v-model="photos"
              :max-photos="UGC_DAMAGE_PHOTOS_MAX"
              title="Photo du problème"
              :hint="`(obligatoire, ${UGC_DAMAGE_PHOTOS_MAX} max) Montrez ce qui ne va pas.`"
              :error="errors.photos ?? undefined"
            />
          </div>

          <div>
            <label for="ugc-damage-message" class="block text-sm font-bold leading-5 text-gray-900">Expliquez le problème</label>
            <p id="ugc-damage-hint" class="mt-1 text-[13px] leading-[18px] text-pretty text-gray-500">
              Seul l'administrateur lit ce message&nbsp;; {{ producerName }} verra le motif.
            </p>
            <textarea
              id="ugc-damage-message"
              ref="messageRef"
              v-model="message"
              name="ugc-damage-message"
              rows="3"
              aria-required="true"
              class="mt-1.5 block w-full rounded-lg border bg-white px-3 py-2 text-base text-gray-900 focus-visible:outline-none focus-visible:ring-2 sm:text-sm"
              :class="errors.message ? 'border-red-600 focus-visible:ring-red-600' : 'border-gray-500 focus-visible:ring-weact-600'"
              :aria-invalid="errors.message ? 'true' : undefined"
              :aria-describedby="errors.message ? 'ugc-damage-message-error ugc-damage-hint' : 'ugc-damage-hint'"
              :readonly="isSubmitting"
              data-testid="ugc-damage-message"
            />
            <p v-if="errors.message" id="ugc-damage-message-error" class="mt-1.5 flex items-start gap-1.5 text-[13px] leading-[18px] text-red-700">
              <CircleAlert class="mt-0.5 h-3.5 w-3.5 flex-none" aria-hidden="true" />
              {{ errors.message }}
            </p>
            <p class="mt-1.5 flex justify-between gap-3 text-xs text-gray-500">
              <span>Obligatoire</span>
              <span :class="{ 'font-semibold text-red-700': length > MAX_LENGTH }">
                {{ formatNumber(length) }} / {{ formatNumber(MAX_LENGTH) }}
              </span>
            </p>
          </div>

          <section aria-labelledby="ugc-damage-after">
            <h3 id="ugc-damage-after" class="mb-2 text-sm font-bold leading-5 text-gray-900">Après votre envoi</h3>
            <ul class="flex flex-col gap-2 text-sm leading-5 text-gray-700">
              <li class="flex items-start gap-2.5" data-testid="ugc-damage-pause">
                <Pause class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
                <span v-if="timeLeft && video" class="min-w-0">
                  Vos délais s'arrêtent. Il vous reste {{ timeLeft }} pour la vidéo {{ video.kind }}&nbsp;: ce temps vous attend.
                </span>
                <span v-else class="min-w-0">Vos délais s'arrêtent pendant que l'administrateur tranche.</span>
              </li>
              <li class="flex items-start gap-2.5">
                <Gavel class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
                <span class="min-w-0">Un administrateur tranche. Si {{ producerName }} a raison, vous repartez du temps qui vous restait.</span>
              </li>
              <li class="flex items-start gap-2.5">
                <Info class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
                <span class="min-w-0">Vous pouvez retirer votre signalement tant que l'administrateur n'a pas tranché.</span>
              </li>
            </ul>
            <p v-if="deadlineAt" class="mt-3 text-[13px] leading-[18px] text-pretty text-gray-600" data-testid="ugc-damage-deadline">
              Possible jusqu'au {{ formatBusinessDateTime(deadlineAt, 'long') }}, 72&nbsp;h après votre réception.
            </p>
          </section>
        </form>

        <footer class="border-t border-gray-200 px-4 pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom,0px))] sm:px-6 sm:py-4">
          <p v-if="failure" role="alert" class="mb-3 flex items-start gap-1.5 text-sm text-red-700">
            <CircleAlert class="mt-0.5 h-4 w-4 flex-none" aria-hidden="true" />
            {{ failure }}
          </p>
          <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end sm:gap-2.5">
            <button
              type="button"
              class="min-h-10 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:text-gray-400 max-sm:min-h-11"
              :disabled="isSubmitting"
              @click="requestClose"
              data-testid="ugc-damage-cancel"
            >
              Annuler
            </button>
            <button
              type="button"
              class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-weact-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-weact-700 active:bg-weact-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-progress max-sm:min-h-11"
              :disabled="isSubmitting"
              data-testid="ugc-damage-submit"
              @click="submit"
            >
              <Loader2 v-if="isSubmitting" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
              Envoyer le signalement
            </button>
          </div>
        </footer>
      </div>
    </div>
  </Teleport>
</template>
