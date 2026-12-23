<script setup lang="ts">
import { formatMoney } from '@/utils/money'
/**
 * FaceMissionHub (lot C5) — la page mission comme point central de la Face une fois la candidature posée.
 *
 * En-tête (statut + UNE action principale), barre d'étapes, carte principale (brief, détails, chat,
 * blocs UGC) et bloc « Et ensuite ? ». Sur mobile (< 640 px) l'action principale vit dans une barre
 * collée en bas. Présentationnel : la page parente porte les appels réseau et reçoit les actions via emits.
 *
 * Mouvement (principes Emil Kowalski) : uniquement transform / opacity / filter, ease-out fort,
 * supprimé ou réduit sous prefers-reduced-motion. Le CSS de mouvement est scopé ici.
 */
import { computed, onMounted, ref } from 'vue'
import { Calendar, MapPin, Wallet, MessageCircle, Lock, Clock, Check, ShieldCheck, Star, Loader2, UploadCloud } from 'lucide-vue-next'
import {
  PriceProofList,
  ProductPhotoGallery,
  UgcDisputeCard,
  UgcFaceTrackingCard,
  UgcFaceUploadPanel,
  UgcLateReceipt,
  UgcNotProvidedAction,
  UgcVisitAction,
  PAY_RETURNED_LABEL,
  candidatureDisputeAnchor,
  isClosedByDispute,
  isNotProvidedReported,
} from '@/components/ugc'
import type { Shipment, UgcUploadProgress } from '@/components/ugc'
import { useDealDispute } from '@/composables/useDealDispute'
import { useSharedNow } from '@/composables/useSharedNow'
import { UgcMissionPrestation, UgcMissionStats, UgcDeliverablesPreview } from '@/features/mission/components'
import PushMomentCard from '@/features/notification/components/PushMomentCard.vue'
import MissionAbsenceContestBlock from '@/features/candidature/components/MissionAbsenceContestBlock.vue'
import MissionRatingDialog from '@/features/candidature/components/MissionRatingDialog.vue'
import type { MissionRating } from '@/features/candidature/types'
import RatingDisplay from '@/components/RatingDisplay.vue'
import MissionImageTermsCard from '@/features/imageContract/components/MissionImageTermsCard.vue'
import ImageContractCard from '@/features/imageContract/components/ImageContractCard.vue'
import ImageContractCodeNotice from '@/features/imageContract/components/ImageContractCodeNotice.vue'
import { formatMissionDurationForDisplay } from '@/features/mission/constants/missionDuration'
import { deriveFaceHubState, formatRemaining, formatShortDate } from '@/features/candidature/utils/faceMissionHub'
import type { HubActionKey, HubTone } from '@/features/candidature/utils/faceMissionHub'
import { isPrestationMission, type Mission, type MissionCandidature } from '@/features/mission/types'
import {
  VISIT_REPORTED_FACE_TEXT,
  isPrestationPeriodOver,
  prestationVisitPhase,
  visitClosingFaceText,
  visitOverFaceText,
} from '@/components/ugc/prestationPeriod'
import PrestationPlaceFacts from '@/components/ugc/PrestationPlaceFacts.vue'
import PrestationConfirmCard from '@/features/candidature/components/PrestationConfirmCard.vue'
import PrestationRenounceAction from '@/features/candidature/components/PrestationRenounceAction.vue'
import PrestationWaitingCard from '@/features/candidature/components/PrestationWaitingCard.vue'
import { producerInSentence } from '@/features/candidature/utils/prestationPlace'
import MissionDateChangeFaceBlock from '@/features/dateChange/components/MissionDateChangeFaceBlock.vue'
import { isFaceDateChange, type FaceMissionDateChange, type MissionDateDecision } from '@/features/dateChange/types'

const props = defineProps<{
  mission: Mission
  candidature: MissionCandidature
  isUgc: boolean
  producerName: string
  /** Une action réseau de la page est en cours : l'action principale est désactivée. */
  busy: boolean
  showFaceTrackingCard: boolean
  candidatureShipment: Shipment | null
  ugcTrackingStep: number
  isSubmittingReceipt: boolean
  isUploadingDeliverable: boolean
  uploadProgress: UgcUploadProgress | null
  /** La Face doit signer le contrat d'image pour confirmer : l'action devient « Lire, signer et confirmer ». */
  mustSign?: boolean
  /** Retrait de son signalement de produit abîmé (#314) : envoi en cours, puis échec éventuel. */
  isWithdrawingDispute?: boolean
  disputeWithdrawFailure?: string | null
}>()

