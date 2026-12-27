<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { CalendarClock, Check, CircleAlert, Gavel, Info, Loader2, Lock, PackageCheck, X } from 'lucide-vue-next'
import { useModalFocusTrap } from '@/composables/useModalFocusTrap'
import { useDismissOnDeactivate } from '@/composables/useDismissOnDeactivate'
import type { UgcContestErrors } from '@/composables/useUgcDispute'
import { formatBusinessDateTime, formatBusinessLastMoment } from '@/lib/dates'
import { formatNumber } from '@/utils/money'
import type { Shipment } from './ugc'
import {
  UGC_DISPUTE_REASONS,
  UGC_FALSE_VISIT_HOME_REASONS,
  UGC_FALSE_VISIT_REASONS,
  UGC_NOT_PROVIDED_HOME_REASONS,
  UGC_NOT_PROVIDED_REASONS,
  type UgcContestPayload,
  type UgcDisputeReasonCode,
  type UgcPrestationDisputeKind,
  type UgcPrestationDisputePayload,
  type UgcReportPayload,
} from './ugcDispute'

/**
 * Ouverture d'un litige UGC : contestation de la réception par le Producteur ou, avec
 * `notReceived`, signalement d'un produit non reçu par la Face (un message, pas de motif), ou avec
 * `prestation`, litige d'un booking prestation (#321, maquettes P4 et F6 : un motif et un message) ou d'une
 * place de mission (#340, R2 et R4).
 * Plein écran au téléphone, fenêtre sur ordinateur. Reste monté : fermer la fenêtre garde le
 * brouillon jusqu'à l'envoi.
 */
const MAX_LENGTH = 1000

const props = defineProps<{
  isOpen: boolean
  /** Rappel du deal : « Coffret karité · Aïcha Dossou ». */
  subtitle: string
  /** Prénom de la Face, pour la contestation. */
  faceName?: string
  /** Fait du formulaire un signalement : l'envoi rappelé, et le Producteur à nommer. */
  notReceived?: { shipment: Shipment; producerName: string } | null
  /**
   * Litige d'une prestation : `otherName`, l'autre partie dans une phrase (« Aïcha », « Spa Lumière ») ;
   * `deadlineAt`, fin du droit, 48 h après la période de validité (prestation non assurée) ; `isPlace`, place
   * d'une mission et non booking ; `atHome`, prestation à domicile.
   */
  prestation?: { kind: UgcPrestationDisputeKind; otherName: string; deadlineAt: string | null; isPlace?: boolean; atHome?: boolean } | null
  isSubmitting: boolean
  /** Saisie refusée par le serveur, champ par champ. */
  serverErrors: UgcContestErrors
  /** Échec de l'envoi : rien n'est enregistré. */
  failure: string | null
}>()

const emit = defineEmits<{
  close: []
  submit: [payload: UgcContestPayload]
  'submit-report': [payload: UgcReportPayload]
  'submit-prestation': [payload: UgcPrestationDisputePayload]
}>()

/** Préfixe des identifiants : les formulaires peuvent vivre sur la même page. */
const uid = computed(() => {
  if (props.prestation) return props.prestation.kind === 'false_visit' ? 'ugc-false-visit' : 'ugc-not-provided'
  return props.notReceived ? 'ugc-report' : 'ugc-contest'
})

const isFalseVisit = computed(() => props.prestation?.kind === 'false_visit')
const title = computed(() => {
  if (props.prestation) return isFalseVisit.value ? 'Signaler une fausse confirmation' : 'Signaler une prestation non assurée'
  return props.notReceived ? 'Signaler un produit non reçu' : 'Contester la réception'
})
/** Motifs offerts ; celui de la Face qui n'est pas venue porte son prénom (maquette P4). */
const reasons = computed(() => {
  if (!props.prestation) return UGC_DISPUTE_REASONS.map(({ value, label }) => ({ value, label }))
  const name = props.prestation.otherName.replace(/^./u, (letter) => letter.toUpperCase())
  const list = props.prestation.atHome
    ? isFalseVisit.value ? UGC_FALSE_VISIT_HOME_REASONS : UGC_NOT_PROVIDED_HOME_REASONS
    : isFalseVisit.value ? UGC_FALSE_VISIT_REASONS : UGC_NOT_PROVIDED_REASONS
  return list.map((option) => ({ value: option.value, label: option.named ? option.named(name) : option.label }))
})

