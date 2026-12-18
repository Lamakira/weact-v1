<script setup lang="ts">
import { ref } from 'vue'
import { RouterLink } from 'vue-router'
import { Lock } from 'lucide-vue-next'

/**
 * Refus de création d'un UGC par les sanctions de fiabilité (#318, maquette P6) : la phrase du
 * serveur (deux écarts prouvés en 12 mois, ou complément de commission impayé) et le chemin vers le
 * tableau de bord, où le complément se paie. Placé au-dessus des champs UGC des formulaires de
 * booking et de mission. Le bouton d'envoi du formulaire reste actif : à l'envoi, le formulaire
 * appelle `focus()` pour amener le lecteur ici.
 */
defineProps<{
  message: string
}>()

const root = ref<HTMLElement | null>(null)

defineExpose({
  focus: (): void => root.value?.focus(),
})
</script>

<template>
  <div
    ref="root"
    role="alert"
    tabindex="-1"
    class="flex items-start gap-3 rounded-xl border border-line bg-white p-4 text-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-weact-600"
    data-testid="ugc-creation-blocked"
  >
    <Lock class="mt-0.5 h-5 w-5 flex-none text-red-800" aria-hidden="true" />
    <div class="min-w-0 space-y-1.5">
      <p class="text-ink">{{ message }}</p>
      <RouterLink
        :to="{ name: 'producer-dashboard' }"
        class="inline-block rounded-sm font-semibold text-weact-700 hover:text-weact-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600"
      >
        Ouvrir le tableau de bord
      </RouterLink>
    </div>
  </div>
</template>
