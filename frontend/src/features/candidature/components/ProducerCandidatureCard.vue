<script setup lang="ts">
import { formatMoney } from '@/utils/money'
import { computed, ref, useId } from 'vue'
import { RouterLink } from 'vue-router'
import { MapPin, Wallet, Calendar, MessageSquare, MessageCircle, ArrowUpRight, X, Loader2, CheckSquare, Square, Truck, Check, UserMinus, Star, ChevronDown } from 'lucide-vue-next'
import type { ProducerCandidature } from '../types'
import { CandidatureStatusColor } from '../types'
import { candidateFirstName } from '../utils/candidateFirstName'
import { formatConfirmationDeadline } from '../utils/formatConfirmationDeadline'
import { producerPlaceView } from '../utils/producerPlace'
import { useSharedNow } from '@/composables/useSharedNow'
import WBadge from '@/components/ui/WBadge.vue'
import { StatusPill, UgcFalseVisitAction, UgcVisitConfirmedCard, closedByDisputeLabel, tunnelStatusToPillKind } from '@/components/ugc'
import CandidatureDisputeBlock from './CandidatureDisputeBlock.vue'
import CandidatureContractLine from './CandidatureContractLine.vue'
import PrestationReleaseBlockedNote from './PrestationReleaseBlockedNote.vue'
import PrestationReleaseDialog from './PrestationReleaseDialog.vue'
import type { MissionImageTerms } from '@/features/imageContract/types'

/**
 * Props
 */
const props = defineProps<{
  candidature: ProducerCandidature
  selectionMode?: boolean
  isSelected?: boolean
  isUgcMission?: boolean
  ugcCompensationType?: string | null
  /** Mission prestation (#336) : la Face vient sur place, rien n'est expédié. */
  isPrestation?: boolean
  /** Dernier jour de sa période de validité (AAAA-MM-JJ). */
  prestationEndsOn?: string | null
  /** Prestation à domicile : le Producteur se déplace. */
  isAtFaceHome?: boolean
  ugcProductName?: string | null
  /** Lot B4 : une place libérée peut être proposée à cette candidature non retenue. */
  canOfferFreedPlace?: boolean
  /** Conditions d'image de la mission (null/absent : mission sans conditions, aucune ligne de contrat). */
  imageTerms?: MissionImageTerms | null
  /** Retrait de la contestation de cette candidature en cours d'envoi. */
  isWithdrawingDispute?: boolean
  /** Échec de ce retrait : rien n'est enregistré. */
  disputeWithdrawFailure?: string | null
}>()

/**
 * Emits
 */
const emit = defineEmits<{
  reject: [candidatureId: string]
  accept: [candidatureId: string]
  release: [candidatureId: string]
  'toggle-selection': [candidatureId: string]
  'confirm-shipment': []
  'offer-freed-place': [candidatureId: string]
  rate: [candidatureId: string]
  'contest-reception': [candidatureId: string]
  /** Prestation (#340) : la Face n'est pas venue alors qu'elle a confirmé son passage. */
  'report-false-visit': [candidatureId: string]
  'withdraw-dispute': [candidatureId: string, disputeId: string]
}>()

/**
 * Local state for reject / accept / release buttons + confirmation dialogs
 */
const isRejecting = ref(false)
const isAccepting = ref(false)
const isReleasing = ref(false)
const showRejectConfirmation = ref(false)
const showReleaseConfirmation = ref(false)

/**
 * Computed: Can take action (reject) — only for pending candidatures outside selection mode.
 * For cash missions, acceptation stays handled through the paid selection workflow.
 * For UGC product-only missions (8-3, D-8.3.b/c) a manual "Accepter" button is shown
 * below (free, individual, never the cash selection-mode); the hybrid accept lands in 8-5.
 */
const canTakeAction = computed(() => props.candidature.status === 'pending')

const UGC_UNAVAILABLE_LABEL = "Indisponible pour l'UGC pour le moment"

/** Face sans accès UGC (abonnement ou suspension) sur une candidature en attente : carte grisée, Accepter désactivé. */
const isUgcUnavailable = computed(
  () => props.candidature.status === 'pending' && props.candidature.face_ugc_available === false,
)

