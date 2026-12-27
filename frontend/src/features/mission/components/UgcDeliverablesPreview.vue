<script setup lang="ts">
import { computed } from 'vue'
import { ChronoRing } from '@/components/ugc'
import { UGC_PRESTATION_AVIS_DAYS, UGC_PRESTATION_ON_SITE_DAYS } from '@/components/ugc/ugc'

const props = defineProps<{
  nombreVideos: number | null
  /** Mission prestation : délais comptés depuis le passage, aucun produit reçu. */
  prestation?: boolean
}>()

const extraVideos = computed(() => Math.max(0, (props.nombreVideos ?? 0) - 2))

const deliverables = computed(() =>
  props.prestation
    ? [
        {
          title: '1. Vidéo sur place',
          days: UGC_PRESTATION_ON_SITE_DAYS,
          delay: `${UGC_PRESTATION_ON_SITE_DAYS}\u00A0jours après votre passage`,
          ring: `Délai de la vidéo sur place\u00A0: ${UGC_PRESTATION_ON_SITE_DAYS} jours, non démarré`,
        },
        {
          title: '2. Vidéo Avis',
          days: UGC_PRESTATION_AVIS_DAYS,
          delay: `${UGC_PRESTATION_AVIS_DAYS}\u00A0jours après la validation de la première`,
          ring: `Délai de la vidéo Avis\u00A0: ${UGC_PRESTATION_AVIS_DAYS} jours, non démarré`,
        },
      ]
    : [
        { title: '1. Vidéo Unboxing', days: 7, delay: 'à livrer sous 7 jours', ring: 'Chrono Unboxing : 7 jours, non démarré' },
        { title: '2. Vidéo Avis', days: 14, delay: 'à livrer sous 14 jours', ring: 'Chrono Avis : 14 jours, non démarré' },
      ],
)

const extraText = computed(() => {
  const plural = extraVideos.value > 1 ? 's' : ''
  return `+ ${extraVideos.value} vidéo${plural} supplémentaire${plural}${
    props.prestation ? '\u00A0: détails dans le brief du Producteur' : ' — détails dans le brief du producteur'
  }`
})
</script>

<template>
  <div class="rounded-lg border border-primary/15 bg-primary/[0.03] p-3" data-testid="ugc-deliverables-preview">
    <p class="mb-2 text-[10px] font-bold uppercase tracking-widest text-primary">
      {{ prestation ? 'Livrables' : 'Livrables — chronos déclenchés à la réception du produit' }}
    </p>
    <div class="flex flex-col gap-2 sm:flex-row">
      <div
        v-for="deliverable in deliverables"
        :key="deliverable.title"
        class="flex flex-1 items-center gap-2.5 rounded-md border border-gray-200 bg-white p-2.5"
      >
        <ChronoRing :progress="0" :size="36" :stroke="4" :label="String(deliverable.days)" :aria-label="deliverable.ring" />
        <p class="text-xs leading-tight text-gray-700">
          <span class="font-semibold">{{ deliverable.title }}</span><br />
          <span class="text-gray-500">{{ deliverable.delay }}</span>
        </p>
      </div>
    </div>
    <p v-if="extraVideos > 0" class="mt-2 text-xs text-gray-600" data-testid="ugc-extra-videos">{{ extraText }}</p>
  </div>
</template>