const reason = ref<UgcDisputeReasonCode | string | null>(null)
const message = ref('')
const errors = reactive<UgcContestErrors>({ reason: null, message: null })

const dialogRef = ref<HTMLDivElement | null>(null)
const messageRef = ref<HTMLTextAreaElement | null>(null)
const { prepareModalFocus, restoreFocus, trapModalFocus } = useModalFocusTrap()

watch(
  () => props.isOpen,
  (open) => {
    if (open) void prepareModalFocus(dialogRef)
    else restoreFocus()
  },
)
onBeforeUnmount(() => {
  if (props.isOpen) restoreFocus()
})
useDismissOnDeactivate(() => props.isOpen, () => emit('close'))

/** En tête de phrase : « la Face », repli sans prénom, prend sa majuscule. */
const faceSubject = computed(() => (props.faceName ?? '').replace(/^./u, (letter) => letter.toUpperCase()))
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
  else if (errors.message !== null) messageRef.value?.focus()
}

watch(
  () => props.serverErrors,
  (server) => {
    if (server.reason === null && server.message === null) return
    Object.assign(errors, server)
    void focusFirstError()
  },
)

// Une erreur disparaît dès que le champ redevient valable.
watch(reason, () => {
  errors.reason = null
})
watch(message, () => {
  if (errors.message !== null) errors.message = messageError()
})

