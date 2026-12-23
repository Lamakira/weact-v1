<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import { Briefcase, Check, Clock, FileText, Lock, PackageCheck, UserX, Wallet } from 'lucide-vue-next'
import { formatBusinessDateTime } from '@/lib/dates'
import StatusPill from './StatusPill.vue'
import UgcDisputeWithdrawDialog from './UgcDisputeWithdrawDialog.vue'
import { CLOSED_BY_DISPUTE_LABEL } from './ugc'
import {
  DISPUTE_ANCHOR,
  isDamageReported,
  isNotReceivedReported,
  isPrestationDispute,
  isReceptionContested,
  type UgcDispute,
} from './ugcDispute'
import { disputeStatement, formatPausedDuration, otherParty, type DisputeReader } from './ugcDisputeText'

/**
 * Litige UGC d'un deal, pour l'une de ses deux parties : ouvert, retiré ou tranché. Ne connaît
 * ni le booking ni la mission ; tout vient du bloc `ugc_dispute` et du lecteur.
 *
 * Emplacement `action` : ce que le lecteur doit faire pendant ou après le litige (côté Face :
 * envoi de la vidéo, ou réception tardive du produit).
 */
const props = withDefaults(
  defineProps<{
    dispute: UgcDispute
    reader: DisputeReader
    /** Ancre des liens de notification ; à changer si plusieurs cartes partagent une page. */
    anchorId?: string
    isWithdrawing?: boolean
    withdrawFailure?: string | null
    /** Page de la mission, proposée au Producteur quand la place est libérée. */
    missionTo?: RouteLocationRaw | null
    /** Dans une carte qui a déjà son cadre : sans bordure ni marge, titres un rang plus bas. */
    embedded?: boolean
  }>(),
  { anchorId: DISPUTE_ANCHOR, isWithdrawing: false, withdrawFailure: null, missionTo: null, embedded: false },
)

const emit = defineEmits<{ withdraw: [] }>()

const isProducer = computed(() => props.reader.role === 'producer')
const isOpen = computed(() => props.dispute.status === 'open')
const isContested = computed(() => isReceptionContested(props.dispute))
const isDamaged = computed(() => isDamageReported(props.dispute))
/** Maquette F5 : la Face qui a signalé un produit abîmé lit ses délais arrêtés. */
const isPauseShown = computed(() => isDamaged.value && props.dispute.is_author && !isProducer.value)
const isActive = computed(() => props.reader.dealState === 'active')
const other = computed(() => otherParty(props.reader))
/** Litige ouvert, Face au compte supprimé : plus aucune vidéo ni réception n'est attendue d'elle. */
const isFaceGone = computed(() => isOpen.value && isProducer.value && props.reader.isOtherDeleted === true)
const statement = computed(() => disputeStatement(props.dispute, props.reader))

const pill = computed(() => {
  if (isPauseShown.value) return { kind: 'dispute' as const, label: 'Délais arrêtés' }
  if (isOpen.value) return { kind: 'dispute' as const, label: props.dispute.status_label }
  const closed = props.reader.dealState === 'closed' && props.dispute.status === 'resolved'
  return { kind: 'closed' as const, label: closed ? CLOSED_BY_DISPUTE_LABEL : props.dispute.status_label }
})

/** Litige d'une prestation encore ouvert (#321) : fausse confirmation de passage ou prestation non assurée. */
const isOpenPrestationDispute = computed(() => isOpen.value && isPrestationDispute(props.dispute))
const isFalseVisit = computed(() => isOpenPrestationDispute.value && props.dispute.type === 'false_visit_confirmation')
/** Seul l'auteur d'une contestation, d'un signalement de produit abîmé ou d'un litige de prestation encore ouvert le retire. */
const canWithdraw = computed(
  () => (isContested.value || isDamaged.value || isOpenPrestationDispute.value) && props.dispute.is_author,
)
const withdrawKind = computed(() => {
  if (isOpenPrestationDispute.value) return isFalseVisit.value ? 'false_visit' : 'not_provided'
  return isDamaged.value ? 'damage' : 'contest'
})
const hasMoneyBack = computed(
  () =>
    (props.dispute.amounts?.refunded ?? 0) > 0
    || (props.dispute.amounts?.already_refunded ?? 0) > 0
    || (props.dispute.face_gone_refund ?? 0) > 0,
)
const showMissionLink = computed(() => props.missionTo !== null && props.dispute.place !== null)

