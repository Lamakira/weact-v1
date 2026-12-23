<script setup lang="ts">
import { computed } from 'vue'
import type { Mission, MissionSummary } from '../types'
import { prestationSummaryRows } from '../utils/prestationMissionView'

/** Période, clôture, places et commission d'une mission prestation (#341, maquette P2). */
const props = defineProps<{ mission: Mission; summary: MissionSummary }>()

const rows = computed(() => prestationSummaryRows(props.mission, props.summary))
</script>

<template>
  <dl
    v-if="rows.length"
    class="grid gap-2 rounded-[10px] border border-border bg-card p-4 text-sm leading-5"
    data-testid="prestation-mission-summary"
  >
    <div v-for="row in rows" :key="row.label" class="flex flex-wrap justify-between gap-x-4 gap-y-0.5">
      <dt class="text-muted-foreground">{{ row.label }}</dt>
      <dd class="font-medium text-foreground tabular-nums">{{ row.value }}</dd>
    </div>
  </dl>
</template>
