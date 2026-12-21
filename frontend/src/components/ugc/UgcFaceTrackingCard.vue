<script setup lang="ts">
import { computed, ref } from 'vue'
import { BadgeCheck, CalendarX, Loader2, MapPinCheck, PackageCheck, PackageX, ShieldAlert, Truck } from 'lucide-vue-next'
import { formatBusinessDateTime } from '@/lib/dates'
import StatusPill from './StatusPill.vue'
import UgcFaceUploadPanel from './UgcFaceUploadPanel.vue'
import UgcBookingTimeline from './UgcBookingTimeline.vue'
import {
  PRESTATION_PERIOD_OVER_TITLE,
  VISIT_CLOSING_FACE_TEXT,
  prestationVisitPhase,
  visitOpensText,
  visitOverFaceText,
  type PrestationVisitPeriod,
} from './prestationPeriod'
import { activeUpload, isClosedByDispute, tunnelStatusToPillKind, UGC_PRESTATION_ON_SITE_DAYS, UGC_UNBOXING_DAYS, type Deliverable, type Shipment, type UgcUploadProgress } from './ugc'
import {
  UGC_DISPUTE_ALREADY_OPEN,
  UGC_DISPUTE_ALREADY_OPEN_TEXT,
  type UgcDisputeDamage,
  type UgcDisputePrestationRight,
  type UgcDisputeReport,
} from './ugcDispute'

// Carte de suivi Face (écran 8A, story 3.4) — présentationnel pur : l'API,
// la modal de confirmation et les toasts vivent dans les pages (D-3.4.a).
// 4.2 : la carte émet `upload: [file]` (upload-on-select) ; la validation,
// l'appel API et les toasts restent dans les pages (D-4.2.a/D-4.2.l).
const props = withDefaults(
  defineProps<{
    shipment: Shipment
    /** Étape timeline dérivée par la page (ugcTunnelStep / ugcCandidatureTunnelStep). */
    current: number
    isSubmitting?: boolean
    isUploading?: boolean
    uploadProgress?: UgcUploadProgress | null
    /** Livrables du deal (4.6) — review_note du bandeau de refus + start du chrono Avis (D-4.6.b). */
    deliverables?: Deliverable[]
    /** L'envoi de la vidéo est déjà proposé ailleurs sur la page (carte du litige). */
    hideUpload?: boolean
    /** Droit de signaler un produit non reçu, tel que l'API le donne ; sans lui, rien n'est proposé. */
    report?: UgcDisputeReport | null
    /** « Produit reçu » est déjà proposé ailleurs sur la page (carte du litige). */
    hideReceipt?: boolean
    /** Droit de signaler un produit abîmé ou différent (#314), tel que l'API le donne. */
    damage?: UgcDisputeDamage | null
    /** Argent du deal rendu au Producteur : la vidéo attendue ne sera pas payée. */
    unpaid?: boolean
    /** Deal clos hors litige (booking clos sans les vidéos) : ce libellé, neutre, remplace l'état de l'envoi. */
    closedLabel?: string | null
    /** Booking prestation (#320) : ni colis ni transporteur, la Face confirme son passage. */
    prestation?: boolean
    /** Droit de signaler une prestation non assurée (#321), tel que l'API le donne. */
    notProvided?: UgcDisputePrestationRight | null
    /** Son signalement « prestation non assurée » est ouvert : le passage ne se confirme plus. */
    visitBlocked?: boolean
    /** Période de validité de la prestation et clôture faute de passage. */
    period?: PrestationVisitPeriod | null
    /** Horloge de la page (ms) : le bouton s'ouvre et se ferme sans rechargement. */
    now?: number
    /** Le Producteur dans une phrase (« Spa Lumière »). */
    producerName?: string
  }>(),
  {
    isSubmitting: false,
    isUploading: false,
    uploadProgress: null,
    deliverables: () => [],
    hideUpload: false,
    report: null,
    hideReceipt: false,
    damage: null,
    unpaid: false,
    closedLabel: null,
    prestation: false,
    notProvided: null,
    visitBlocked: false,
    period: null,
    now: () => Date.now(),
    producerName: 'le Producteur',
  },
)

