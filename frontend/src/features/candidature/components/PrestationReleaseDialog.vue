<script setup lang="ts">
import { computed } from 'vue'
import { Calendar, Info, Users, Wallet } from 'lucide-vue-next'
import { formatPrestationDay } from '@/components/ugc/prestationPeriod'
import { formatMoney } from '@/utils/money'
import type { CandidatureRelease } from '../types'
import PrestationPlaceDialog from './PrestationPlaceDialog.vue'

/** Avant de libérer la place d'une Face dans une mission prestation (#337, maquette P3), aux faits du serveur. */
const props = defineProps<{
  isOpen: boolean
  release: CandidatureRelease
  faceName: string
  /** La Face a confirmé sa place ; faux : elle est retenue. */
  isConfirmed: boolean
}>()

const emit = defineEmits<{ confirm: []; close: [] }>()

const opening = computed(() => {
  const { open_until: openUntil, closed_since: closedSince } = props.release.prestation ?? {}
  if (openUntil) return `La place est ouverte à une autre Face\u00A0: les candidatures durent jusqu’au ${formatPrestationDay(openUntil)}.`
  return `La place ne se rouvre pas\u00A0: les candidatures sont closes${closedSince ? ` depuis le ${formatPrestationDay(closedSince)}` : ''}.`
})

const points = computed(() => {
  const { amounts, prestation } = props.release
  return [
    { icon: Users, text: opening.value },
    amounts
      ? {
          icon: Wallet,
          text: `${formatMoney(amounts.refunded)} seront crédités sur votre portefeuille WeAct. WeAct garde ${formatMoney(amounts.kept)} sur les ${formatMoney(amounts.paid)} payés.`,
        }
      : {
          icon: Info,
          text: 'Votre commission de publication reste liée à la mission. Elle vous est rendue seulement si aucune Face ne vient.',
        },
    ...(prestation?.period_starts_on
      ? [{ icon: Calendar, text: `Vous ne pourrez plus libérer de place à partir du ${formatPrestationDay(prestation.period_starts_on)}, début de la période.` }]
      : []),
  ]
})
</script>

<template>
  <PrestationPlaceDialog
    :is-open="isOpen"
    title="Libérer la place de cette Face&nbsp;?"
    :subtitle="[release.prestation?.name, faceName].filter(Boolean).join(' · ')"
    :text="`${faceName} ${isConfirmed ? 'a confirmé sa place' : 'n’a pas encore confirmé sa place'}. Sa candidature sera annulée et elle sera prévenue.`"
    :points="points"
    confirm-text="Confirmer la libération"
    cancel-text="Annuler"
    @confirm="emit('confirm')"
    @close="emit('close')"
  />
</template>
