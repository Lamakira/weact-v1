<script setup lang="ts">
import { computed } from 'vue'
import { formatMoney } from '@/utils/money'
import { formatPrestationPeriodWithYear } from './prestationPeriod'

/** Lieu (ou adresse), période de validité et valeur d'une place prestation (#335, maquettes F2 et F3). */
const props = defineProps<{
  locationLabel: string | null | undefined
  /** Ville et quartier publics. */
  area: string | null | undefined
  /** Adresse exacte : seulement pour une Face dont la place est confirmée (le serveur la donne ou non). */
  address?: string | null
  startsOn: string | null | undefined
  endsOn: string | null | undefined
  value: number | null | undefined
}>()

const place = computed(() => [props.locationLabel, props.area].filter(Boolean).join(' · '))
const period = computed(() =>
  props.startsOn && props.endsOn ? formatPrestationPeriodWithYear(props.startsOn, props.endsOn) : '',
)
</script>

<template>
  <dl class="flex flex-col gap-2 rounded-lg bg-gray-50 px-3.5 py-3 text-sm leading-5" data-testid="prestation-place-facts">
    <div v-if="address || place" class="flex justify-between gap-4">
      <dt class="shrink-0 text-gray-500">{{ address ? 'Adresse' : 'Lieu' }}</dt>
      <dd class="min-w-0 text-right font-medium wrap-anywhere text-gray-900" data-testid="prestation-place">{{ address || place }}</dd>
    </div>
    <div v-if="period" class="flex justify-between gap-4">
      <dt class="shrink-0 text-gray-500">Période de validité</dt>
      <dd class="min-w-0 text-right font-medium text-gray-900" data-testid="prestation-place-period">{{ period }}</dd>
    </div>
    <div v-if="value != null" class="flex justify-between gap-4">
      <dt class="shrink-0 text-gray-500">Valeur</dt>
      <dd class="min-w-0 text-right font-medium tabular-nums text-gray-900">{{ formatMoney(value) }}</dd>
    </div>
  </dl>
</template>
