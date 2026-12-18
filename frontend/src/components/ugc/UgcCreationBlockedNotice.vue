<script setup lang="ts">
import { RouterLink } from 'vue-router'
import { Lock } from 'lucide-vue-next'

/**
 * Refus de création d'un UGC par les sanctions de fiabilité (#318, maquette P6) : la phrase du
 * serveur (deux écarts prouvés en 12 mois, ou complément de commission impayé) et le chemin vers le
 * tableau de bord, où le complément se paie. Placé au-dessus des champs UGC des formulaires de
 * booking et de mission.
 */
defineProps<{
  message: string
}>()
</script>

<template>
  <div
    role="alert"
    class="flex items-start gap-3 rounded-xl border border-line bg-white p-4 text-sm"
    data-testid="ugc-creation-blocked"
  >
    <Lock class="mt-0.5 h-5 w-5 flex-none text-red-800" aria-hidden="true" />
    <div class="min-w-0 space-y-1.5">
      <p class="text-ink">{{ message }}</p>
      <RouterLink
        :to="{ name: 'producer-dashboard' }"
        class="inline-block rounded-sm font-semibold text-weact-700 hover:text-weact-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600"
      >
        Voir sur mon tableau de bord
      </RouterLink>
    </div>
  </div>
</template>
