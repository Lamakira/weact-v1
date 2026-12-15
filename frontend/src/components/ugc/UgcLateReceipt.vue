<script setup lang="ts">
import { Loader2, PackageCheck } from 'lucide-vue-next'
import { UGC_UNBOXING_DAYS } from './ugc'

/**
 * Le colis arrive après le signalement : la Face confirme la réception, ce qui ferme le litige.
 * Va dans l'emplacement `action` d'UgcDisputeCard, à la place du « Produit reçu » de la carte de suivi.
 */
defineProps<{ isSubmitting?: boolean }>()

const emit = defineEmits<{ 'confirm-receipt': [] }>()
</script>

<template>
  <div class="border-t border-gray-100 pt-3.5" data-testid="ugc-late-receipt">
    <p class="text-sm leading-5 text-pretty text-gray-700">
      Le colis est arrivé&nbsp;? Confirmez la réception&nbsp;: le litige se fermera et vous aurez
      {{ UGC_UNBOXING_DAYS }}&nbsp;jours pour envoyer la vidéo Unboxing.
    </p>
    <button
      type="button"
      class="mt-3 inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-weact-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-weact-700 active:bg-weact-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-progress max-sm:w-full pointer-coarse:min-h-11"
      :disabled="isSubmitting"
      data-testid="confirm-receipt-btn"
      @click="emit('confirm-receipt')"
    >
      <Loader2 v-if="isSubmitting" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
      <PackageCheck v-else class="h-4 w-4" aria-hidden="true" />
      Produit reçu
    </button>
  </div>
</template>