const isConfirming = ref(false)
const titleRef = ref<HTMLHeadingElement | null>(null)

function focus(): void {
  titleRef.value?.focus()
}

// Le litige a changé pendant la confirmation (retiré ou tranché) : elle se ferme, et le focus
// va au nouveau titre, car le bouton qui l'avait ouverte a disparu.
watch(canWithdraw, async (can) => {
  if (can || !isConfirming.value) return
  isConfirming.value = false
  await nextTick()
  focus()
})

defineExpose({ focus })

const secondaryButton =
  'inline-flex min-h-10 items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 max-sm:w-full pointer-coarse:min-h-11'
</script>

<template>
  <section
    :id="anchorId"
    class="flex scroll-mt-4 flex-col gap-3.5"
    :class="{ 'rounded-[10px] border border-gray-200 bg-white p-5': !embedded }"
    :aria-labelledby="`${anchorId}-heading`"
    data-testid="ugc-dispute-card"
  >
    <div class="flex items-center justify-between gap-3">
      <component :is="embedded ? 'h3' : 'h2'" :id="`${anchorId}-heading`" class="text-sm font-bold text-gray-900">Litige UGC</component>
      <StatusPill class="shrink-0" :kind="pill.kind">{{ pill.label }}</StatusPill>
    </div>

    <div class="min-w-0">
      <component
        :is="embedded ? 'h4' : 'h3'"
        ref="titleRef"
        tabindex="-1"
        class="rounded-sm text-base font-bold leading-[22px] text-balance break-words text-gray-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2"
        data-testid="ugc-dispute-title"
      >
        {{ statement.title }}
      </component>
      <p
        v-if="statement.text.length"
        class="mt-1 text-sm leading-5 text-pretty break-words text-gray-700"
        data-testid="ugc-dispute-text"
      >
        <template v-for="(part, index) in statement.text" :key="index"><template v-if="typeof part === 'string'">{{ part }}</template><strong v-else class="font-bold text-gray-900">{{ part.strong }}</strong></template>
      </p>
    </div>

    <div v-if="isPauseShown" class="min-w-0 rounded-lg bg-gray-50 px-3.5 py-3" data-testid="ugc-dispute-paused">
      <p class="text-xs font-medium text-gray-500">
        {{ dispute.type_label }} · envoyé le {{ formatBusinessDateTime(dispute.opened_at, 'long') }}
      </p>
      <dl class="mt-2 flex flex-col gap-2 text-sm leading-5">
        <div v-if="reader.pausedVideo" class="flex justify-between gap-4">
          <dt class="shrink-0 text-gray-500">{{ reader.pausedVideo.label }}</dt>
          <dd class="min-w-0 text-right font-medium text-gray-900">
            {{ formatPausedDuration(reader.pausedVideo.remainingSeconds) }} restants, en pause
          </dd>
        </div>
        <div class="flex justify-between gap-4">
          <dt class="shrink-0 text-gray-500">Votre motif</dt>
          <dd class="min-w-0 text-right font-medium break-words text-gray-900">{{ dispute.reason_label }}</dd>
        </div>
      </dl>
    </div>

    <div v-else-if="isOpen && dispute.is_author" class="min-w-0 rounded-lg bg-gray-50 px-3.5 py-3">
      <p class="text-xs font-medium text-gray-500">
        {{ isContested ? 'Votre contestation' : 'Votre signalement' }}, le {{ formatBusinessDateTime(dispute.opened_at, 'long') }}
      </p>
      <p class="mt-1 text-sm font-bold leading-5 text-gray-900">{{ dispute.reason_label }}</p>
      <p v-if="dispute.message" class="mt-1 whitespace-pre-line break-words text-sm leading-5 text-gray-700">{{ dispute.message }}</p>
    </div>

    <div v-if="dispute.admin_note" class="min-w-0 rounded-lg bg-gray-50 px-3.5 py-3">
      <p class="text-xs font-medium text-gray-500">Motif de l'administrateur</p>
      <p class="mt-1 whitespace-pre-line break-words text-sm leading-5 text-gray-700">{{ dispute.admin_note }}</p>
    </div>

    <p v-if="isFaceGone" class="flex items-start gap-2.5 text-sm leading-5 text-gray-700" data-testid="ugc-dispute-face-gone">
      <UserX class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
      <span class="min-w-0">La Face a supprimé son compte&nbsp;: elle ne livrera plus de vidéo.</span>
    </p>

    <ul v-else-if="(isContested || isFalseVisit) && (isProducer || (isActive && reader.uploadDeadlineAt))" class="flex flex-col gap-2 text-sm leading-5 text-gray-700">
      <template v-if="isProducer">
        <li v-if="isActive" class="flex items-start gap-2.5">
          <Check class="mt-0.5 h-4 w-4 shrink-0 text-emerald-700" aria-hidden="true" />
          <span class="min-w-0">{{ other.subject }} peut continuer à livrer ses vidéos. Ses délais ne changent pas.</span>
        </li>
        <li class="flex items-start gap-2.5">
          <Lock class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
          <span class="min-w-0">Vous ne pouvez pas valider sa vidéo Avis avant la décision.</span>
        </li>
      </template>
      <li v-else class="flex items-start gap-2.5">
        <Clock class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
        <span class="min-w-0">
          <strong class="font-bold text-gray-900">Vos délais continuent.</strong>
          Envoyez votre vidéo à temps pour éviter la suspension.
        </span>
      </li>
    </ul>

    <ul v-if="isProducer && isNotReceivedReported(dispute)" class="flex flex-col gap-2 text-sm leading-5 text-gray-700">
      <li class="flex items-start gap-2.5">
        <FileText class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
        <span class="min-w-0">Gardez votre preuve d'envoi&nbsp;: l'administrateur peut vous la demander.</span>
      </li>
      <li v-if="!isFaceGone" class="flex items-start gap-2.5">
        <PackageCheck class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
        <span class="min-w-0">Si le colis arrive, {{ other.inline }} confirmera la réception et le litige se fermera.</span>
      </li>
    </ul>

    <slot name="action" />

    <div v-if="canWithdraw || hasMoneyBack || showMissionLink" class="flex flex-wrap gap-2.5">
      <button v-if="canWithdraw" type="button" :class="secondaryButton" data-testid="ugc-withdraw-btn" @click="isConfirming = true">
        {{ withdrawKind === 'contest' ? 'Retirer ma contestation' : 'Retirer mon signalement' }}
      </button>
      <RouterLink v-if="hasMoneyBack" :to="{ name: 'producer-wallet' }" :class="secondaryButton" data-testid="ugc-dispute-wallet-link">
        <Wallet class="h-4 w-4" aria-hidden="true" />
        Voir mon portefeuille
      </RouterLink>
      <RouterLink v-if="showMissionLink" :to="missionTo!" :class="secondaryButton" data-testid="ugc-dispute-mission-link">
        <Briefcase class="h-4 w-4" aria-hidden="true" />
        Voir la mission
      </RouterLink>
    </div>

    <UgcDisputeWithdrawDialog
      v-if="isConfirming && canWithdraw"
      :kind="withdrawKind"
      :face-name="other.inline"
      :is-submitting="isWithdrawing"
      :failure="withdrawFailure"
      :closure-refund="dispute.withdrawal_refund"
      :closes-booking="dispute.withdrawal_closes_booking === true"
      :is-place="reader.dealNoun === 'place'"
      @close="isConfirming = false"
      @confirm="emit('withdraw')"
    />
  </section>
</template>
