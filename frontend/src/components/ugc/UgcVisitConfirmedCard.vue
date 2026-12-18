<script setup lang="ts">
import { computed } from 'vue'
import { formatBusinessDateTime } from '@/lib/dates'
import StatusPill from './StatusPill.vue'
import ProductPhotoGallery from './ProductPhotoGallery.vue'
import { UGC_PRESTATION_AVIS_DAYS, tunnelStatusToPillKind, type Shipment } from './ugc'

/**
 * Passage confirmé, côté Producteur (#320, maquette P3) : quand la Face est passée, ses photos et les
 * échéances des vidéos. Le Producteur ne voit jamais la réponse de la Face à la question de valeur.
 * Les dates viennent du serveur.
 */
const props = defineProps<{
  shipment: Shipment
  /** « Aïcha » ; null : « La Face ». */
  faceName: string | null
  prestationName: string | null
  /** Deal clos hors litige : ce libellé, neutre, remplace l'état du tunnel. */
  closedLabel?: string | null
}>()

const who = computed(() => props.faceName || 'La Face')
const pillKind = computed(() => (props.closedLabel ? 'closed' : tunnelStatusToPillKind(props.shipment.tunnel_status)))
const photos = computed(() => props.shipment.reception_photos ?? [])

const onSiteLine = computed(() => {
  if (props.shipment.unboxing_deadline_at && props.shipment.tunnel_status === 'received') {
    return `Avant le ${formatBusinessDateTime(props.shipment.unboxing_deadline_at, 'long')}`
  }
  return props.shipment.tunnel_status === 'unboxing_in_review' ? 'Envoyée, à valider' : null
})

/** Échéances seulement tant qu'une vidéo est attendue ou à valider : un deal terminé, suspendu ou clos n'en a plus. */
const showDeadlines = computed(() =>
  !props.closedLabel && ['received', 'unboxing_in_review', 'avis_pending', 'avis_in_review'].includes(props.shipment.tunnel_status),
)

const avisLine = computed(() =>
  props.shipment.avis_deadline_at
    ? `Avant le ${formatBusinessDateTime(props.shipment.avis_deadline_at, 'long')}`
    : `${UGC_PRESTATION_AVIS_DAYS}\u00A0jours après la validation de la vidéo sur place`,
)
</script>

<template>
  <section
    v-if="shipment.recu_le"
    class="flex min-w-0 flex-col gap-4 rounded-xl border border-gray-200 bg-white p-5"
    aria-labelledby="ugc-visit-confirmed-title"
    data-testid="ugc-visit-confirmed-card"
  >
    <div class="flex min-w-0 items-start gap-3">
      <div class="flex min-w-0 flex-1 flex-col gap-0.5">
        <h2 id="ugc-visit-confirmed-title" class="text-[15px] font-semibold leading-5 text-gray-900">
          {{ who }} a confirmé son passage le {{ formatBusinessDateTime(shipment.recu_le, 'long') }}
        </h2>
        <p class="text-sm leading-5 text-pretty text-gray-500">
          <template v-if="prestationName">{{ prestationName }} · </template>Booking prestation
        </p>
      </div>
      <StatusPill class="shrink-0" :kind="pillKind">{{ closedLabel || shipment.tunnel_status_label }}</StatusPill>
    </div>

    <ProductPhotoGallery
      v-if="photos.length"
      large
      title="Photos du passage"
      photo-label="Photo du passage"
      :photos="photos"
    />

    <div v-if="showDeadlines" class="rounded-lg bg-gray-50 px-3.5 py-3">
      <dl class="flex flex-col gap-2 text-sm leading-5">
        <div v-if="onSiteLine" class="flex justify-between gap-4">
          <dt class="shrink-0 text-gray-500">Vidéo sur place</dt>
          <dd class="min-w-0 text-right font-medium text-gray-900" data-testid="ugc-visit-on-site-deadline">{{ onSiteLine }}</dd>
        </div>
        <div class="flex justify-between gap-4">
          <dt class="shrink-0 text-gray-500">Avis</dt>
          <dd class="min-w-0 text-right font-medium text-gray-900" data-testid="ugc-visit-avis-deadline">{{ avisLine }}</dd>
        </div>
      </dl>
    </div>
  </section>
</template>