const emit = defineEmits<{
  action: [key: HubActionKey]
  'confirm-receipt': []
  /** Prestation (#336) : la Face ouvre la confirmation de son passage. */
  'confirm-visit': []
  'report-not-received': []
  'report-damaged': []
  /** Prestation (#340) : la Face ouvre le signalement d'une prestation non assurée. */
  'report-not-provided': []
  'withdraw-dispute': []
  upload: [file: File]
  contested: []
  /** La Face a renoncé à sa place prestation, ou ne le peut plus (#337) : la page relit la mission. */
  renounced: []
  /** La Face vient de noter le producteur : la page peut relire la mission en silence. */
  rated: [rating: MissionRating]
  /** Réponse de la Face au changement de date (la page porte l'appel réseau). */
  'date-change-respond': [decision: MissionDateDecision]
}>()

// Notation donnée dans cette session : prime sur le payload tant que la page n'a pas relu la mission.
const localRating = ref<MissionRating | null>(null)
const myRating = computed(() => localRating.value ?? props.candidature.my_rating ?? null)
const ratingOpen = ref(false)

// Horloge partagée : comptes à rebours et fin de la période d'une prestation, recalculés chaque minute.
const sharedNow = useSharedNow()
const now = computed(() => new Date(sharedNow.value))

// Mission prestation (#335) : la carte de la place porte le titre, la phrase et l'échéance de « Et ensuite ? ».
const isPrestation = computed(() => isPrestationMission(props.mission))
const showPrestationConfirm = computed(
  () => isPrestation.value
    && props.candidature.status === 'accepted'
    && !isPrestationPeriodOver(props.mission.validity_ends_on, now.value),
)
const showPrestationWaiting = computed(
  () => isPrestation.value
    && props.candidature.status === 'confirmed'
    && props.candidatureShipment?.tunnel_status === 'awaiting_visit',
)
const notProvided = computed(() => props.candidature.ugc_dispute?.not_provided ?? null)
// Fin du droit de signaler et clôture faute de passage : le même instant, 48 h après la période (API).
const visitPhase = computed(() =>
  prestationVisitPhase(
    { startsOn: props.mission.validity_starts_on, endsOn: props.mission.validity_ends_on, closesAt: notProvided.value?.deadline_at },
    now.value,
  ),
)
const hasPrestationCard = computed(() => showPrestationConfirm.value || showPrestationWaiting.value)

const hub = computed(() =>
  deriveFaceHubState(
    props.mission,
    localRating.value ? { ...props.candidature, can_rate: false } : props.candidature,
    { isUgc: props.isUgc, producerName: props.producerName, mustSign: props.mustSign, now: now.value },
  ),
)

// Conditions d'image : visibles tant que la Face n'a pas de contrat et que sa candidature est encore en jeu.
const showImageTerms = computed(
  () =>
    !!props.mission.image_terms
    && !props.candidature.image_contract
    && ['pending', 'accepted'].includes(props.candidature.status),
)
const codeNoticeProps = computed(() =>
  props.mission.image_terms?.requires_guardian
    ? {
        title: 'Le code part à votre parent ou tuteur',
        text: 'Il reçoit le contrat et le code par e-mail. Sans ce code, votre participation ne peut pas être confirmée.',
      }
    : {},
)

// Litige UGC (#273) : tout vient du bloc `ugc_dispute` de la candidature.
const { dispute, isRecordedUploadDue, isDisputeLeading, isReportOpen, isUploadInDisputeCard, disputeReader } =
  useDealDispute(() => ({
    role: 'face',
    deal: props.candidature,
    isActive: ['confirmed', 'in_progress'].includes(props.candidature.status),
    dealNoun: isPrestation.value ? 'place' : 'deal',
    otherName: pushProducerName.value,
    expectedAmount: props.candidature.montant_face_recoit ?? null,
    isPeriodOver: showPrestationWaiting.value && isPrestationPeriodOver(props.mission.validity_ends_on, now.value),
  }))
const isVisitBlocked = computed(() => isNotProvidedReported(dispute.value))
/** Période finie : ce qui attend la Face ; null tant que le passage peut encore se confirmer. */
const visitOverText = computed<string | null>(() => {
  if (visitPhase.value !== 'over' && visitPhase.value !== 'closing') return null
  if (isVisitBlocked.value) return VISIT_REPORTED_FACE_TEXT
  // Sans ses droits, la page ne sait pas si elle peut encore signaler : elle n'annonce rien.
  if (notProvided.value === null) return null
  if (visitPhase.value === 'closing') return visitClosingFaceText('place')
  const producer = producerInSentence(props.producerName) ?? 'le Producteur'
  return visitOverFaceText('place', producer, notProvided.value.deadline_at, notProvided.value.allowed)
})
const disputeAnchor = computed(() => candidatureDisputeAnchor(props.candidature.id))
const disputeUploadPanel = ref<InstanceType<typeof UgcFaceUploadPanel> | null>(null)
const disputeCard = ref<InstanceType<typeof UgcDisputeCard> | null>(null)
const trackingCard = ref<InstanceType<typeof UgcFaceTrackingCard> | null>(null)
const title = ref<HTMLHeadingElement | null>(null)