/**
 * Computed: Can show the UGC "Accepter" button — product-only OR hybrid, pending,
 * outside selection mode (D-8.3.b/c, D-8.5.g). Product-only accepts for free;
 * hybrid opens the FedaPay payment overlay (the section branches on compensation
 * type — the card always emits the same `accept` event).
 */
const canAcceptUgc = computed(
  () =>
    props.isUgcMission === true &&
    (props.ugcCompensationType === 'product' || props.ugcCompensationType === 'hybrid') &&
    props.candidature.status === 'pending' &&
    !props.selectionMode,
)

/**
 * Computed: Can show chat button (accepted, confirmed, in_progress, completed + has conversation)
 */
const canChat = computed(() => {
  const chatStatuses = ['accepted', 'confirmed', 'in_progress', 'completed']
  return chatStatuses.includes(props.candidature.status) && props.candidature.conversation_id != null
})

/**
 * Computed: Can show the confirm-shipment button (UGC mission, confirmed
 * candidature, no shipment yet — story 3.2, un colis PAR Face engagée).
 */
const canConfirmShipment = computed(
  () => props.isUgcMission === true && props.candidature.status === 'confirmed' && !props.candidature.shipment,
)

/**
 * Computed: Can show the UGC "Libérer la place" button (9-2, D-9.2.b) — an accepted or
 * confirmed candidature on a UGC mission, until the product is shipped. The server decides
 * (`release`); without the key, only an accepted place. NOT shown on cash missions.
 */
const canRelease = computed(() => {
  if (props.isUgcMission !== true) return false
  const { release, status } = props.candidature
  return release === undefined ? status === 'accepted' : release !== null
})

/** Ce que la libération d'une place payée rend et garde, aux montants du serveur. Vide sans argent à rendre. */
const releaseAmountsText = computed<string[]>(() => {
  const amounts = props.candidature.release?.amounts
  if (!amounts) return []
  return [
    `${formatMoney(amounts.refunded)} seront crédités sur votre portefeuille.`,
    `WeAct garde ${formatMoney(amounts.kept)} sur les ${formatMoney(amounts.paid)} payés.`,
  ]
})

/**
 * Computed: dialog consequence copy (9-2, D-9.2.c — « copie honnête »). Produit seul : aucun
 * argent ne bouge, la fenêtre n'en parle pas. Place payée : les montants du serveur ; sans la
 * clé `release`, le seul fait connu est que le séquestre est rendu.
 */
const releaseDialogConsequence = computed(() => {
  const effects = ['annulera sa candidature']
  if (props.candidature.release === undefined && props.ugcCompensationType === 'hybrid') effects.push('vous remboursera le règlement séquestré')
  // Une mission encore publiée, pleine autrement ou hors délai ne se rouvre pas.
  if (props.candidature.release?.reopens_mission !== false) effects.push('rouvrira la mission aux autres Faces')
  const last = effects.pop()
  const consequence = `Libérer sa place ${effects.length > 0 ? `${effects.join(', ')} et ${last}` : last}.`
  return [consequence, ...releaseAmountsText.value].join(' ')
})

/** Face confirmée : ce que la libération rend et garde, aux montants du serveur (#299). */
const confirmedReleaseText = computed(() => {
  const release = props.candidature.release
  const sentences = [
    'Cette Face a confirmé sa participation. Sa candidature sera annulée et elle sera prévenue.',
  ]
  if (release?.amounts) {
    sentences.push(...releaseAmountsText.value)
  } else if (props.ugcCompensationType !== 'hybrid') {
    sentences.push('Votre commission de publication ne sera pas rendue.')
  }
  if (release?.reopens_mission) sentences.push('La mission sera rouverte aux autres Faces.')
  return sentences.join(' ')
})

/**
 * Computed: Can show the « Noter » button (lot C8) — completed candidature the Producer has
 * not rated yet; the server decides (`can_rate`), rating stays optional.
 */
const canRate = computed(() => props.candidature.can_rate === true)

/**
 * Show reject confirmation dialog
 */
function showRejectDialog(): void {
  showRejectConfirmation.value = true
  // Focus the cancel button after dialog opens
  setTimeout(() => {
    const cancelButton = document.getElementById('reject-dialog-cancel')
    cancelButton?.focus()
  }, 50)
}

/**
 * Handle Escape key to close dialog
 */
function handleDialogKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    cancelReject()
  }
}

/**
 * Cancel reject action
 */
