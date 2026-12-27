<script setup lang="ts">
import { computed } from 'vue'
import { FloatingDateField } from '@/components/ui/form'
import { PRESTATION_MAX_DAYS, PRESTATION_MIN_DAYS, prestationPeriodDays } from './prestationPeriod'

/** Période de validité d'une prestation : « Du », « Au », et sa durée dès qu'elle se lit. */
const props = withDefaults(
  defineProps<{
    startsOn: string
    endsOn: string
    /** Premier jour possible de la période (aujourd'hui au Bénin). */
    min?: string
    startsOnError?: string
    endsOnError?: string
    /** Mission : une seule période pour toutes les Faces. */
    mission?: boolean
  }>(),
  { min: undefined, startsOnError: undefined, endsOnError: undefined, mission: false },
)

const emit = defineEmits<{
  'update:startsOn': [value: string]
  'update:endsOn': [value: string]
}>()

/** « 30 jours » sous les dates, tant que la période se lit. */
const days = computed(() => prestationPeriodDays(props.startsOn, props.endsOn))
</script>

<template>
  <div data-testid="prestation-period">
    <p class="text-xs font-medium text-gray-600">Période de validité</p>
    <p class="mb-2 mt-0.5 text-xs text-gray-500">
      Entre {{ PRESTATION_MIN_DAYS }} et {{ PRESTATION_MAX_DAYS }} jours{{ mission ? ', la même pour toutes les Faces. Chaque Face' : '. La Face' }} passe quand elle veut dans cette période ; vous fixez le créneau ensemble dans la conversation.
    </p>
    <div class="grid grid-cols-2 items-start gap-3">
      <FloatingDateField
        id="validity_starts_on"
        :model-value="startsOn"
        label="Du"
        :min="min"
        :error="startsOnError"
        required
        @update:model-value="emit('update:startsOn', $event)"
      />
      <FloatingDateField
        id="validity_ends_on"
        :model-value="endsOn"
        label="Au"
        :min="startsOn || min"
        :error="endsOnError"
        required
        @update:model-value="emit('update:endsOn', $event)"
      />
    </div>
    <p v-if="days && !startsOnError && !endsOnError" class="mt-1 px-0.5 text-xs text-gray-500" data-testid="prestation-period-days">
      {{ days }} jours
    </p>
  </div>
</template>