const emit = defineEmits<{
  'confirm-receipt': []
  'confirm-visit': []
  'report-not-received': []
  'report-damaged': []
  'report-not-provided': []
  upload: [file: File]
}>()

/** Sous 72 h après la réception : signaler, ou lire pourquoi pas tant qu'un autre litige est ouvert. */
const isDamageBlockedByOpenDispute = computed(() => props.damage?.blocked_reason === UGC_DISPUTE_ALREADY_OPEN)
const showDamage = computed(() => props.damage?.allowed === true || isDamageBlockedByOpenDispute.value)

/** Date d'ouverture du signalement ; null quand il est possible, ou qu'il ne le sera pas. */
const reportAvailableAt = computed(() =>
  props.report?.blocked_reason === 'too_early' ? props.report.available_at : null,
)

/** Prestation non assurée (#321) : jusqu'à la fin de la période, tant que le passage n'est pas confirmé. */
const isNotProvidedBlocked = computed(() => props.notProvided?.blocked_reason === UGC_DISPUTE_ALREADY_OPEN)
const showNotProvided = computed(() => props.notProvided?.allowed === true || isNotProvidedBlocked.value)

const visitPhase = computed(() => (props.period ? prestationVisitPhase(props.period, new Date(props.now)) : 'open'))
const isVisitOver = computed(() => visitPhase.value === 'over' || visitPhase.value === 'closing')
/** Pourquoi le passage ne se confirme pas maintenant ; null quand il se confirme. */
const visitPhaseText = computed<string | null>(() => {
  if (isVisitOver.value) {
    if (props.visitBlocked) return "Votre signalement est ouvert\u00A0: attendez la décision de l'administrateur."
    if (visitPhase.value === 'closing') return VISIT_CLOSING_FACE_TEXT
    return visitOverFaceText(props.producerName, props.period?.closesAt, props.notProvided?.allowed === true)
  }
  return visitPhase.value === 'before' && props.period?.startsOn ? visitOpensText(props.period.startsOn) : null
})
const isVisitDisabled = computed(() => props.visitBlocked || visitPhase.value === 'before')
const visitReasonIds = computed(() =>
  [visitPhase.value === 'before' ? 'ugc-visit-phase' : null, props.visitBlocked ? 'ugc-visit-blocked' : null]
    .filter(Boolean)
    .join(' ') || undefined,
)

/** Un autre litige est ouvert : le bouton reste là, grisé, avec la raison dessous. */
const isReportBlockedByOpenDispute = computed(() => props.report?.blocked_reason === UGC_DISPUTE_ALREADY_OPEN)

const headingRef = ref<HTMLHeadingElement | null>(null)
const uploadPanel = ref<InstanceType<typeof UgcFaceUploadPanel> | null>(null)

defineExpose({
  focus: () => headingRef.value?.focus(),
  openPicker: () => uploadPanel.value?.openPicker(),
})

const pillKind = computed(() => props.closedLabel ? 'closed' : tunnelStatusToPillKind(props.shipment.tunnel_status))
const isClosed = computed(() => isClosedByDispute(props.shipment) || !!props.closedLabel)
const isShipped = computed(() => props.shipment.tunnel_status === 'shipped')
const isAwaitingVisit = computed(() => props.shipment.tunnel_status === 'awaiting_visit')
const hasActiveUpload = computed(() => activeUpload(props.shipment, props.deliverables) !== null)

// --- Phase « en attente de validation » : Unboxing (4.2) OU Avis (4.6), même bloc. ---
const isUnboxingInReview = computed(() => props.shipment.tunnel_status === 'unboxing_in_review')
const isAvisInReview = computed(() => props.shipment.tunnel_status === 'avis_in_review')
const isInReview = computed(() => isUnboxingInReview.value || isAvisInReview.value)
const reviewTitle = computed(() => {
  if (isAvisInReview.value) return 'Vidéo Avis déposée'
  return props.prestation ? 'Vidéo sur place déposée' : 'Vidéo Unboxing déposée'
})
</script>

