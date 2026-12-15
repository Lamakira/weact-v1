<script setup lang="ts">
import { computed } from 'vue'
import { Flag } from 'lucide-vue-next'
import { formatBusinessDateTime } from '@/lib/dates'
import ProductPhotoGallery from './ProductPhotoGallery.vue'
import type { ProductPhoto } from './ugc'
import type { UgcDisputeContest } from './ugcDispute'

/**
 * Photos de réception à vérifier par le Producteur, avec le droit de contester et sa date
 * limite. À afficher seulement quand `contest.allowed` ; sinon, voir `contestBlockedText`.
 */
const props = defineProps<{
  contest: UgcDisputeContest
  photos: ProductPhoto[]
  receivedAt: string | null
  /** Prénom de la Face. */
  faceName: string
}>()

const emit = defineEmits<{ contest: [] }>()

const hasPhotos = computed(() => props.photos.length > 0)
</script>

<template>
  <section
    class="rounded-[10px] border border-gray-200 bg-white p-5"
    aria-labelledby="ugc-contest-title"
    data-testid="ugc-contest-card"
  >
    <h2 id="ugc-contest-title" class="text-base font-bold leading-[22px] text-balance text-gray-900">
      {{ hasPhotos ? 'Photos du produit reçu' : 'Produit reçu' }}
    </h2>
    <p v-if="receivedAt" class="mt-0.5 text-[13px] leading-[18px] text-gray-500">
      {{ hasPhotos ? 'Envoyées' : 'Réception confirmée' }} par {{ faceName }} le {{ formatBusinessDateTime(receivedAt, 'long') }}
    </p>

    <div class="mt-3.5 flex flex-wrap items-center gap-x-5 gap-y-3.5">
      <ProductPhotoGallery v-if="hasPhotos" :photos="photos" photo-label="Photo du produit reçu" />
      <div class="flex min-w-0 flex-[1_1_260px] flex-col items-start gap-3.5">
        <p class="text-sm leading-5 text-pretty text-gray-700">
          {{ hasPhotos ? 'Ces photos ne montrent pas le produit que vous avez envoyé' : 'La réception ne vous semble pas correcte' }}&nbsp;?
          Vous pouvez contester la réception<template v-if="contest.deadline_at">
            jusqu'au <strong class="font-bold text-gray-900">{{ formatBusinessDateTime(contest.deadline_at, 'long') }}</strong></template>.
        </p>
        <button
          type="button"
          class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 max-sm:w-full pointer-coarse:min-h-11"
          data-testid="ugc-contest-btn"
          @click="emit('contest')"
        >
          <Flag class="h-4 w-4" aria-hidden="true" />
          Contester la réception
        </button>
      </div>
    </div>
  </section>
</template>
