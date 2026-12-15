<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import {
  ProductPhotoGallery,
  UgcDisputeCard,
  UgcReceptionContestCard,
  candidatureDisputeAnchor,
  contestBlockedText,
  currentDispute,
  disputeDealState,
  disputePlaceText,
  disputeStatement,
  type DisputeReader,
  type Shipment,
} from '@/components/ugc'
import type { ProducerCandidature } from '../types'

/**
 * Réception et litige UGC d'une candidature, sur sa carte (Producteur) : photos à vérifier et
 * droit de contester, puis l'état du litige et son détail, ouvert sur place.
 */
const props = defineProps<{
  candidature: ProducerCandidature
  shipment: Shipment
  isWithdrawing: boolean
  withdrawFailure: string | null
}>()

const emit = defineEmits<{ contest: []; withdraw: [disputeId: string] }>()

const photos = computed(() => props.shipment.reception_photos ?? [])
const contest = computed(() => props.candidature.ugc_dispute?.contest ?? null)
const dispute = computed(() => currentDispute(props.candidature.ugc_dispute))
const anchorId = computed(() => candidatureDisputeAnchor(props.candidature.id))
const blockedText = computed(() => contestBlockedText(contest.value))

const reader = computed<DisputeReader>(() => ({
  role: 'producer',
  // L'API donne « prénom nom » ; les phrases du litige n'emploient que le prénom.
  otherName: props.candidature.face.display_name.split(' ')[0] || 'la Face',
  dealState: disputeDealState(props.shipment, ['confirmed', 'in_progress'].includes(props.candidature.status)),
  dealNoun: 'deal',
  uploadDeadlineAt: null,
  expectedAmount: null,
}))

const isOpen = computed(() => dispute.value?.status === 'open')
const summary = computed(() => {
  if (!dispute.value) return ''
  return isOpen.value
    ? 'Litige ouvert : un administrateur va trancher.'
    : disputeStatement(dispute.value, reader.value).title
})
const placeText = computed(() => (dispute.value ? disputePlaceText(dispute.value, reader.value) : null))

const isExpanded = ref(false)
const toggleLabel = computed(() => (isExpanded.value ? 'Masquer le litige' : 'Voir le litige'))
const rootRef = ref<HTMLElement | null>(null)
const toggleRef = ref<HTMLButtonElement | null>(null)
const disputeCard = ref<InstanceType<typeof UgcDisputeCard> | null>(null)

/** Le focus suit l'information qui remplace le bouton utilisé. */
function focus(): void {
  if (isExpanded.value) disputeCard.value?.focus()
  else toggleRef.value?.focus()
}

/** Arrivée par un lien vers ce litige : détail ouvert et amené à l'écran. */
async function reveal(): Promise<void> {
  isExpanded.value = dispute.value !== null
  await nextTick()
  const target = document.getElementById(anchorId.value) ?? rootRef.value
  target?.scrollIntoView?.({ block: 'start' })
}

defineExpose({ focus, reveal })
</script>

<template>
  <div ref="rootRef" class="mt-3 flex flex-col gap-3 empty:hidden">
    <UgcReceptionContestCard
      v-if="contest?.allowed"
      embedded
      :title-id="`ugc-contest-title-${candidature.id}`"
      :contest="contest"
      :photos="photos"
      :received-at="shipment.recu_le"
      :face-name="reader.otherName"
      @contest="emit('contest')"
    />
    <!-- Preuve « produit reçu » : photos jointes par la Face ; aucune sur les envois antérieurs. -->
    <ProductPhotoGallery
      v-else
      title="Photos du produit reçu"
      photo-label="Photo du produit reçu"
      :photos="photos"
    />
    <p v-if="blockedText" class="text-[13px] leading-[18px] text-gray-600" data-testid="candidature-contest-note">
      {{ blockedText }}
    </p>

    <template v-if="dispute">
      <div
        class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-lg px-3.5 py-2.5 text-sm leading-5"
        :class="isOpen ? 'bg-amber-50 text-amber-900' : 'bg-gray-50 text-gray-700'"
        data-testid="candidature-dispute-summary"
      >
        <p class="min-w-0 text-pretty break-words">
          {{ summary }}<template v-if="placeText && !isExpanded">. {{ placeText }}</template>
        </p>
        <button
          ref="toggleRef"
          type="button"
          class="inline-flex min-h-6 items-center rounded-sm font-semibold text-weact-700 underline underline-offset-2 hover:text-weact-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 pointer-coarse:min-h-11"
          :aria-expanded="isExpanded"
          :aria-controls="isExpanded ? anchorId : undefined"
          :aria-label="`${toggleLabel} : ${candidature.face.display_name}`"
          data-testid="candidature-dispute-toggle"
          @click="isExpanded = !isExpanded"
        >
          {{ toggleLabel }}
        </button>
      </div>
      <UgcDisputeCard
        v-if="isExpanded"
        ref="disputeCard"
        embedded
        :anchor-id="anchorId"
        :dispute="dispute"
        :reader="reader"
        :is-withdrawing="isWithdrawing"
        :withdraw-failure="withdrawFailure"
        @withdraw="emit('withdraw', dispute.id)"
      />
    </template>
  </div>
</template>
