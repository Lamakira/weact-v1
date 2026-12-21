<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { CircleAlert, Loader2, TriangleAlert, X } from 'lucide-vue-next'
import { useModalFocusTrap } from '@/composables/useModalFocusTrap'
import PriceProofList from '@/components/ugc/PriceProofList.vue'
import ProductPhotoGallery from '@/components/ugc/ProductPhotoGallery.vue'
import { ofName } from '@/components/ugc/ugcDisputeText'
import { formatBusinessDateTime } from '@/lib/dates'
import { formatMoney, formatNumber } from '@/utils/money'
import type { AdminReliabilityReport, ReliabilityReportDecision } from '../services/adminReliabilityReportsApi'

/**
 * Classer un signalement de fiabilité (#317, maquette A4) : la preuve de prix, les photos de
 * réception et la valeur déclarée, puis « Écart prouvé » ou « Écart non prouvé », avec une note
 * facultative. Un signalement déjà classé s'affiche en lecture seule.
 *
 * Écart prouvé (#318) : la valeur réelle est exigée ; la fenêtre annonce la commission sur la
 * valeur réelle et le complément dû (grille lue au serveur), puis la sanction qui suivra.
 * Un complément encore à payer peut être annulé (fenêtre AdminSupplementCancelDialog, ouverte par la page).
 */
const NOTE_MAX = 1000

const props = defineProps<{
  report: AdminReliabilityReport
  isSubmitting: boolean
  /** Échec de l'envoi ou décision refusée : rien n'est enregistré. */
  submitError: string | null
}>()

const emit = defineEmits<{
  close: []
  decide: [status: ReliabilityReportDecision, note: string, actualValue: number | null]
  cancelSupplement: []
}>()

const ACTUAL_REQUIRED = 'Indiquez la valeur réelle constatée, en F CFA.'

const choice = ref<ReliabilityReportDecision | null>(null)
const note = ref('')
const choiceError = ref<string | null>(null)
const dialogRef = ref<HTMLDivElement | null>(null)
const choicesRef = ref<HTMLFieldSetElement | null>(null)
const actualInput = ref('')
const actualError = ref<string | null>(null)
const actualRef = ref<HTMLInputElement | null>(null)
const { prepareModalFocus, restoreFocus, trapModalFocus } = useModalFocusTrap()

onMounted(() => prepareModalFocus(dialogRef))
onBeforeUnmount(restoreFocus)

