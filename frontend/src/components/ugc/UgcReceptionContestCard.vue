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
const props = withDefaults(
  defineProps<{
    contest: UgcDisputeContest
    photos: ProductPhoto[]
    receivedAt: string | null
    /** Prénom de la Face. */
    faceName: string
    /** À changer si plusieurs cartes partagent une page. */
    titleId?: string
    /** Dans une carte qui dit déjà « Produit reçu » : sans cadre, l'essentiel seulement. */
    embedded?: boolean
  }>(),
  { titleId: 'ugc-contest-title', embedded: false },
)

const emit = defineEmits<{ contest: [] }>()

const hasPhotos = computed(() => props.photos.length > 0)
</script>

<template>
  <section
    :class="{ 'rounded-[10px] border border-gray-200 bg-white p-5': !embedded }"
    :aria-labelledby="titleId"
    data-testid="ugc-contest-card"
  >
    <h3 v-if="embedded" :id="titleId" :class="hasPhotos ? 'text-xs text-gray-500' : 'sr-only'">
      {{ hasPhotos ? 'Photos du produit reçu' : 'Contester la réception' }}
    </h3>
    <h2 v-else :id="titleId" class="text-base font-bold leading-[22px] text-balance text-gray-900">
      {{ hasPhotos ? 'Photos du produit reçu' : 'Produit reçu' }}
    </h2>
    <p v-if="receivedAt && !embedded" class="mt-0.5 text-[13px] leading-[18px] text-gray-500">
      {{ hasPhotos ? 'Envoyées' : 'Réception confirmée' }} par {{ faceName }} le {{ formatBusinessDateTime(receivedAt, 'long') }}
    </p>

    <div class="flex" :class="embedded ? 'mt-2 flex-col gap-3' : 'mt-3 flex-wrap items-center gap-x-5 gap-y-3'">
      <ProductPhotoGallery v-if="hasPhotos" :photos="photos" photo-label="Photo du produit reçu" />
      <div class="flex min-w-0 flex-col items-start gap-2.5" :class="{ 'flex-[1_1_220px]': !embedded }">
        <p class="text-sm leading-5 text-pretty text-gray-700">
          <template v-if="!embedded">{{ hasPhotos ? 'Ces photos ne montrent pas le produit que vous avez envoyé' : 'La réception ne vous semble pas correcte' }}&nbsp;?
          Vous pouvez contester la réception</template><template v-else>Vous pouvez contester</template><template v-if="contest.deadline_at">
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
