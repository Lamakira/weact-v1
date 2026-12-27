<script setup lang="ts">
import { computed } from 'vue'
import { CalendarDays, Info } from 'lucide-vue-next'
import type { PrestationIntro } from '../utils/prestationMissionView'

/** Ce que la période change pour le Producteur, au-dessus des places (#341, maquette P2). */
const props = defineProps<{ intro: PrestationIntro }>()

const icon = computed(() => (props.intro.title ? CalendarDays : Info))
</script>

<template>
  <div
    class="mb-4 flex items-start gap-2.5 rounded-lg border p-3.5 text-sm leading-5"
    :class="intro.title ? 'border-weact-100 bg-weact-50' : 'border-border bg-muted/40'"
    data-testid="prestation-period-intro"
  >
    <component :is="icon" class="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
    <p class="min-w-0 text-pretty text-muted-foreground">
      <strong v-if="intro.title" class="block font-semibold text-foreground">{{ intro.title }}</strong>
      {{ intro.text }}
    </p>
  </div>
</template>
