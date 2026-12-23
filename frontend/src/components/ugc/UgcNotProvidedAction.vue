<script setup lang="ts">
import { computed } from 'vue'
import { CalendarX } from 'lucide-vue-next'
import { UGC_DISPUTE_ALREADY_OPEN, UGC_DISPUTE_ALREADY_OPEN_TEXT, type UgcDisputePrestationRight } from './ugcDispute'

/**
 * « Signaler une prestation non assurée », côté Face : carte de suivi d'un booking (#321) et carte d'attente
 * d'une place de mission (#340). Le droit vient de l'API ; sans lui, rien n'est affiché.
 */
const props = defineProps<{ right?: UgcDisputePrestationRight | null }>()
const emit = defineEmits<{ report: [] }>()

/** Un autre litige est ouvert : le bouton reste là, grisé, avec la raison dessous. */
const isBlocked = computed(() => props.right?.blocked_reason === UGC_DISPUTE_ALREADY_OPEN)
</script>

<template>
  <div v-if="right?.allowed || isBlocked">
    <button
      type="button"
      class="flex min-h-10 w-full items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:text-gray-400 disabled:hover:bg-white pointer-coarse:min-h-11"
      :disabled="isBlocked"
      :aria-describedby="isBlocked ? 'ugc-not-provided-blocked' : undefined"
      data-testid="ugc-not-provided-btn"
      @click="emit('report')"
    >
      <CalendarX class="h-4 w-4" aria-hidden="true" />
      Signaler une prestation non assurée
    </button>
    <p
      v-if="isBlocked"
      id="ugc-not-provided-blocked"
      class="mt-2 text-[13px] leading-[18px] text-pretty text-gray-600"
      data-testid="ugc-not-provided-blocked"
    >
      {{ UGC_DISPUTE_ALREADY_OPEN_TEXT }}
    </p>
  </div>
</template>