<template>
  <div class="@container rounded-xl border border-gray-200 bg-white p-5" data-testid="ugc-face-tracking-card">
    <div class="mb-4 flex items-center justify-between gap-3">
      <h2
        ref="headingRef"
        tabindex="-1"
        class="flex items-center gap-2 rounded-sm text-sm font-semibold text-gray-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2"
      >
        <MapPinCheck v-if="prestation" class="h-4 w-4 text-weact" aria-hidden="true" />
        <Truck v-else class="h-4 w-4 text-weact" aria-hidden="true" />
        {{ prestation ? 'Suivi de la prestation' : 'Suivi du colis' }}
      </h2>
      <StatusPill class="shrink-0" :kind="pillKind">{{ closedLabel || shipment.tunnel_status_label }}</StatusPill>
    </div>

    <!-- L'action d'abord, les étapes ensuite : côte à côte dès que la carte est assez large. -->
    <div class="flex flex-col gap-4" :class="{ '@xl:grid @xl:grid-cols-[230px_minmax(0,1fr)] @xl:items-start @xl:gap-7': !isClosed }">
      <div class="min-w-0 @xl:col-start-2">
        <dl class="space-y-2 text-sm">
          <div v-if="!prestation" class="flex justify-between gap-4">
            <dt class="shrink-0 text-gray-500">Transporteur</dt>
            <dd class="min-w-0 text-right font-medium break-words text-gray-900">{{ shipment.transporteur }}</dd>
          </div>
          <div v-if="!prestation" class="flex justify-between gap-4">
            <dt class="shrink-0 text-gray-500">Numéro de suivi</dt>
            <dd class="min-w-0 text-right font-medium break-words text-gray-900">{{ shipment.numero_suivi }}</dd>
          </div>
          <div v-if="shipment.shipped_at" class="flex justify-between gap-4">
            <dt class="shrink-0 text-gray-500">Expédié le</dt>
            <dd class="text-right font-medium text-gray-900">{{ formatBusinessDateTime(shipment.shipped_at, 'long') }}</dd>
          </div>
          <div v-if="shipment.recu_le" class="flex justify-between gap-4">
            <dt class="shrink-0 text-gray-500">{{ prestation ? 'Passage confirmé le' : 'Reçu le' }}</dt>
            <dd class="text-right font-medium text-gray-900">{{ formatBusinessDateTime(shipment.recu_le, 'long') }}</dd>
          </div>
        </dl>

        <p v-if="shipment.note_envoi" class="mt-3 rounded-lg bg-gray-50 p-3 text-sm break-words text-gray-700">{{ shipment.note_envoi }}</p>

        <!-- Étape 4 : « Produit reçu », et le signalement quand le colis n'arrive pas -->
        <div v-if="isShipped && !hideReceipt" class="mt-4 border-t border-gray-100 pt-4" data-testid="ugc-receipt-cta-zone">
          <p class="mb-3 text-[13px] leading-[18px] text-pretty text-gray-600">
            Confirmez seulement quand le produit est entre vos mains&nbsp;: vous aurez ensuite
            {{ UGC_UNBOXING_DAYS }}&nbsp;jours pour envoyer la vidéo Unboxing.
          </p>
          <button
            type="button"
            class="flex min-h-10 w-full items-center justify-center gap-2 rounded-lg bg-weact-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-weact-700 active:bg-weact-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-progress pointer-coarse:min-h-11"
            :disabled="isSubmitting"
            data-testid="confirm-receipt-btn"
            @click="emit('confirm-receipt')"
          >
            <Loader2 v-if="isSubmitting" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
            <PackageCheck v-else class="h-4 w-4" aria-hidden="true" />
            Produit reçu
          </button>
          <button
            v-if="report?.allowed || isReportBlockedByOpenDispute"
            type="button"
            class="mt-3 flex min-h-10 w-full items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:text-gray-400 disabled:hover:bg-white pointer-coarse:min-h-11"
            :disabled="isReportBlockedByOpenDispute"
            :aria-describedby="isReportBlockedByOpenDispute ? 'ugc-report-blocked' : undefined"
            data-testid="ugc-report-btn"
            @click="emit('report-not-received')"
          >
            <PackageX class="h-4 w-4" aria-hidden="true" />
            Signaler un produit non reçu
          </button>
          <p v-else-if="reportAvailableAt" class="mt-3 text-sm leading-5 text-pretty text-gray-700" data-testid="ugc-report-available-at">
            Le colis n'est pas arrivé&nbsp;? Vous pourrez le signaler à partir du
            <strong class="font-bold text-gray-900">{{ formatBusinessDateTime(reportAvailableAt, 'long') }}</strong>.
          </p>
          <p
            v-if="isReportBlockedByOpenDispute"
            id="ugc-report-blocked"
            class="mt-2 text-[13px] leading-[18px] text-pretty text-gray-600"
            data-testid="ugc-report-blocked"
          >
            {{ UGC_DISPUTE_ALREADY_OPEN_TEXT }}
          </p>
        </div>

        <!-- Prestation (#320) : la Face confirme son passage, avec 1 ou 2 photos -->
        <div v-if="isAwaitingVisit && !isClosed" data-testid="ugc-visit-cta-zone">
          <p
            v-if="visitPhaseText"
            id="ugc-visit-phase"
            class="text-pretty"
            :class="isVisitOver ? 'text-sm leading-5 text-gray-700' : 'mb-3 text-[13px] leading-[18px] text-gray-600'"
            data-testid="ugc-visit-phase"
          >
            <strong v-if="isVisitOver" class="font-semibold text-gray-900">{{ PRESTATION_PERIOD_OVER_TITLE }}.</strong>
            {{ visitPhaseText }}
          </p>
          <p v-else-if="!visitBlocked" class="mb-3 text-[13px] leading-[18px] text-pretty text-gray-600">
            Confirmez une fois la prestation reçue, pendant la période de validité&nbsp;: vous aurez ensuite
            {{ UGC_PRESTATION_ON_SITE_DAYS }}&nbsp;jours pour envoyer la vidéo sur place.
          </p>
          <button
            v-if="!isVisitOver"
            type="button"
            class="flex min-h-10 w-full items-center justify-center gap-2 rounded-lg bg-weact-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-weact-700 active:bg-weact-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 pointer-coarse:min-h-11"
            :class="isVisitDisabled ? 'disabled:cursor-not-allowed disabled:bg-gray-200 disabled:text-gray-500' : 'disabled:cursor-progress'"
            :disabled="isSubmitting || isVisitDisabled"
            :aria-describedby="visitReasonIds"
            data-testid="confirm-visit-btn"
            @click="emit('confirm-visit')"
          >
            <Loader2 v-if="isSubmitting" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
            <MapPinCheck v-else class="h-4 w-4" aria-hidden="true" />
            Confirmer mon passage
          </button>
          <p
            v-if="visitBlocked && !isVisitOver"
            id="ugc-visit-blocked"
            class="mt-2 text-[13px] leading-[18px] text-pretty text-gray-600"
            data-testid="ugc-visit-blocked"
          >
            Votre signalement est ouvert&nbsp;: retirez-le pour confirmer votre passage, ou attendez la décision.
          </p>
          <button
            v-if="showNotProvided"
            type="button"
            class="mt-3 flex min-h-10 w-full items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:text-gray-400 disabled:hover:bg-white pointer-coarse:min-h-11"
            :disabled="isNotProvidedBlocked"
            :aria-describedby="isNotProvidedBlocked ? 'ugc-not-provided-blocked' : undefined"
            data-testid="ugc-not-provided-btn"
            @click="emit('report-not-provided')"
          >
            <CalendarX class="h-4 w-4" aria-hidden="true" />
            Signaler une prestation non assurée
          </button>
          <p
            v-if="isNotProvidedBlocked"
            id="ugc-not-provided-blocked"
            class="mt-2 text-[13px] leading-[18px] text-pretty text-gray-600"
            data-testid="ugc-not-provided-blocked"
          >
            {{ UGC_DISPUTE_ALREADY_OPEN_TEXT }}
          </p>
        </div>

        <!-- Étape 5/6 : vidéo attendue, Unboxing puis Avis -->
        <UgcFaceUploadPanel
          v-else-if="hasActiveUpload && !hideUpload"
          ref="uploadPanel"
          class="mt-4"
          :shipment="shipment"
          :deliverables="deliverables"
          :is-uploading="isUploading"
          :upload-progress="uploadProgress"
          :unpaid="unpaid"
          :prestation="prestation"
          @upload="emit('upload', $event)"
        />

        <!-- Post-upload : livrable déposé, en attente de validation Producteur — Unboxing (4.2) ou Avis (4.6) -->
        <div
          v-else-if="isInReview"
          class="mt-4 flex items-start gap-3 rounded-lg border border-[rgba(25,132,150,0.3)] bg-[rgba(25,132,150,0.04)] p-3"
          data-testid="ugc-deliverable-review-section"
        >
          <BadgeCheck class="mt-0.5 h-5 w-5 shrink-0 text-weact" aria-hidden="true" />
          <div>
            <p class="text-sm font-semibold text-gray-900">{{ reviewTitle }}</p>
            <p class="mt-0.5 text-xs text-gray-600">
              <template v-if="shipment.deadlines_paused">Les délais sont arrêtés jusqu'à la décision de l'administrateur.</template>
              <template v-else>En attente de validation du Producteur (sous 48&nbsp;h). Vous recevrez une notification dès sa décision.</template>
            </p>
          </div>
        </div>

        <!-- Produit abîmé ou différent (#314) : sous 72 h après la réception -->
        <div v-if="showDamage && !isClosed" class="mt-4 border-t border-gray-100 pt-4" data-testid="ugc-damage-zone">
          <p class="mb-3 text-[13px] leading-[18px] text-pretty text-gray-600">
            Produit abîmé ou différent de l'annonce&nbsp;? Signalez-le<template v-if="damage?.deadline_at"> avant le <strong class="font-semibold text-gray-900">{{ formatBusinessDateTime(damage.deadline_at, 'long') }}</strong></template>&nbsp;: vos délais s'arrêteront.
          </p>
          <button
            type="button"
            class="flex min-h-10 w-full items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:text-gray-400 disabled:hover:bg-white pointer-coarse:min-h-11"
            :disabled="isDamageBlockedByOpenDispute"
            :aria-describedby="isDamageBlockedByOpenDispute ? 'ugc-damage-blocked' : undefined"
            data-testid="ugc-damage-btn"
            @click="emit('report-damaged')"
          >
            <ShieldAlert class="h-4 w-4" aria-hidden="true" />
            Signaler un produit abîmé
          </button>
          <p
            v-if="isDamageBlockedByOpenDispute"
            id="ugc-damage-blocked"
            class="mt-2 text-[13px] leading-[18px] text-pretty text-gray-600"
            data-testid="ugc-damage-blocked"
          >
            {{ UGC_DISPUTE_ALREADY_OPEN_TEXT }}
          </p>
        </div>
      </div>

      <!-- :overdue volontairement non bindée (defer review 3.2 — épics 4-5, D-3.4.j). -->
      <UgcBookingTimeline
        v-if="!isClosed"
        :current="current"
        :prestation="prestation"
        variant="vertical"
        class="border-t border-gray-100 pt-4 @xl:col-start-1 @xl:row-start-1 @xl:border-t-0 @xl:pt-0"
      />
    </div>
  </div>
</template>
