<script setup lang="ts">
import { computed } from 'vue'
import { CLOSED_BY_DISPUTE_LABEL } from '@/components/ugc/ugc'
import { BookingStatusLabel, CLOSED_WITHOUT_VIDEOS_LABEL, type BookingStatusType } from '../types'

const props = defineProps<{
  status: BookingStatusType
  /** Libellé du point de vue de la personne qui lit (lot F4) ; sinon le libellé par défaut du statut. */
  label?: string
  /** Deal UGC clos par litige : neutre, quel que soit le statut du booking (annulé = rouge). */
  closedByDispute?: boolean
  /** Booking UGC clos parce que la Face n'a pas livré ses vidéos : neutre, personne n'a annulé. */
  closedWithoutVideos?: boolean
  /** Demande retenue par l'admin (#316) : refusée, elle est rouge alors que le booking reste en attente. */
  priceReview?: 'pending' | 'refused' | null
}>()

const statusColorClasses: Record<BookingStatusType, string> = {
  pending: 'bg-amber-100 text-amber-800',
  accepted: 'bg-sky-100 text-sky-800',
  refused: 'bg-red-100 text-red-800',
  paid: 'bg-blue-100 text-blue-800',
  commission_paid: 'bg-blue-100 text-blue-800',
  in_progress: 'bg-teal-100 text-teal-800',
  confirmed_by_face: 'bg-emerald-100 text-emerald-800',
  confirmed_by_producer: 'bg-emerald-100 text-emerald-800',
  completed: 'bg-emerald-100 text-emerald-800',
  expired: 'bg-red-100 text-red-800',
  cancelled_by_producer: 'bg-red-100 text-red-800',
  cancelled_by_face: 'bg-red-100 text-red-800',
  no_show: 'bg-red-100 text-red-800',
}

// Côté Face/Producteur, « payé » = argent en séquestre : même mot que la page booking (lot C6).
// L'administration garde BookingStatusLabel tel quel.
const userFacingLabels: Partial<Record<BookingStatusType, string>> = {
  paid: 'Paiement sécurisé',
}

const displayLabel = computed(() => {
  if (props.closedByDispute) return CLOSED_BY_DISPUTE_LABEL
  if (props.closedWithoutVideos) return CLOSED_WITHOUT_VIDEOS_LABEL
  return props.label ?? userFacingLabels[props.status] ?? BookingStatusLabel[props.status] ?? props.status
})
const NEUTRAL_CLASSES = 'bg-gray-100 text-gray-800'
const colorClass = computed(() => {
  if (props.closedByDispute || props.closedWithoutVideos) return NEUTRAL_CLASSES
  if (props.priceReview === 'refused') return statusColorClasses.refused
  return statusColorClasses[props.status] || NEUTRAL_CLASSES
})
</script>

<template>
  <span
    class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium"
    :class="colorClass"
  >
    {{ displayLabel }}
  </span>
</template>