function cancelReject(): void {
  showRejectConfirmation.value = false
}

/**
 * Confirm and execute reject action
 */
function confirmReject(): void {
  if (isRejecting.value) return
  isRejecting.value = true
  showRejectConfirmation.value = false
  emit('reject', props.candidature.id)
}

/**
 * Reset rejecting state (called from parent after API response)
 */
function resetRejecting(): void {
  isRejecting.value = false
}

/**
 * Handle UGC accept (8-3) — guarded against double-clicks; emits to the parent
 * section which owns the API call + refresh.
 */
function handleAccept(): void {
  if (isAccepting.value) return
  isAccepting.value = true
  emit('accept', props.candidature.id)
}

/**
 * Reset accepting state (called from parent after API response)
 */
function resetAccepting(): void {
  isAccepting.value = false
}

/**
 * Show release confirmation dialog (9-2)
 */
function showReleaseDialog(): void {
  showReleaseConfirmation.value = true
}

/**
 * Cancel release action (9-2)
 */
function cancelRelease(): void {
  showReleaseConfirmation.value = false
}

/**
 * Confirm and execute release action — guarded against double-clicks; emits to the
 * parent section which owns the API call + refresh (9-2, D-9.2.c/d).
 */
function confirmRelease(): void {
  if (isReleasing.value) return
  isReleasing.value = true
  showReleaseConfirmation.value = false
  emit('release', props.candidature.id)
}

/**
 * Reset releasing state (called from parent after API response)
 */
function resetReleasing(): void {
  isReleasing.value = false
}

/** Litige de cette candidature : ouvert par un lien, et repris par le focus après une action. */
const disputeBlock = ref<InstanceType<typeof CandidatureDisputeBlock> | null>(null)

/**
 * Expose methods for parent component
 */
defineExpose({
  resetRejecting,
  resetAccepting,
  resetReleasing,
  focusDispute: () => disputeBlock.value?.focus(),
  revealDispute: async () => disputeBlock.value?.reveal(),
})

/** « Clos par litige » : remplace le statut « Annulée », que personne n'a demandé. */
const closedLabel = computed(() => closedByDisputeLabel(props.candidature))

/** Passage confirmé sur une place prestation (#336) : sa carte porte l'état, les photos et les échéances. */
const hasVisited = computed(() => props.isPrestation === true && !!props.candidature.shipment?.recu_le)

/**
 * Computed: Face confirmation deadline (lot B3) — shown on an accepted, not yet confirmed
 * candidature. Backend `confirmation_deadline` is null outside that state.
 */
const formattedConfirmationDeadline = computed(() =>
  props.candidature.status === 'accepted' ? formatConfirmationDeadline(props.candidature.confirmation_deadline) : '',
)

/**
 * Computed: échéance affichée dans la ligne du contrat d'image (confirmation cash ou reconfirmation UGC).
 * Sur une mission à conditions, la ligne « Signature attendue » porte déjà cette échéance : on masque
 * alors la phrase « Confirmation attendue avant le… » pour ne pas la répéter.
 */
const contractDeadline = computed(
  () => props.candidature.confirmation_deadline ?? props.candidature.reconfirm_deadline ?? null,
)
const hasContractLine = computed(
  () => !!props.candidature.image_contract || (!!props.imageTerms && props.candidature.status === 'accepted'),
)

/** Place d'une mission prestation (#341, maquette P2) : son état et ses dates remplacent le statut de la candidature. */
const sharedNow = useSharedNow()
const placeView = computed(() =>
  producerPlaceView(props.candidature, new Date(sharedNow.value), { deadlineShownElsewhere: hasContractLine.value }),
)
/** « Voir le passage » : les photos et les échéances, sous la place. */
const isVisitOpen = ref(false)
const visitId = useId()
const isPlaceRetained = computed(() => !!placeView.value && props.candidature.status !== 'pending')

/**
 * Computed: Status badge class
 */
const statusBadgeClass = computed(() => {
  const color = CandidatureStatusColor[props.candidature.status]
  const colorClasses: Record<string, string> = {
    yellow: 'bg-yellow-100 text-yellow-800 dark:bg-yellow-900/30 dark:text-yellow-400',
    blue: 'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-400',
    green: 'bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-400',
    purple: 'bg-purple-100 text-purple-800 dark:bg-purple-900/30 dark:text-purple-400',
    emerald: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-400',
    red: 'bg-red-100 text-red-800 dark:bg-red-900/30 dark:text-red-400',
  }
  return colorClasses[color] || colorClasses.yellow
})