// Après une action, le bouton utilisé disparaît : la page envoie le focus à ce qui le remplace.
defineExpose({
  focusDispute: () => (disputeCard.value ?? trackingCard.value)?.focus(),
  focusTracking: () => trackingCard.value?.focus(),
  focusTitle: () => title.value?.focus(),
})

/** Le dépôt de la vidéo n'existe qu'une fois : dans la carte du litige, ou dans le suivi. */
function openUploadPicker(): void {
  if (isUploadInDisputeCard.value) disputeUploadPanel.value?.openPicker()
  else trackingCard.value?.openPicker()
}
/** Barre du téléphone : l'action que le titre annonce. */
const barAction = computed(() => hub.value.barAction ?? hub.value.action)

/** Action indisponible : un appel de la page, la réception ou la vidéo est en cours d'envoi. */
function isBusy(key: HubActionKey): boolean {
  return props.busy
    || (key === 'upload' && props.isUploadingDeliverable)
    || ((key === 'receipt' || key === 'visit') && props.isSubmittingReceipt)
}

function onAction(key: HubActionKey): void {
  if (key === 'upload') {
    openUploadPicker()
    return
  }
  if (key === 'receipt') {
    emit('confirm-receipt')
    return
  }
  if (key === 'visit') {
    emit('confirm-visit')
    return
  }
  if (key === 'rate') {
    ratingOpen.value = true
    return
  }
  emit('action', key)
}

function onRated(rating: MissionRating): void {
  localRating.value = rating
  ratingOpen.value = false
  emit('rated', rating)
}

// Changement de date : la Face voit sa ligne de réponse ; le montant est celui que la page connaît déjà.
const dateChange = computed<FaceMissionDateChange | null>(() => {
  const value = props.mission.date_change
  return isFaceDateChange(value) ? value : null
})
// Réponse attendue : la pastille le dit. Face retirée : plus aucun montant à lui annoncer.
const hubPill = computed(() =>
  dateChange.value?.can_respond ? { label: 'Réponse attendue', tone: 'warn' as const } : hub.value.pill,
)
const hasLeftAfterDateChange = computed(
  () => dateChange.value?.status === 'withdrawn' || dateChange.value?.status === 'expired',
)
const dateChangeAmount = computed(() => props.candidature.montant_face_recoit ?? props.mission.budget ?? null)

const remaining = computed(() =>
  hub.value.next.deadline ? formatRemaining(hub.value.next.deadline, now.value) : '',
)

// Le fondu de changement d'action ne joue pas au premier rendu, seulement quand la clé change.
const swapEnabled = ref(false)
onMounted(() => {
  swapEnabled.value = true
})

// Remplissage de la barre : 0 → 1 sur l'ensemble des étapes ; la transition CSS anime le changement.
const fillRatio = computed(() => {
  const last = hub.value.steps.length - 1
  return Math.min(hub.value.currentStep, last) / last
})

const stepStates = computed(() =>
  hub.value.steps.map((name, i) => ({
    name,
    done: i < hub.value.currentStep,
    now: i === hub.value.currentStep,
  })),
)

const toneClasses: Record<HubTone, string> = {
  info: 'bg-primary-50 text-primary-600',
  warn: 'bg-amber-50 text-amber-800',
  ok: 'bg-emerald-50 text-emerald-700',
  mute: 'border border-border bg-muted text-muted-foreground',
}

const eyebrow = computed(() => `${props.producerName} · Mission ${props.isUgc ? 'UGC' : 'standard'}`)
const shootDate = computed(() => formatShortDate(props.mission.date_tournage))

// Deal UGC payant en retard : l'argent est rendu au Producteur, la Face finit sans être payée.
const isPayReturned = computed(() => props.isUgc && props.candidature.face_pay_returned === true)

// « Vous recevrez » seulement quand le net est connu (place payée) ; sinon on reste sur le brut proposé.
const moneyLabel = computed(() => {
  const net = props.candidature.montant_face_recoit
  if (!props.isUgc) {
    if (net != null) {
      const status = props.candidature.status
      if (status === 'completed') return `Vous avez reçu ${formatMoney(net)}`
      if (['rejected', 'cancelled', 'expired'].includes(status)) return `Montant prévu ${formatMoney(net)}`
      return `Vous recevrez ${formatMoney(net)}`
    }
    return `Rémunération proposée ${formatMoney(props.mission.budget)}`
  }
  const cash = props.mission.montant_remuneration
  const offered = isPrestation.value ? 'Prestation offerte' : 'Produit offert'
  const product = props.mission.nom_produit
    ? `${offered} : ${props.mission.nom_produit}`
    : isPrestation.value ? offered : 'Dotation produit'
  if (isPayReturned.value) return `${product} · ${PAY_RETURNED_LABEL}`
  return cash ? `${product} + ${formatMoney(cash)}` : product
})