function submit(): void {
  if (props.isSubmitting) return
  errors.message = messageError()
  if (props.notReceived) {
    if (errors.message !== null) void focusFirstError()
    else emit('submit-report', { message: message.value.trim() })
    return
  }
  errors.reason = reason.value === null ? 'Choisissez un motif.' : null
  if (reason.value === null || errors.message !== null) {
    void focusFirstError()
    return
  }
  if (props.prestation) {
    emit('submit-prestation', { reason: reason.value, message: message.value.trim() })
    return
  }
  emit('submit', { reason: reason.value as UgcDisputeReasonCode, message: message.value.trim() })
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
        :aria-labelledby="`${uid}-form-title`"
        tabindex="-1"
        class="flex h-dvh w-full flex-col bg-white shadow-2xl focus:outline-none sm:h-auto sm:max-h-[92dvh] sm:max-w-[560px] sm:overflow-hidden sm:rounded-2xl"
        :data-testid="`${uid}-dialog`"
        @keydown="onKeydown"
      >
        <header class="flex items-center gap-3 border-b border-gray-200 px-4 py-3 sm:items-start sm:justify-between sm:border-b-0 sm:px-6 sm:pt-5 sm:pb-0">
          <h2 :id="`${uid}-form-title`" class="min-w-0 text-lg font-bold leading-6 text-gray-900">
            {{ title }}
          </h2>
          <button
            type="button"
            class="flex h-8 w-8 flex-none items-center justify-center rounded-lg text-gray-600 transition-colors hover:bg-gray-100 hover:text-gray-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 max-sm:order-first max-sm:-ml-2 pointer-coarse:h-11 pointer-coarse:w-11"
            aria-label="Fermer"
            :disabled="isSubmitting"
            @click="requestClose"
            data-testid="ugc-dispute-form-close"
          >
            <X class="h-4 w-4 max-sm:h-5 max-sm:w-5" aria-hidden="true" />
          </button>
        </header>

        <form
          :id="`${uid}-form`"
          class="min-h-0 flex-1 space-y-5 overflow-y-auto overscroll-contain px-4 py-4 sm:px-6 sm:pt-0.5 sm:pb-5"
          novalidate
          @submit.prevent="submit"
        >
          <p class="text-sm leading-5 break-words text-gray-500">{{ subtitle }}</p>

          <dl v-if="notReceived" class="space-y-1.5 rounded-lg bg-gray-50 px-3.5 py-3 text-sm leading-5">
            <div class="flex justify-between gap-4">
              <dt class="shrink-0 text-gray-500">Transporteur</dt>
              <dd class="min-w-0 text-right font-medium break-words text-gray-900">{{ notReceived.shipment.transporteur }}</dd>
            </div>
            <div class="flex justify-between gap-4">
              <dt class="shrink-0 text-gray-500">Numéro de suivi</dt>
              <dd class="min-w-0 text-right font-medium break-words text-gray-900">{{ notReceived.shipment.numero_suivi }}</dd>
            </div>
            <div v-if="notReceived.shipment.shipped_at" class="flex justify-between gap-4">
              <dt class="shrink-0 text-gray-500">Expédié le</dt>
              <dd class="text-right font-medium text-gray-900">{{ formatBusinessDateTime(notReceived.shipment.shipped_at, 'long') }}</dd>
            </div>
          </dl>

          <fieldset
            v-else
            role="radiogroup"
            aria-labelledby="ugc-contest-reason-legend"
            aria-required="true"
            :aria-invalid="errors.reason ? 'true' : undefined"
            :aria-describedby="errors.reason ? 'ugc-contest-reason-error' : undefined"
          >
            <legend id="ugc-contest-reason-legend" class="mb-2 text-sm font-bold leading-5 text-gray-900">
              {{ prestation && !isFalseVisit ? 'Que s’est-il passé' : 'Quel est le problème' }}&nbsp;?
            </legend>
            <div class="space-y-2">
              <label
                v-for="option in reasons"
                :key="option.value"
                class="flex min-h-11 cursor-pointer items-center gap-2.5 rounded-lg border px-3 py-2 text-sm leading-5 text-gray-900 transition-colors has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-weact-600 has-[:focus-visible]:ring-offset-2"
                :class="reason === option.value ? 'border-weact-600 bg-weact-50' : 'border-gray-300 bg-white hover:bg-gray-50'"
              >
                <input
                  v-model="reason"
                  type="radio"
                  name="ugc-contest-reason"
                  :value="option.value"
                  class="h-[18px] w-[18px] flex-none accent-weact-600 focus:outline-none"
                  :disabled="isSubmitting"
                  :data-testid="`ugc-dispute-form-reason-${option.value}`"
                />
                <span class="min-w-0">{{ option.label }}</span>
              </label>
            </div>
            <p v-if="errors.reason" id="ugc-contest-reason-error" class="mt-1.5 flex items-start gap-1.5 text-[13px] leading-[18px] text-red-700">
              <CircleAlert class="mt-0.5 h-3.5 w-3.5 flex-none" aria-hidden="true" />
              {{ errors.reason }}
            </p>
          </fieldset>

          <div>
            <label :for="`${uid}-message`" class="block text-sm font-bold leading-5 text-gray-900">
              <template v-if="notReceived">Que s'est-il passé&nbsp;?</template>
              <template v-else>Expliquez le problème</template>
            </label>
            <p :id="`${uid}-hint`" class="mt-1 text-[13px] leading-[18px] text-pretty text-gray-500">
              <template v-if="notReceived">
                Dites si le transporteur vous a contacté et où le colis devait arriver. Seul l'administrateur lit ce message.
              </template>
              <template v-else-if="prestation">
                Seul l'administrateur lit ce message&nbsp;; {{ prestation.otherName }} verra le motif.
              </template>
              <template v-else>
                Décrivez ce que vous avez envoyé et ce que montrent les photos. Seul l'administrateur lit ce message&nbsp;;
                {{ faceName }} verra le motif.
              </template>
            </p>
            <textarea
              :id="`${uid}-message`"
              ref="messageRef"
              v-model="message"
              :name="`${uid}-message`"
              rows="4"
              aria-required="true"
              class="mt-1.5 block w-full rounded-lg border bg-white px-3 py-2 text-base text-gray-900 focus-visible:outline-none focus-visible:ring-2 sm:text-sm"
              :class="errors.message ? 'border-red-600 focus-visible:ring-red-600' : 'border-gray-500 focus-visible:ring-weact-600'"
              :aria-invalid="errors.message ? 'true' : undefined"
              :aria-describedby="errors.message ? `${uid}-message-error ${uid}-hint` : `${uid}-hint`"
              :readonly="isSubmitting"
              data-testid="ugc-dispute-form-message"
            />
            <p v-if="errors.message" :id="`${uid}-message-error`" class="mt-1.5 flex items-start gap-1.5 text-[13px] leading-[18px] text-red-700">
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

          <section :aria-labelledby="`${uid}-after`">
            <h3 :id="`${uid}-after`" class="mb-2 text-sm font-bold leading-5 text-gray-900">Après votre envoi</h3>
            <ul v-if="notReceived" class="flex flex-col gap-2 text-sm leading-5 text-gray-700">
              <li class="flex items-start gap-2.5">
                <Gavel class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
                <span class="min-w-0">Un administrateur vérifie avec vous et {{ notReceived.producerName }}, puis tranche.</span>
              </li>
              <li class="flex items-start gap-2.5">
                <PackageCheck class="mt-0.5 h-4 w-4 shrink-0 text-emerald-700" aria-hidden="true" />
                <span class="min-w-0">Si le colis arrive entre-temps, confirmez la réception&nbsp;: le litige se fermera.</span>
              </li>
              <li class="flex items-start gap-2.5">
                <Info class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
                <span class="min-w-0">Vous ne pouvez faire ce signalement qu'une seule fois pour ce deal.</span>
              </li>
            </ul>
            <ul v-else-if="prestation && !isFalseVisit" class="flex flex-col gap-2 text-sm leading-5 text-gray-700" data-testid="ugc-not-provided-after">
              <li class="flex items-start gap-2.5">
                <Gavel class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
                <span class="min-w-0">Un administrateur vérifie avec vous et {{ prestation.otherName }}, puis tranche.</span>
              </li>
              <li v-if="prestation.deadlineAt" class="flex items-start gap-2.5">
                <CalendarClock class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
                <span class="min-w-0">Possible jusqu'au {{ formatBusinessLastMoment(prestation.deadlineAt) }}, 48&nbsp;h après la fin de la période de validité.</span>
              </li>
            </ul>
            <ul v-else class="flex flex-col gap-2 text-sm leading-5 text-gray-700">
              <li class="flex items-start gap-2.5">
                <Gavel class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
                <span class="min-w-0">Un administrateur compare les photos et tranche.</span>
              </li>
              <li class="flex items-start gap-2.5">
                <Check class="mt-0.5 h-4 w-4 shrink-0 text-emerald-700" aria-hidden="true" />
                <span class="min-w-0">{{ faceSubject }} peut continuer à livrer ses vidéos. Ses délais ne changent pas.</span>
              </li>
              <li class="flex items-start gap-2.5">
                <Lock class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
                <span class="min-w-0">Vous ne pourrez pas valider sa vidéo Avis avant la décision.</span>
              </li>
              <li class="flex items-start gap-2.5">
                <Info class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
                <span class="min-w-0">
                  {{ prestation ? `Vous ne pouvez faire ce signalement qu’une seule fois pour ${prestation.isPlace ? 'cette place' : 'ce deal'}.` : 'Vous ne pouvez contester cette réception qu\'une seule fois.' }}
                </span>
              </li>
            </ul>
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
              data-testid="ugc-dispute-form-cancel"
            >
              Annuler
            </button>
            <button
              type="button"
              class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-weact-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-weact-700 active:bg-weact-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-progress max-sm:min-h-11"
              :disabled="isSubmitting"
              :data-testid="`${uid}-submit`"
              @click="submit"
            >
              <Loader2 v-if="isSubmitting" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
              {{ notReceived || prestation ? 'Envoyer le signalement' : 'Envoyer la contestation' }}
            </button>
          </div>
        </footer>
      </div>
    </div>
  </Teleport>
</template>