/**
 * Computed: Format created_at for display
 */
const formattedCreatedAt = computed(() => {
  if (!props.candidature.created_at) return ''
  try {
    const date = new Date(props.candidature.created_at)
    if (isNaN(date.getTime())) return props.candidature.created_at
    return new Intl.DateTimeFormat('fr-FR', {
      day: '2-digit',
      month: '2-digit',
      year: 'numeric',
    }).format(date)
  } catch {
    return props.candidature.created_at
  }
})

/**
 * Computed: Face initials for fallback avatar
 */
const initials = computed(() => {
  const name = props.candidature.face.display_name || ''
  return name
    .split(' ')
    .filter((n) => n.length > 0)
    .map((n) => n[0])
    .join('')
    .toUpperCase()
    .slice(0, 2) || '?'
})

/**
 * Format currency as F CFA
 */
function formatCurrency(amount: number | null): string | null {
  if (amount === null) return null
  return formatMoney(amount)
}

/**
 * Computed: Motivation message preview
 */
const messagePreview = computed(() => {
  if (!props.candidature.message_motivation) return null
  // Already truncated by backend to 150 chars, but ensure safety
  return props.candidature.message_motivation
})

/**
 * Format category label
 */
const categoryLabel = computed(() => {
  if (!props.candidature.face.category) return null
  // Libellé accordé au sexe de la Face, fourni par l'API
  if (props.candidature.face.category_label) return props.candidature.face.category_label
  const labels: Record<string, string> = {
    acteur: 'Acteur',
    influenceur: 'Influenceur',
    createur: 'Créateur de contenu',
    mannequin: 'Mannequin',
    figurant: 'Figurant',
  }
  return labels[props.candidature.face.category] || props.candidature.face.category
})
</script>