const isOpen = computed(() => props.report.status === 'open')
const producerName = computed(() => props.report.producer.display_name)
const faceName = computed(() => props.report.face.display_name)
const title = computed(() => props.report.deal?.product_name || 'Signalement de fiabilité')
const noteLength = computed(() => [...note.value.trim()].length)
const noteError = computed(() =>
  noteLength.value > NOTE_MAX ? `La note ne peut pas dépasser ${formatNumber(NOTE_MAX)} caractères.` : null,
)
/** Valeur réelle saisie, chiffres seuls (« 120 000 » → 120000), null si vide. */
const actualValue = computed<number | null>(() => {
  const digits = actualInput.value.replace(/\D/g, '')
  return digits === '' ? null : Number(digits)
})
const commissionOnActual = computed<number | null>(() => {
  if (!props.report.supplement_applies || actualValue.value === null) return null
  const { rate, floor } = props.report.commission_rule
  return Math.max(floor, Math.round(actualValue.value * rate))
})
const isAboveDeclared = computed(() => (actualValue.value ?? 0) > (props.report.declared_value ?? 0))
/** Commission non réglée, avant le minimum sous lequel le serveur ne demande rien. */
const commissionGap = computed<number>(() => {
  if (commissionOnActual.value === null || !isAboveDeclared.value) return 0
  return Math.max(0, commissionOnActual.value - (props.report.deal?.commission ?? 0))
})
const supplement = computed<number>(() =>
  commissionGap.value < props.report.commission_rule.supplement_min ? 0 : commissionGap.value,
)
/** Pourquoi rien n'est demandé, null quand un complément est dû. */
const noSupplementReason = computed<string | null>(() => {
  if (commissionOnActual.value === null || supplement.value > 0) return null
  if (!isAboveDeclared.value) return 'La valeur réelle n\'est pas plus haute que la valeur déclarée\u00A0: rien n\'est demandé.'
  if (commissionGap.value === 0) return 'La commission payée couvre déjà la valeur réelle\u00A0: rien n\'est demandé.'
  return `La différence est de ${formatMoney(commissionGap.value)}, sous le minimum de ${formatMoney(props.report.commission_rule.supplement_min)}\u00A0: rien n'est demandé.`
})
/** Sanction annoncée : le compte d'écarts du Producteur une fois celui-ci enregistré. */
const sanction = computed(() => {
  const gaps = props.report.gaps_in_window + 1
  const unpaid = supplement.value > 0 ? ' Il ne peut plus proposer d\'UGC tant que le complément n\'est pas payé.' : ''
  if (gaps === 1) return `Premier écart prouvé ${ofName(producerName.value)}\u00A0: il reçoit un avertissement.${unpaid}`
  const rank = gaps === 2 ? 'Deuxième' : `${gaps}e`
  return `${rank} écart prouvé ${ofName(producerName.value)} en 12\u00A0mois\u00A0: il ne peut plus proposer d'UGC.${unpaid}`
})
const SUPPLEMENT_STATUS_LABELS = { pending: 'à payer', paid: 'payé', cancelled: 'annulé', refunded: 'rendu' } as const
const supplementLabel = computed(() => {
  const due = props.report.supplement
  if (due === null) return null
  return `${formatMoney(due.amount)}, ${SUPPLEMENT_STATUS_LABELS[due.status]}`
})
const cancelledText = computed(() => {
  const due = props.report.supplement
  if (!due?.cancelled_at) return null
  const reason = due.cancelled_by_admin ? 'par un administrateur' : 'commission du deal rendue'
  return `${formatBusinessDateTime(due.cancelled_at, 'long')}, ${reason}`
})
const refundedText = computed(() => {
  const due = props.report.supplement
  if (!due?.refunded_at) return null
  return `${formatBusinessDateTime(due.refunded_at, 'long')}, avec la commission du deal`
})
// Le bouton « Annuler le complément » disparaît avec l'annulation : le focus reste dans la fiche.
watch(
  () => props.report.supplement?.can_cancel ?? false,
  async (canCancel) => {
    if (canCancel) return
    await nextTick()
    dialogRef.value?.focus()
  },
)

const submitLabel = computed(() => {
  if (choice.value === 'proven') return 'Enregistrer\u00A0: écart prouvé'
  if (choice.value === 'not_proven') return 'Enregistrer\u00A0: écart non prouvé'
  return 'Enregistrer'
})

const choices = computed(() => [
  { value: 'proven' as const, title: 'Écart prouvé', hint: 'Compte pour les sanctions sur 12 mois' },
  { value: 'not_proven' as const, title: 'Écart non prouvé', hint: `Rien ne change pour ${producerName.value}` },
])

async function submit(): Promise<void> {
  if (props.isSubmitting || noteError.value !== null) return
  if (choice.value === null) {
    choiceError.value = 'Choisissez « Écart prouvé » ou « Écart non prouvé ».'
    await nextTick()
    choicesRef.value?.querySelector('input')?.focus()
    return
  }
  if (choice.value === 'proven' && actualValue.value === null) {
    actualError.value = ACTUAL_REQUIRED
    await nextTick()
    actualRef.value?.focus()
    return
  }
  emit('decide', choice.value, note.value.trim(), choice.value === 'proven' ? actualValue.value : null)
}

function onActualInput(): void {
  actualError.value = null
}