const producer = computed(() => props.mission.producer)
const producerAvatarUrl = computed(() => producer.value?.profile_photo_url || producer.value?.thumbnail_url || null)
const producerInitials = computed(() => props.producerName.charAt(0).toUpperCase())

// Nom neutre de repli (« Producteur ») : la carte utilise alors sa formulation générique.
const pushProducerName = computed(() =>
  ['Producteur', 'Producteur inconnu'].includes(props.producerName) ? null : props.producerName,
)

const chatTarget = computed(() =>
  hub.value.chatOpen
    ? { name: 'face-conversation', params: { conversationId: props.candidature.conversation_id as string } }
    : null,
)
</script>

<template>
  <div class="hub pb-32 sm:pb-0" data-testid="face-mission-hub">
    <!-- En-tête : eyebrow, titre, statut + méta ; l'action principale à droite (desktop) -->
    <header class="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-[1fr_auto] sm:gap-x-5">
      <div class="min-w-0">
        <p class="text-xs text-muted-foreground" data-testid="hub-eyebrow">{{ eyebrow }}</p>
        <h1 ref="title" tabindex="-1" class="focus:outline-none text-lg font-bold leading-tight text-foreground [text-wrap:balance] sm:text-[22px]">
          {{ mission.titre }}
        </h1>
        <div class="mt-1.5 flex flex-wrap items-center gap-x-3.5 gap-y-1.5 text-[13px] text-muted-foreground">
          <span
            class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap"
            :class="toneClasses[hubPill.tone]"
            data-testid="hub-pill"
            :data-tone="hubPill.tone"
          >
            <span class="h-1.5 w-1.5 rounded-full bg-current" aria-hidden="true" />
            {{ hubPill.label }}
          </span>
          <span v-if="!isUgc && shootDate" class="inline-flex items-center gap-1.5" data-testid="hub-date">
            <Calendar class="h-3.5 w-3.5" aria-hidden="true" />Tournage {{ shootDate }}
          </span>
          <span v-if="!isUgc && mission.lieu" class="inline-flex items-center gap-1.5">
            <MapPin class="h-3.5 w-3.5" aria-hidden="true" />{{ mission.lieu }}
          </span>
          <span v-if="!hasLeftAfterDateChange" class="inline-flex items-center gap-1.5" data-testid="hub-money">
            <Wallet class="h-3.5 w-3.5" aria-hidden="true" />{{ moneyLabel }}
          </span>
        </div>
      </div>

      <!-- « Choisir une vidéo » est déjà dans la carte juste dessous -->
      <div v-if="!isRecordedUploadDue" class="hidden items-start sm:flex">
        <button
          :key="hub.action.key"
          type="button"
          class="hub-btn inline-flex flex-col items-center justify-center rounded-[9px] border px-4 py-2 text-sm font-semibold disabled:cursor-not-allowed disabled:opacity-60"
          :class="[
            hub.action.kind === 'primary'
              ? 'hub-btn--primary border-primary bg-primary text-primary-foreground'
              : 'hub-btn--ghost border-border bg-card text-muted-foreground',
            swapEnabled && 'hub-swap',
          ]"
          :disabled="isBusy(hub.action.key)"
          data-testid="hub-action-desktop"
          @click="onAction(hub.action.key)"
        >
          <span>{{ hub.action.label }}</span>
          <span v-if="hub.action.sub" class="text-xs font-medium opacity-85">{{ hub.action.sub }}</span>
        </button>
      </div>
    </header>

    <!-- Signature à faire : encadré du code juste au-dessus de l'action -->
    <ImageContractCodeNotice v-if="mustSign" v-bind="codeNoticeProps" class="mb-4" />

    <!-- Changement de date du tournage : juste au-dessus de la barre d'étapes -->
    <MissionDateChangeFaceBlock
      v-if="dateChange"
      :date-change="dateChange"
      :amount="dateChangeAmount"
      :now="now"
      :busy="busy"
      @respond="emit('date-change-respond', $event)"
    />

    <!-- Barre d'étapes : sans objet sur un deal clos par litige -->
    <nav v-if="!isClosedByDispute(candidatureShipment)" class="mb-4 rounded-[10px] border border-border bg-card px-4 py-3.5 max-sm:pb-9" aria-label="Étapes" data-testid="hub-steps">
      <ol class="relative grid" :style="{ gridTemplateColumns: `repeat(${hub.steps.length}, 1fr)` }">
        <span
          class="absolute top-[11px] h-0.5 rounded-sm bg-border"
          :style="{ left: `calc(50% / ${hub.steps.length})`, right: `calc(50% / ${hub.steps.length})` }"
          aria-hidden="true"
        />
        <span
          class="hub-fill absolute top-[11px] h-0.5 rounded-sm"
          :class="hub.stopped ? 'bg-muted-foreground/50' : 'bg-primary'"
          :style="{
            left: `calc(50% / ${hub.steps.length})`,
            right: `calc(50% / ${hub.steps.length})`,
            transform: `scaleX(${fillRatio})`,
          }"
          data-testid="hub-fill"
          aria-hidden="true"
        />
        <li
          v-for="(step, i) in stepStates"
          :key="step.name"
          class="relative z-[1] grid justify-items-center gap-1.5 px-1 text-center"
          :class="{ 'is-done': step.done, 'is-now': step.now }"
          :aria-current="step.now && !hub.stopped ? 'step' : undefined"
          :data-step-state="step.done ? 'done' : step.now ? 'now' : 'todo'"
        >
          <span
            class="hub-dot grid h-6 w-6 place-items-center rounded-full border-2 text-xs font-bold"
            :class="
              step.done
                ? 'border-primary bg-primary text-primary-foreground'
                : step.now
                  ? hub.stopped
                    ? 'border-muted-foreground/50 bg-card text-muted-foreground'
                    : 'border-primary bg-card text-primary shadow-[0_0_0_4px_var(--color-primary-50)]'
                  : 'border-border bg-card text-muted-foreground'
            "
          >
            <Check v-if="step.done" class="h-3.5 w-3.5" aria-hidden="true" />
            <template v-else>{{ i + 1 }}</template>
          </span>
          <span
            class="text-xs leading-tight"
            :class="[
              step.now ? 'font-semibold text-foreground' : 'text-muted-foreground',
              step.now ? 'max-sm:absolute max-sm:top-[30px] max-sm:whitespace-nowrap' : 'max-sm:hidden',
            ]"
          >
            {{ step.name }}
          </span>
        </li>
      </ol>
    </nav>

    <div class="grid grid-cols-1 items-start gap-4 lg:grid-cols-[minmax(0,1fr)_320px]">
      <!-- Colonne principale -->
      <div class="grid min-w-0 grid-cols-[minmax(0,1fr)] gap-4">
        <UgcDisputeCard
          v-if="dispute && isDisputeLeading"
          ref="disputeCard"
          :anchor-id="disputeAnchor"
          :dispute="dispute"
          :reader="disputeReader"
          :is-withdrawing="isWithdrawingDispute"
          :withdraw-failure="disputeWithdrawFailure"
          @withdraw="emit('withdraw-dispute')"
        >
          <template v-if="isUploadInDisputeCard && candidatureShipment" #action>
            <UgcFaceUploadPanel
              ref="disputeUploadPanel"
              compact
              :unpaid="isPayReturned"
              :shipment="candidatureShipment"
              :deliverables="candidature.deliverables ?? []"
              :is-uploading="isUploadingDeliverable"
              :upload-progress="uploadProgress"
              :prestation="isPrestation"
              @upload="(file: File) => emit('upload', file)"
            />
          </template>
          <template v-else-if="isReportOpen && candidatureShipment?.tunnel_status === 'shipped'" #action>
            <UgcLateReceipt :is-submitting="isSubmittingReceipt" @confirm-receipt="emit('confirm-receipt')" />
          </template>
          <template v-else-if="isRecordedUploadDue" #action>
            <div>
              <button
                type="button"
                class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-weact-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-weact-700 active:bg-weact-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-progress max-sm:w-full pointer-coarse:min-h-11"
                :disabled="isUploadingDeliverable"
                @click="openUploadPicker"
                data-testid="ugc-choose-video"
              >
                <Loader2 v-if="isUploadingDeliverable" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
                <UploadCloud v-else class="h-4 w-4" aria-hidden="true" />
                Choisir une vidéo
              </button>
            </div>
          </template>
        </UgcDisputeCard>

        <!-- Prestation (#335) : à lire avant de confirmer, puis l'adresse en attendant le passage -->
        <PrestationConfirmCard v-if="showPrestationConfirm" :mission="mission" :candidature="candidature" />
        <PrestationWaitingCard
          v-if="showPrestationWaiting"
          :mission="mission"
          :candidature="candidature"
          :producer-name="producerName"
          :now="now"
        >
          <template v-if="visitPhase === 'before' || visitPhase === 'open'" #visit>
            <UgcVisitAction
              :phase="visitPhase"
              :starts-on="mission.validity_starts_on"
              :is-submitting="isSubmittingReceipt"
              :blocked="isVisitBlocked"
              @confirm="emit('confirm-visit')"
            />
          </template>
          <template v-else-if="visitOverText" #visit>
            <p class="text-sm leading-5 text-pretty text-gray-700" data-testid="prestation-visit-over">{{ visitOverText }}</p>
          </template>
          <template v-if="notProvided" #report>
            <UgcNotProvidedAction :right="notProvided" @report="emit('report-not-provided')" />
          </template>
          <template v-if="candidature.renounce" #renounce>
            <PrestationRenounceAction
              :candidature-id="candidature.id"
              :prestation-name="mission.nom_produit ?? null"
              :producer-name="producerName"
              :until="candidature.renounce.until"
              @changed="emit('renounced')"
            />
          </template>
        </PrestationWaitingCard>

        <!-- Suivi du colis ou de la prestation : c'est là que la Face agit (réception, vidéo), donc avant le brief -->
        <UgcFaceTrackingCard
          v-else-if="showFaceTrackingCard && candidatureShipment"
          ref="trackingCard"
          :hide-upload="isUploadInDisputeCard"
          :unpaid="isPayReturned"
          :hide-receipt="isReportOpen"
          :report="candidature.ugc_dispute?.report"
          :damage="candidature.ugc_dispute?.damage"
          :shipment="candidatureShipment"
          :current="ugcTrackingStep"
          :is-submitting="isSubmittingReceipt"
          :is-uploading="isUploadingDeliverable"
          :upload-progress="uploadProgress"
          :deliverables="candidature.deliverables ?? []"
          :prestation="isPrestation"
          @confirm-receipt="emit('confirm-receipt')"
          @report-not-received="emit('report-not-received')"
          @report-damaged="emit('report-damaged')"
          @upload="(file: File) => emit('upload', file)"
        />

        <section class="grid grid-cols-1 gap-3 rounded-[10px] border border-border bg-card p-4">
          <h2 class="text-[15px] font-bold text-foreground">{{ isUgc ? 'Brief' : 'Le brief' }}</h2>
          <p class="m-0 whitespace-pre-line text-sm leading-relaxed text-gray-600">{{ mission.description }}</p>

          <UgcMissionStats
            v-if="isUgc"
            :valeur-produit="mission.valeur_produit"
            :montant-remuneration="isPayReturned ? null : mission.montant_remuneration"
            :nombre-videos="mission.nombre_videos"
            :prestation="isPrestation"
          />
          <!-- Une fois la Face retenue, son échéance et son lieu sont dans la carte de sa place (#335) -->
          <UgcMissionPrestation v-if="isPrestation && candidature.status === 'pending'" :mission="mission" />
          <!-- Sans carte de place (passage fait, place close) : le lieu et la période restent lisibles -->
          <PrestationPlaceFacts
            v-else-if="isPrestation && !hasPrestationCard"
            :location-label="mission.prestation_location_label"
            :area="mission.lieu"
            :address="candidature.prestation_address"
            :starts-on="mission.validity_starts_on"
            :ends-on="mission.validity_ends_on"
            :value="null"
          />
          <ProductPhotoGallery v-if="isUgc && mission.product_photos?.length" :photos="mission.product_photos" />
          <!-- Preuve de prix (#315) : la Face retenue la retrouve ; rien pour une mission créée avant -->
          <PriceProofList
            v-if="isUgc && mission.price_proofs?.length"
            :proofs="mission.price_proofs"
            :owner-name="pushProducerName"
          />
          <UgcDeliverablesPreview v-if="isUgc" :nombre-videos="mission.nombre_videos" :prestation="isPrestation" />

          <dl class="mt-1 grid gap-2 text-[13px]" data-testid="hub-details">
            <div v-if="mission.profil_recherche" class="flex justify-between gap-3">
              <dt class="text-muted-foreground">Profil recherché</dt>
              <dd class="text-right font-semibold text-foreground">{{ mission.profil_recherche }}</dd>
            </div>
            <div class="flex justify-between gap-3">
              <dt class="text-muted-foreground">Genre recherché</dt>
              <dd class="text-right font-semibold text-foreground">{{ mission.genre_voulu_label }}</dd>
            </div>
            <div v-if="!isUgc && mission.duree" class="flex justify-between gap-3">
              <dt class="text-muted-foreground">Durée</dt>
              <dd class="text-right font-semibold text-foreground">{{ formatMissionDurationForDisplay(mission.duree) }}</dd>
            </div>
            <div v-if="!hasLeftAfterDateChange" class="flex justify-between gap-3">
              <dt class="text-muted-foreground">
                {{ candidature.montant_face_recoit != null || isUgc ? 'Votre part' : 'Rémunération proposée' }}
              </dt>
              <dd class="text-right font-semibold text-foreground">
                {{
                  isUgc
                    ? moneyLabel
                    : formatMoney(candidature.montant_face_recoit != null ? candidature.montant_face_recoit : mission.budget)
                }}
              </dd>
            </div>
          </dl>

          <PushMomentCard
            v-if="chatTarget"
            :producer-name="pushProducerName"
            scope="mission"
            :scope-id="candidature.id"
          />

          <router-link
            v-if="chatTarget"
            :to="chatTarget"
            class="hub-btn hub-btn--ghost inline-flex items-center justify-center gap-2 rounded-[9px] border border-border bg-card px-3.5 py-2 text-sm font-semibold text-foreground"
            data-testid="hub-chat-link"
          >
            <MessageCircle class="h-4 w-4" aria-hidden="true" />
            Discuter avec le producteur
          </router-link>
          <div
            v-else-if="!isClosedByDispute(candidatureShipment)"
            class="flex items-start gap-2.5 rounded-[9px] border border-dashed border-border bg-muted p-3 text-[13px] text-muted-foreground"
            data-testid="hub-chat-locked"
          >
            <Lock class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
            <span>Le chat avec le producteur s’ouvre quand votre place est payée et confirmée.</span>
          </div>
        </section>

        <!-- Autorisation d'image : conditions avant signature, puis contrat signé -->
        <MissionImageTermsCard
          v-if="showImageTerms && mission.image_terms"
          :terms="mission.image_terms"
          :retained="candidature.status === 'accepted'"
        />
        <ImageContractCard
          v-if="candidature.image_contract"
          :contract="candidature.image_contract"
          :candidature-id="candidature.id"
          :product-only="mission.type_compensation === 'product'"
          :prestation="isPrestation"
          role="face"
        />

        <!-- Litige retiré ou tranché, deal toujours en cours : une information, plus une action -->
        <UgcDisputeCard
          v-if="dispute && !isDisputeLeading"
          ref="disputeCard"
          :anchor-id="disputeAnchor"
          :dispute="dispute"
          :reader="disputeReader"
        />

        <!-- Contestation d'absence -->
        <MissionAbsenceContestBlock
          v-if="candidature.attendance_dispute"
          :dispute="candidature.attendance_dispute"
          :mission-id="mission.id"
          @contested="emit('contested')"
        />

        <!-- Notation donnée au producteur (lot C8) : lecture seule -->
        <section
          v-if="myRating"
          class="hub-rating grid gap-1.5 rounded-[10px] border border-border bg-card p-4"
          data-testid="hub-my-rating"
        >
          <h2 class="text-[15px] font-bold text-foreground">Votre évaluation</h2>
          <div class="flex items-center gap-1.5">
            <span class="flex" role="img" :aria-label="`${myRating.score} sur 5`">
              <Star
                v-for="star in 5"
                :key="star"
                class="h-5 w-5"
                :class="myRating.score >= star ? 'text-amber-400' : 'text-gray-300'"
                :fill="myRating.score >= star ? 'currentColor' : 'none'"
                aria-hidden="true"
              />
            </span>
            <span class="text-sm font-semibold text-foreground" data-testid="hub-my-rating-score">
              {{ myRating.score }}/5
            </span>
          </div>
          <p v-if="myRating.comment" class="m-0 whitespace-pre-line text-sm text-gray-600" data-testid="hub-my-rating-comment">
            {{ myRating.comment }}
          </p>
        </section>
      </div>

      <!-- Aside : « Et ensuite ? » + producteur -->
      <aside class="grid grid-cols-1 gap-3 lg:sticky lg:top-6">
        <section
          v-if="!hasPrestationCard"
          class="rounded-[10px] border border-primary bg-primary-50 p-4"
          aria-label="Et ensuite ?"
          data-testid="hub-next"
        >
          <span class="inline-flex rounded-full bg-primary-50 px-2.5 py-0.5 text-xs font-semibold text-primary-600 ring-1 ring-primary/30">
            Et ensuite ?
          </span>
          <p class="mt-2 text-base font-bold text-foreground" data-testid="hub-next-headline">{{ hub.next.headline }}</p>
          <p class="mt-1.5 text-sm text-foreground">{{ hub.next.text }}</p>
          <div
            v-if="remaining"
            class="mt-2.5 inline-flex items-center gap-1.5 rounded-full bg-amber-100 px-2.5 py-0.5 text-[13px] font-bold text-amber-800"
            data-testid="hub-countdown"
          >
            <Clock class="h-3.5 w-3.5" aria-hidden="true" />{{ remaining }}
          </div>
          <p class="mt-2 text-xs text-muted-foreground" data-testid="hub-who">{{ hub.next.who }}</p>
        </section>

        <section class="rounded-[10px] border border-border bg-card p-4">
          <h2 class="mb-2.5 text-xs font-semibold uppercase tracking-wider text-gray-500">Producteur</h2>
          <component
            :is="producer?.slug ? 'router-link' : 'div'"
            v-bind="producer?.slug ? { to: `/producers/${producer.slug}`, 'aria-label': `Voir le profil de ${producerName}` } : {}"
            class="flex items-center gap-3"
          >
            <div class="h-10 w-10 shrink-0 overflow-hidden rounded-full border border-border bg-muted">
              <img v-if="producerAvatarUrl" :src="producerAvatarUrl" :alt="producerName" class="h-full w-full object-cover" />
              <div v-else class="flex h-full w-full items-center justify-center bg-primary/10 text-sm font-bold uppercase text-primary">
                {{ producerInitials }}
              </div>
            </div>
            <div class="min-w-0">
              <p class="break-words text-sm font-semibold text-gray-900">{{ producerName }}</p>
              <RatingDisplay :average-rating="producer?.average_rating ?? null" :review-count="producer?.ratings_count ?? 0" />
            </div>
          </component>
          <p v-if="isUgc" class="mt-3 flex items-center gap-1.5 text-xs font-medium text-primary">
            <ShieldCheck class="h-3.5 w-3.5" aria-hidden="true" />
            Producteur vérifié — dotation réglée via WeAct
          </p>
        </section>
      </aside>
    </div>

    <!-- Barre d'action collée en bas (mobile) : intitulé + échéance + action principale -->
    <div
      class="fixed inset-x-0 bottom-0 z-30 flex flex-wrap items-center gap-2 border-t border-border bg-card px-3 pt-2.5 pb-[calc(0.625rem+env(safe-area-inset-bottom,0px))] sm:hidden"
      data-testid="hub-actionbar"
    >
      <div class="min-w-0 flex-[1_1_6.5rem] text-xs leading-snug text-muted-foreground">
        <b class="block text-[13px] text-foreground">{{ hub.next.headline }}</b>
        {{ remaining || hub.next.who }}
      </div>
      <button
        :key="barAction.key"
        type="button"
        class="hub-btn ml-auto shrink-0 rounded-[9px] border px-3.5 py-2 text-sm font-semibold disabled:cursor-not-allowed disabled:opacity-60"
        :class="[
          barAction.kind === 'primary'
            ? 'hub-btn--primary border-primary bg-primary text-primary-foreground'
            : 'hub-btn--ghost border-border bg-card text-muted-foreground',
          swapEnabled && 'hub-swap',
        ]"
        :disabled="isBusy(barAction.key)"
        data-testid="hub-action-mobile"
        @click="onAction(barAction.key)"
      >
        {{ barAction.label }}
      </button>
    </div>

    <MissionRatingDialog
      :open="ratingOpen"
      :candidature-id="candidature.id"
      :producer-name="producerName"
      @close="ratingOpen = false"
      @rated="onRated"
    />
  </div>
</template>

<style scoped>
.hub {
  --hub-ease: cubic-bezier(0.23, 1, 0.32, 1);
}

/* Remplissage de la barre d'étapes : transform seulement, démarre à gauche. */
.hub-fill {
  transform-origin: left center;
  transition: transform 520ms var(--hub-ease);
}

.hub-btn {
  transition:
    transform 160ms var(--hub-ease),
    background-color 160ms ease,
    border-color 160ms ease,
    filter 160ms ease;
}
.hub-btn:active:not(:disabled) {
  transform: scale(0.97);
}
/* Survol réservé aux pointeurs précis : pas de « hover collé » au tactile. */
@media (hover: hover) and (pointer: fine) {
  .hub-btn--primary:hover:not(:disabled) {
    filter: brightness(1.05);
  }
  .hub-btn--ghost:hover:not(:disabled) {
    border-color: var(--color-muted-foreground);
  }
}

/* Changement d'action principale : fondu court avec léger flou (masque le croisement des deux états). */
.hub-swap {
  animation: hub-swap-in 240ms var(--hub-ease);
}
@keyframes hub-swap-in {
  from {
    opacity: 0;
    filter: blur(3px);
    transform: translateY(2px);
  }
  to {
    opacity: 1;
    filter: blur(0);
    transform: none;
  }
}

/* Apparition de l'évaluation donnée : fondu + léger glissement. */
.hub-rating {
  animation: hub-swap-in 240ms var(--hub-ease);
}

@media (prefers-reduced-motion: reduce) {
  .hub-rating {
    animation: none;
  }
  .hub-fill {
    transition: none;
  }
  .hub-btn {
    transition-property: background-color, border-color;
  }
  .hub-btn:active:not(:disabled) {
    transform: none;
  }
  .hub-swap {
    animation: hub-swap-fade 1ms;
  }
  @keyframes hub-swap-fade {
    from {
      opacity: 0.01;
    }
    to {
      opacity: 1;
    }
  }
}
</style>