<template>
  <div
    class="group relative block rounded-xl border bg-card p-4 transition-all hover:shadow-md sm:p-5"
    :data-candidature-id="candidature.id"
    :class="[
      selectionMode && candidature.status === 'pending'
        ? isSelected
          ? 'border-primary ring-2 ring-primary/30 cursor-pointer'
          : 'border-border hover:border-primary/50 cursor-pointer'
        : 'border-border hover:border-primary/50',
    ]"
    @click="selectionMode && candidature.status === 'pending' ? emit('toggle-selection', candidature.id) : undefined"
  >
    <!-- Header: Status & Date -->
    <div class="mb-4 flex items-center justify-between">
      <!-- Selection checkbox (only shown in selection mode for pending candidatures) -->
      <div
        v-if="selectionMode && candidature.status === 'pending'"
        class="flex items-center gap-2"
        @click.stop="emit('toggle-selection', candidature.id)"
      >
        <CheckSquare v-if="isSelected" class="h-5 w-5 text-primary" />
        <Square v-else class="h-5 w-5 text-muted-foreground" />
      </div>
      <StatusPill v-else-if="closedLabel" kind="closed">{{ closedLabel }}</StatusPill>
      <StatusPill v-else-if="placeView" :kind="placeView.kind">{{ placeView.label }}</StatusPill>
      <span
        v-else
        class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-medium"
        :class="statusBadgeClass"
      >
        {{ candidature.status_label }}
      </span>
      <div v-if="!placeView" class="flex items-center gap-1.5 text-xs text-muted-foreground">
        <Calendar class="h-3.5 w-3.5" />
        Postulé le {{ formattedCreatedAt }}
      </div>
    </div>

    <!-- Face Profile Info -->
    <div class="flex items-start gap-4">
      <RouterLink
        :to="{ name: 'producer-candidate-profile', params: { id: candidature.face.id } }"
        class="relative h-14 w-14 shrink-0 overflow-hidden rounded-full border border-border bg-muted lg:h-16 lg:w-16"
        :class="{ 'opacity-60': isUgcUnavailable }"
      >
        <img
          v-if="candidature.face.profile_photo_thumbnail_url || candidature.face.profile_photo_url"
          :src="candidature.face.profile_photo_thumbnail_url || candidature.face.profile_photo_url || undefined"
          :alt="candidature.face.display_name"
          class="h-full w-full object-cover transition-transform duration-300 group-hover:scale-105"
          loading="lazy"
        />
        <div
          v-else
          class="flex h-full w-full items-center justify-center bg-primary/10 text-lg font-bold text-primary"
        >
          {{ initials }}
        </div>
      </RouterLink>

      <div class="min-w-0 flex-1" :class="{ 'opacity-60': isUgcUnavailable }">
        <div class="flex items-center gap-2 flex-wrap">
          <RouterLink
            :to="{ name: 'producer-candidate-profile', params: { id: candidature.face.id } }"
            class="inline-flex min-w-0 max-w-full items-center gap-1 text-base font-semibold text-foreground transition-colors hover:text-primary sm:text-lg"
          >
            <span class="min-w-0 break-words">{{ candidature.face.display_name }}</span>
            <ArrowUpRight
              class="h-4 w-4 shrink-0 opacity-0 transition-all group-hover:translate-x-0.5 group-hover:-translate-y-0.5 group-hover:opacity-100"
            />
          </RouterLink>
          <WBadge v-if="candidature.face.has_elite_badge" tier="elite" :size="14" />
        </div>

        <div
          class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-muted-foreground"
        >
          <span
            v-if="categoryLabel"
            class="text-xs font-medium uppercase tracking-tight text-primary/80"
          >
            {{ categoryLabel }}
          </span>
          <div v-if="candidature.face.city" class="flex items-center gap-1">
            <MapPin class="h-3.5 w-3.5" />
            {{ candidature.face.city }}
          </div>
        </div>
        <ul v-if="placeView?.lines.length" class="mt-1.5 space-y-0.5 text-sm leading-5 text-pretty text-muted-foreground" data-testid="candidature-place-lines">
          <li v-for="line in placeView.lines" :key="line">{{ line }}</li>
        </ul>
      </div>
    </div>

    <!-- Pricing Row : une place prestation déjà retenue ne se juge plus au tarif -->
    <div v-if="!isPlaceRetained" class="mt-4 grid grid-cols-2 gap-3 border-y border-border/50 py-3">
      <div class="flex flex-col gap-0.5">
        <span class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground">
          Tarif Demi-journée
        </span>
        <div class="flex items-center gap-1.5 text-sm font-medium text-foreground">
          <Wallet class="h-3.5 w-3.5 text-primary" />
          <span v-if="candidature.face.tarif_journalier">
            {{ formatCurrency(Math.round(candidature.face.tarif_journalier / 2)) }} / demi-journée
          </span>
          <span v-else class="text-xs font-normal italic text-muted-foreground">
            Non spécifié
          </span>
        </div>
      </div>
      <div class="flex flex-col gap-0.5 border-l border-border/50 pl-3">
        <span class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground">
          Tarif Journalier
        </span>
        <div class="flex items-center gap-1.5 text-sm font-medium text-foreground">
          <Wallet class="h-3.5 w-3.5 text-primary" />
          <span v-if="candidature.face.tarif_journalier">
            {{ formatCurrency(candidature.face.tarif_journalier) }} / jour
          </span>
          <span v-else class="text-xs font-normal italic text-muted-foreground">
            Non spécifié
          </span>
        </div>
      </div>
    </div>

    <!-- Motivation Message Excerpt -->
    <div v-if="messagePreview" class="mt-3">
      <div
        class="relative rounded-lg bg-muted/50 p-3 transition-colors group-hover:bg-muted/70"
      >
        <MessageSquare class="absolute -left-1 -top-2 h-4 w-4 fill-primary/10 text-primary/40" />
        <p class="text-xs italic leading-relaxed text-muted-foreground">
          "{{ messagePreview }}"
        </p>
      </div>
    </div>

    <!-- Confirmation deadline (cash accepted, lot B3) -->
    <p
      v-if="formattedConfirmationDeadline && !hasContractLine"
      data-testid="confirmation-deadline-label"
      class="mt-3 text-xs text-amber-600 dark:text-amber-400"
    >
      Confirmation attendue avant le {{ formattedConfirmationDeadline }}
    </p>

    <!-- Contrat d'image (mission à conditions) : état de la signature de cette Face -->
    <CandidatureContractLine
      v-if="hasContractLine"
      :candidature-id="candidature.id"
      :status="candidature.status"
      :has-conditions="!!imageTerms"
      :contract="candidature.image_contract"
      :deadline="contractDeadline"
    />

    <p v-if="isUgcUnavailable" class="mt-3 text-xs text-muted-foreground" data-testid="candidature-ugc-unavailable">
      {{ UGC_UNAVAILABLE_LABEL }}
    </p>

    <PrestationReleaseBlockedNote
      v-if="candidature.release_period_started"
      :period="candidature.release_period_started"
      :face-name="candidature.face.display_name"
      :at-home="isAtFaceHome"
    />

    <!-- Actions -->
    <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
      <!-- Accept (UGC product-only, 8-3) + Reject buttons (pending, outside selection mode) -->
      <div v-if="canTakeAction && !selectionMode" class="flex flex-wrap gap-2">
        <button
          v-if="canAcceptUgc"
          type="button"
          data-testid="accept-candidature-btn"
          class="inline-flex items-center gap-2 rounded-lg bg-green-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-green-700 disabled:cursor-not-allowed disabled:opacity-50"
          :disabled="isAccepting || isUgcUnavailable"
          :title="isUgcUnavailable ? UGC_UNAVAILABLE_LABEL : undefined"
          @click="handleAccept"
        >
          <Loader2 v-if="isAccepting" class="h-4 w-4 animate-spin" />
          <Check v-else class="h-4 w-4" />
          {{ isAccepting ? 'Acceptation...' : 'Accepter' }}
        </button>
        <button
          type="button"
          class="inline-flex items-center gap-2 rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-50"
          :disabled="isRejecting"
          @click="showRejectDialog"
        >
          <Loader2 v-if="isRejecting" class="h-4 w-4 animate-spin" />
          <X v-else class="h-4 w-4" />
          {{ isRejecting ? 'Refus...' : 'Refuser' }}
        </button>
      </div>

      <!-- Chat + Confirm-shipment + Release buttons (accepted/confirmed/in_progress/completed) -->
      <!-- Lot B4 : proposer une place libérée à une candidature non retenue -->
      <div v-else-if="canOfferFreedPlace && candidature.can_replace_freed_place === true && candidature.status === 'rejected' && !selectionMode" class="flex flex-wrap gap-2">
        <button
          type="button"
          data-testid="offer-freed-place-btn"
          class="inline-flex items-center gap-2 rounded-lg bg-weact px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-weact/90"
          @click="emit('offer-freed-place', candidature.id)"
        >
          <Check class="h-4 w-4" />
          Proposer la place libérée
        </button>
      </div>

      <div v-else-if="canChat || canConfirmShipment || canRelease || canRate || (placeView && hasVisited)" class="flex flex-wrap gap-2">
        <button
          v-if="placeView && hasVisited"
          type="button"
          class="inline-flex items-center gap-2 rounded-lg border border-border bg-background px-4 py-2 text-sm font-medium text-foreground transition-colors hover:bg-muted"
          :aria-expanded="isVisitOpen"
          :aria-controls="isVisitOpen ? visitId : undefined"
          data-testid="candidature-visit-toggle"
          @click="isVisitOpen = !isVisitOpen"
        >
          {{ isVisitOpen ? 'Masquer le passage' : 'Voir le passage' }}
          <ChevronDown class="h-4 w-4 text-muted-foreground transition-transform motion-reduce:transition-none" :class="{ 'rotate-180': isVisitOpen }" aria-hidden="true" />
        </button>
        <RouterLink
          v-if="canChat"
          :to="{ name: 'producer-conversation', params: { conversationId: candidature.conversation_id } }"
          class="inline-flex items-center gap-2 rounded-lg border border-border bg-background px-4 py-2 text-sm font-medium text-foreground transition-colors hover:bg-muted"
        >
          <MessageCircle class="h-4 w-4 text-muted-foreground" />
          Discuter
        </RouterLink>
        <button
          v-if="canConfirmShipment"
          type="button"
          class="inline-flex items-center gap-2 rounded-lg bg-weact px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-weact/90"
          data-testid="confirm-shipment-card-btn"
          @click="emit('confirm-shipment')"
        >
          <Truck class="h-4 w-4" />
          Confirmer l'envoi
        </button>
        <button
          v-if="canRate"
          type="button"
          data-testid="rate-candidature-btn"
          class="inline-flex items-center gap-2 rounded-lg bg-weact px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-weact/90"
          @click="emit('rate', candidature.id)"
        >
          <Star class="h-4 w-4" />
          Noter
        </button>
        <button
          v-if="canRelease"
          type="button"
          data-testid="release-candidature-btn"
          class="inline-flex items-center gap-2 rounded-lg border border-amber-200 bg-white px-4 py-2 text-sm font-medium text-amber-700 transition-colors hover:bg-amber-50 disabled:cursor-not-allowed disabled:opacity-50"
          :disabled="isReleasing"
          @click="showReleaseDialog"
        >
          <Loader2 v-if="isReleasing" class="h-4 w-4 animate-spin" />
          <UserMinus v-else class="h-4 w-4" />
          {{ isReleasing ? 'Libération...' : 'Libérer la place' }}
        </button>
      </div>
      <div v-else></div>

      <!-- Profile Link -->
      <RouterLink
        :to="{ name: 'producer-candidate-profile', params: { id: candidature.face.id } }"
        class="inline-flex shrink-0 items-center gap-1 whitespace-nowrap text-xs font-medium text-primary hover:underline"
      >
        Voir le profil
        <ArrowUpRight class="h-3 w-3 shrink-0" aria-hidden="true" />
      </RouterLink>
    </div>

    <!-- Note donnée par le Producteur (lot C8) -->
    <div
      v-if="candidature.my_rating"
      class="mt-3 border-t border-border/50 pt-3 text-sm"
      data-testid="candidature-my-rating"
    >
      <div class="flex items-center gap-2">
        <span class="text-xs font-medium text-muted-foreground">Votre note</span>
        <span class="inline-flex" :aria-label="`${candidature.my_rating.score} sur 5`">
          <Star
            v-for="star in 5"
            :key="star"
            class="h-4 w-4"
            :class="candidature.my_rating.score >= star ? 'text-amber-400' : 'text-gray-300'"
            :fill="candidature.my_rating.score >= star ? 'currentColor' : 'none'"
            aria-hidden="true"
          />
        </span>
      </div>
      <p v-if="candidature.my_rating.comment" class="mt-1 text-xs italic text-muted-foreground">
        « {{ candidature.my_rating.comment }} »
      </p>
    </div>

    <!-- Compact shipment tracking (UGC, post-confirmation — story 3.2) -->
    <div
      v-if="candidature.shipment && !hasVisited && !placeView && (candidature.shipment.transporteur || candidature.status !== 'cancelled')"
      class="mt-3 flex flex-wrap items-center gap-2 border-t border-border/50 pt-3 text-xs text-muted-foreground"
      data-testid="candidature-shipment-info"
    >
      <!-- Candidature annulée (place libérée) : l'étape du colis ne veut plus rien dire. -->
      <StatusPill v-if="!closedLabel && candidature.status !== 'cancelled'" :kind="tunnelStatusToPillKind(candidature.shipment.tunnel_status)">
        {{ candidature.shipment.tunnel_status_label }}
      </StatusPill>
      <!-- Prestation : aucun colis (#335) -->
      <span v-if="candidature.shipment.transporteur" class="min-w-0 wrap-anywhere">{{ candidature.shipment.transporteur }} · {{ candidature.shipment.numero_suivi }}</span>
    </div>

    <UgcVisitConfirmedCard
      v-if="hasVisited && candidature.shipment && (!placeView || isVisitOpen)"
      :id="visitId"
      embedded
      :hide-status="!!placeView"
      class="mt-3 border-t border-border/50 pt-3"
      :shipment="candidature.shipment"
      :face-name="candidateFirstName(candidature.face)"
      :prestation-name="ugcProductName ?? null"
      deal-label="Mission prestation"
      :closed-label="closedLabel ?? (candidature.status === 'cancelled' ? candidature.status_label : null)"
    />
    <!-- Hors du volet « Voir le passage » (#340) : le délai de 72 h court, l'action reste visible -->
    <UgcFalseVisitAction
      v-if="hasVisited && !closedLabel && candidature.status !== 'cancelled'"
      class="mt-3"
      :right="candidature.ugc_dispute?.false_visit"
      :who="candidateFirstName(candidature.face) || 'La Face'"
      :photos-shown="!placeView || isVisitOpen"
      :at-home="isAtFaceHome"
      @report="emit('report-false-visit', candidature.id)"
    />

    <!-- Réception à vérifier, puis litige UGC de cette Face -->
    <CandidatureDisputeBlock
      v-if="candidature.shipment"
      ref="disputeBlock"
      :candidature="candidature"
      :shipment="candidature.shipment"
      :is-withdrawing="isWithdrawingDispute === true"
      :withdraw-failure="disputeWithdrawFailure ?? null"
      :hide-photos="hasVisited"
      :is-prestation="isPrestation"
      :prestation-ends-on="prestationEndsOn"
      @contest="emit('contest-reception', candidature.id)"
      @withdraw="(disputeId: string) => emit('withdraw-dispute', candidature.id, disputeId)"
    />

    <!-- Reject Confirmation Dialog -->
    <Teleport to="body">
      <Transition
        enter-active-class="transition-all duration-200 ease-out"
        enter-from-class="opacity-0"
        enter-to-class="opacity-100"
        leave-active-class="transition-all duration-150 ease-in"
        leave-from-class="opacity-100"
        leave-to-class="opacity-0"
      >
        <div
          v-if="showRejectConfirmation"
          class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
          @click.self="cancelReject"
          @keydown="handleDialogKeydown"
        >
          <div
            class="w-full max-w-md rounded-xl bg-card p-6 shadow-xl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="reject-dialog-title"
          >
            <h3 id="reject-dialog-title" class="text-lg font-semibold text-foreground">
              Refuser cette candidature ?
            </h3>
            <p class="mt-2 text-sm text-muted-foreground">
              Êtes-vous sûr de vouloir refuser la candidature de
              <span class="font-medium text-foreground">{{ candidature.face.display_name }}</span> ?
            </p>
            <p class="mt-1 text-xs text-red-600">
              Cette action est irréversible.
            </p>
            <div class="mt-6 flex justify-end gap-3">
              <button
                id="reject-dialog-cancel"
                type="button"
                class="rounded-lg border border-border bg-card px-4 py-2 text-sm font-medium text-foreground transition-colors hover:bg-muted"
                @click="cancelReject"
              >
                Annuler
              </button>
              <button
                type="button"
                class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-red-700"
                @click="confirmReject"
              >
                Confirmer le refus
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Libérer une place prestation (#337) : sa propre fenêtre -->
    <PrestationReleaseDialog
      v-if="candidature.release?.prestation"
      :is-open="showReleaseConfirmation"
      :release="candidature.release"
      :face-name="candidature.face.display_name"
      :is-confirmed="candidature.status === 'confirmed'"
      @confirm="confirmRelease"
      @close="cancelRelease"
    />

    <!-- Release Confirmation Dialog (9-2, D-9.2.c) -->
    <Teleport to="body">
      <Transition
        enter-active-class="transition-all duration-200 ease-out"
        enter-from-class="opacity-0"
        enter-to-class="opacity-100"
        leave-active-class="transition-all duration-150 ease-in"
        leave-from-class="opacity-100"
        leave-to-class="opacity-0"
      >
        <div
          v-if="showReleaseConfirmation && !candidature.release?.prestation"
          class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
          @click.self="cancelRelease"
        >
          <div
            class="w-full max-w-md rounded-xl bg-card p-6 shadow-xl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="release-dialog-title"
          >
            <h3 id="release-dialog-title" class="text-lg font-semibold text-foreground">
              Libérer la place de cette Face ?
            </h3>
            <p class="mt-2 text-sm text-muted-foreground" data-testid="release-dialog-text">
              <template v-if="candidature.status === 'confirmed'">{{ confirmedReleaseText }}</template>
              <template v-else>
                <span class="font-medium text-foreground">{{ candidature.face.display_name }}</span>
                a été acceptée mais n'a pas reconfirmé sa participation. {{ releaseDialogConsequence }}
              </template>
            </p>
            <div class="mt-6 flex justify-end gap-3">
              <button
                type="button"
                class="rounded-lg border border-border bg-card px-4 py-2 text-sm font-medium text-foreground transition-colors hover:bg-muted"
                @click="cancelRelease"
              >
                Annuler
              </button>
              <button
                type="button"
                class="rounded-lg bg-amber-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-amber-700"
                @click="confirmRelease"
              >
                Confirmer la libération
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>
  </div>
</template>