function select(value: ReliabilityReportDecision): void {
  choice.value = value
  choiceError.value = null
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
    <div class="fixed inset-0 z-[200] bg-black/50 sm:flex sm:items-center sm:justify-center sm:p-4">
      <div
        ref="dialogRef"
        role="dialog"
        aria-modal="true"
        aria-labelledby="reliability-dialog-title"
        tabindex="-1"
        class="flex h-dvh w-full flex-col bg-white text-dash shadow-2xl focus:outline-none sm:h-auto sm:max-h-[92dvh] sm:max-w-[560px] sm:overflow-hidden sm:rounded-2xl"
        data-testid="reliability-dialog"
        @keydown="onKeydown"
      >
        <header class="flex items-start justify-between gap-3 border-b border-line px-4 py-3 sm:border-b-0 sm:px-6 sm:pt-5 sm:pb-0">
          <div class="min-w-0">
            <h2 id="reliability-dialog-title" class="break-words text-lg font-bold text-ink text-balance">{{ title }}</h2>
            <p class="mt-1 text-dash text-ink-2">{{ producerName }} · signalé par {{ faceName }}</p>
          </div>
          <button
            type="button"
            class="flex h-8 w-8 flex-none items-center justify-center rounded-lg text-ink-2 transition-colors hover:bg-gray-100 hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 pointer-coarse:h-11 pointer-coarse:w-11"
            aria-label="Fermer"
            :disabled="isSubmitting"
            data-testid="reliability-dialog-close"
            @click="requestClose"
          >
            <X class="h-4 w-4" aria-hidden="true" />
          </button>
        </header>

        <div class="min-h-0 flex-1 space-y-5 overflow-y-auto overscroll-contain px-4 py-4 sm:px-6 sm:py-5">
          <PriceProofList v-if="report.price_proofs.length > 0" :proofs="report.price_proofs" :owner-name="producerName" />
          <p v-else class="text-dash text-ink-2" data-testid="reliability-no-proof">Aucune preuve de prix jointe.</p>

          <ProductPhotoGallery
            v-if="report.reception_photos.length > 0"
            :photos="report.reception_photos"
            title="Photos de réception"
            photo-label="Photo de réception"
            large
          />

          <dl class="space-y-2 rounded-lg bg-gray-50 px-3.5 py-3">
            <div class="flex justify-between gap-4">
              <dt class="flex-none text-ink-2">Valeur déclarée</dt>
              <dd class="min-w-0 text-right font-medium tabular-nums text-ink" data-testid="reliability-declared-value">
                {{ report.declared_value === null ? 'Non renseignée' : formatMoney(report.declared_value) }}
              </dd>
            </div>
            <div class="flex justify-between gap-4">
              <dt class="flex-none text-ink-2">Réponse {{ ofName(faceName) }}</dt>
              <dd class="min-w-0 text-right font-medium text-ink">« {{ report.answer_label }} »</dd>
            </div>
            <div v-if="report.deal?.commission != null" class="flex justify-between gap-4">
              <dt class="flex-none text-ink-2">Commission payée</dt>
              <dd class="min-w-0 text-right font-medium tabular-nums text-ink">{{ formatMoney(report.deal.commission) }}</dd>
            </div>
          </dl>

          <template v-if="isOpen">
            <fieldset ref="choicesRef" class="min-w-0 border-0 p-0" data-testid="reliability-choices">
              <legend class="mb-2 p-0 text-dash font-semibold text-ink">Votre conclusion</legend>
              <div class="flex flex-col gap-2">
                <label
                  v-for="option in choices"
                  :key="option.value"
                  class="flex min-h-11 cursor-pointer items-start gap-2.5 rounded-lg border px-3 py-2.5 text-dash text-ink transition-colors has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-weact-600 has-[:focus-visible]:ring-offset-2"
                  :class="choice === option.value ? 'border-weact bg-weact-50' : 'border-gray-300 bg-white hover:bg-gray-50'"
                  :data-testid="`reliability-choice-${option.value}`"
                >
                  <input
                    type="radio"
                    name="reliability-choice"
                    :value="option.value"
                    :checked="choice === option.value"
                    :disabled="isSubmitting"
                    class="mt-px h-[18px] w-[18px] flex-none accent-weact focus:outline-none"
                    :aria-describedby="choiceError ? 'reliability-choice-error' : undefined"
                    @change="select(option.value)"
                  />
                  <span class="flex min-w-0 flex-col gap-0.5">
                    <span class="font-semibold">{{ option.title }}</span>
                    <span class="text-[13px] leading-[18px] text-ink-2">{{ option.hint }}</span>
                  </span>
                </label>
              </div>
              <p v-if="choiceError" id="reliability-choice-error" class="mt-1.5 flex items-start gap-1.5 text-xs text-red-700">
                <CircleAlert class="mt-px h-3.5 w-3.5 flex-none" aria-hidden="true" />
                {{ choiceError }}
              </p>
            </fieldset>

            <template v-if="choice === 'proven'">
              <div data-testid="reliability-actual">
                <label for="reliability-actual-value" class="block text-dash font-semibold text-ink">Valeur réelle constatée</label>
                <p id="reliability-actual-hint" class="mt-1 text-[13px] leading-[18px] text-ink-2">
                  <template v-if="report.supplement_applies">Si elle est plus haute que la valeur déclarée, {{ producerName }} peut devoir un complément.</template>
                  <template v-else>La commission de ce deal ne dépend pas de la valeur déclarée seule&nbsp;: pas de complément.</template>
                </p>
                <div
                  class="mt-2 flex min-h-11 items-center gap-2 rounded-lg border bg-white px-3 focus-within:ring-2"
                  :class="actualError ? 'border-red-600 focus-within:ring-red-600' : 'border-gray-500 focus-within:ring-weact-600'"
                >
                  <input
                    id="reliability-actual-value"
                    ref="actualRef"
                    v-model="actualInput"
                    type="text"
                    inputmode="numeric"
                    name="reliability-actual-value"
                    autocomplete="off"
                    placeholder="120 000"
                    class="min-w-0 flex-1 border-0 bg-transparent p-0 text-base tabular-nums text-ink focus:outline-none"
                    :aria-invalid="actualError ? 'true' : undefined"
                    :aria-describedby="actualError ? 'reliability-actual-error reliability-actual-hint' : 'reliability-actual-hint'"
                    :readonly="isSubmitting"
                    data-testid="reliability-actual-value"
                    @input="onActualInput"
                  />
                  <span class="whitespace-nowrap text-dash text-ink-2">F CFA</span>
                </div>
                <p v-if="actualError" id="reliability-actual-error" class="mt-1.5 flex items-start gap-1.5 text-xs text-red-700">
                  <CircleAlert class="mt-px h-3.5 w-3.5 flex-none" aria-hidden="true" />
                  {{ actualError }}
                </p>
              </div>

              <dl v-if="commissionOnActual !== null" class="space-y-2 rounded-lg bg-gray-50 px-3.5 py-3" data-testid="reliability-supplement">
                <div class="flex justify-between gap-4">
                  <dt class="flex-none text-ink-2">Commission sur la valeur réelle</dt>
                  <dd class="min-w-0 text-right font-medium tabular-nums text-ink">{{ formatMoney(commissionOnActual) }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                  <dt class="flex-none text-ink-2">Complément dû</dt>
                  <dd class="min-w-0 text-right tabular-nums text-ink"><strong>{{ formatMoney(supplement) }}</strong></dd>
                </div>
              </dl>
              <p v-if="noSupplementReason" class="text-dash text-ink-2" data-testid="reliability-supplement-none">{{ noSupplementReason }}</p>

              <p
                class="flex items-start gap-2.5 rounded-lg border border-amber-300 bg-amber-100 px-3.5 py-3 text-dash text-amber-800"
                data-testid="reliability-sanction"
              >
                <TriangleAlert class="mt-0.5 h-4 w-4 flex-none" aria-hidden="true" />
                <span class="min-w-0">{{ sanction }}</span>
              </p>
            </template>

            <div>
              <label for="reliability-note" class="block text-dash font-semibold text-ink">Note</label>
              <p id="reliability-note-hint" class="mt-1 text-xs text-ink-2">Facultative, visible des administrateurs seulement.</p>
              <textarea
                id="reliability-note"
                v-model="note"
                name="reliability-note"
                rows="3"
                class="mt-2 block w-full rounded-lg border bg-white px-3 py-2 text-base text-ink focus-visible:outline-none focus-visible:ring-2 sm:text-dash"
                :class="noteError ? 'border-red-600 focus-visible:ring-red-600' : 'border-gray-500 focus-visible:ring-weact-600'"
                :aria-invalid="noteError ? 'true' : undefined"
                :aria-describedby="noteError ? 'reliability-note-error reliability-note-hint' : 'reliability-note-hint'"
                :readonly="isSubmitting"
                data-testid="reliability-note"
              />
              <p v-if="noteError" id="reliability-note-error" class="mt-1.5 flex items-start gap-1.5 text-xs text-red-700">
                <CircleAlert class="mt-px h-3.5 w-3.5 flex-none" aria-hidden="true" />
                {{ noteError }}
              </p>
              <p class="mt-1.5 text-right text-xs text-ink-2">{{ formatNumber(noteLength) }} / {{ formatNumber(NOTE_MAX) }}</p>
            </div>

            <p class="font-semibold text-ink">Ce classement est définitif.</p>
          </template>

          <dl v-else class="space-y-2 rounded-lg border border-line px-3.5 py-3" data-testid="reliability-decision">
            <div class="flex justify-between gap-4">
              <dt class="flex-none text-ink-2">Classement</dt>
              <dd class="min-w-0 text-right font-semibold text-ink">{{ report.status_label }}</dd>
            </div>
            <div v-if="report.decided_at" class="flex justify-between gap-4">
              <dt class="flex-none text-ink-2">Le</dt>
              <dd class="min-w-0 text-right text-ink">
                {{ formatBusinessDateTime(report.decided_at, 'long') }}<template v-if="report.decided_by_name">, par {{ report.decided_by_name }}</template>
              </dd>
            </div>
            <div v-if="report.actual_value !== null" class="flex justify-between gap-4">
              <dt class="flex-none text-ink-2">Valeur réelle</dt>
              <dd class="min-w-0 text-right tabular-nums text-ink">{{ formatMoney(report.actual_value) }}</dd>
            </div>
            <div v-if="supplementLabel" class="flex justify-between gap-4">
              <dt class="flex-none text-ink-2">Complément</dt>
              <dd class="min-w-0 text-right tabular-nums text-ink">{{ supplementLabel }}</dd>
            </div>
            <div v-if="cancelledText" class="flex justify-between gap-4">
              <dt class="flex-none text-ink-2">Annulé le</dt>
              <dd class="min-w-0 text-right text-ink">{{ cancelledText }}</dd>
            </div>
            <div v-if="refundedText" class="flex justify-between gap-4">
              <dt class="flex-none text-ink-2">Rendu le</dt>
              <dd class="min-w-0 text-right text-ink">{{ refundedText }}</dd>
            </div>
            <div v-if="report.supplement?.cancel_note" class="pt-1">
              <dt class="text-ink-2">Motif de l'annulation</dt>
              <dd class="mt-1 whitespace-pre-line break-words text-ink">{{ report.supplement.cancel_note }}</dd>
            </div>
            <div v-if="report.admin_note" class="pt-1">
              <dt class="text-ink-2">Note</dt>
              <dd class="mt-1 whitespace-pre-line break-words text-ink">{{ report.admin_note }}</dd>
            </div>
          </dl>
        </div>

        <footer class="border-t border-line px-4 pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom,0px))] sm:px-6 sm:py-4">
          <p v-if="submitError" role="alert" class="mb-3 flex items-start gap-1.5 text-dash text-red-700" data-testid="reliability-submit-error">
            <CircleAlert class="mt-0.5 h-4 w-4 flex-none" aria-hidden="true" />
            {{ submitError }}
          </p>
          <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end sm:gap-2.5">
            <button
              type="button"
              class="min-h-10 rounded-lg border border-gray-300 px-4 text-dash font-semibold text-ink transition-colors hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:text-gray-400 max-sm:min-h-11 pointer-coarse:min-h-11"
              :disabled="isSubmitting"
              data-testid="reliability-cancel"
              @click="requestClose"
            >
              {{ isOpen ? 'Annuler' : 'Fermer' }}
            </button>
            <button
              v-if="report.supplement?.can_cancel"
              type="button"
              class="min-h-10 rounded-lg border border-red-300 bg-white px-4 text-dash font-semibold text-red-700 transition-colors hover:bg-red-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red-600 focus-visible:ring-offset-2 max-sm:min-h-11 pointer-coarse:min-h-11"
              data-testid="reliability-cancel-supplement"
              @click="emit('cancelSupplement')"
            >
              Annuler le complément…
            </button>
            <button
              v-if="isOpen"
              type="button"
              class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-weact-600 px-4 text-dash font-semibold text-white transition-colors hover:bg-weact-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-progress max-sm:min-h-11 pointer-coarse:min-h-11"
              :disabled="isSubmitting"
              data-testid="reliability-submit"
              @click="submit"
            >
              <Loader2 v-if="isSubmitting" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
              {{ submitLabel }}
            </button>
          </div>
        </footer>
      </div>
    </div>
  </Teleport>
</template>
