<script setup lang="ts">
import { computed } from 'vue'
import { formatPrestationDay } from '@/components/ugc/prestationPeriod'
import type { ReleasePeriodStarted } from '../types'

/** Pourquoi une place prestation ne se libère plus (#337, planche « P2 · Période commencée »). */
const props = defineProps<{ period: ReleasePeriodStarted; faceName: string }>()

const text = computed(() => {
  const { starts_on: startsOn, closes_on: closesOn } = props.period
  const reason = `La période a commencé${startsOn ? ` le ${formatPrestationDay(startsOn)}` : ''}\u00A0: cette place ne peut plus être libérée.`
  return closesOn ? `${reason} Si ${props.faceName} ne vient pas, la place est fermée le ${formatPrestationDay(closesOn)}.` : reason
})
</script>

<template>
  <p class="mt-3 text-xs leading-4 text-pretty wrap-anywhere text-muted-foreground" data-testid="release-period-started">{{ text }}</p>
</template>
