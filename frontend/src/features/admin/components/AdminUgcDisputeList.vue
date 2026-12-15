<script setup lang="ts">
import { RouterLink } from 'vue-router'
import type { AdminUgcDispute } from '../services/adminUgcDisputesApi'

/**
 * Litiges à gauche de la page. Chaque carte est un lien (`?litige=`) : le litige ouvert
 * survit au rechargement, au partage et au bouton Retour.
 */
defineProps<{
  disputes: AdminUgcDispute[]
  selectedId: string | null
}>()

const HOUR_MS = 60 * 60 * 1000

/** Ancienneté : « 2 h », « 1 jour », « 4 jours ». */
function age(openedAt: string): string {
  const hours = Math.floor((Date.now() - new Date(openedAt).getTime()) / HOUR_MS)
  if (hours < 1) return 'Moins d\'1\u00A0h'
  if (hours < 24) return `${hours}\u00A0h`
  const days = Math.floor(hours / 24)
  return days === 1 ? '1\u00A0jour' : `${days}\u00A0jours`
}
</script>

<template>
  <ul class="space-y-2" aria-label="Litiges à trancher">
    <li v-for="dispute in disputes" :key="dispute.id">
      <RouterLink
        :to="{ query: { litige: dispute.id } }"
        class="block rounded-xl border border-line bg-white px-3.5 py-3 transition-colors hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2"
        :class="dispute.id === selectedId ? 'lg:border-weact-600 lg:bg-weact-50 lg:hover:bg-weact-50' : ''"
        :aria-current="dispute.id === selectedId ? 'true' : undefined"
        data-testid="ugc-dispute-card"
      >
        <span class="flex items-baseline justify-between gap-3">
          <span class="text-dash font-semibold text-ink">{{ dispute.type_label }}</span>
          <span class="flex-none text-xs tabular-nums text-ink-2">{{ age(dispute.opened_at) }}</span>
        </span>
        <span class="mt-1 block break-words text-dash text-ink">
          {{ dispute.face.display_name }} et {{ dispute.producer.display_name }}
        </span>
        <span v-if="dispute.deal" class="mt-1 block text-xs text-ink-2">
          {{ dispute.deal.kind_label }} · {{ dispute.deal.formula_label }}
        </span>
      </RouterLink>
    </li>
  </ul>
</template>
