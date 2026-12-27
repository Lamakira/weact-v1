<script setup lang="ts">
import { computed } from 'vue'
import { MapPin } from 'lucide-vue-next'
import { UgcPrestationSummary } from '@/components/ugc'
import type { Mission } from '../types'

/**
 * « La prestation » d'une mission UGC, lue avant de confirmer sa place (#334, planche F1) : la ville et le
 * quartier sont publics, l'adresse exacte ne vient qu'avec la place confirmée.
 */
const props = defineProps<{ mission: Mission }>()

const notice = computed(() =>
  props.mission.prestation_location === 'at_face_home'
    ? 'Le Producteur vient chez vous. Vous lui donnez votre adresse et fixez votre créneau dans la conversation.'
    : 'L’adresse exacte vous est donnée quand vous confirmez votre place. Vous fixez ensuite votre créneau avec le Producteur dans la conversation.',
)
</script>

<template>
  <section data-testid="ugc-mission-prestation">
    <h2 class="mb-2.5 text-sm font-semibold text-gray-900">La prestation</h2>
    <UgcPrestationSummary
      owner="mission"
      :name="mission.nom_produit"
      :description="mission.prestation_description ?? null"
      :location-label="mission.prestation_location_label ?? null"
      :place="mission.lieu"
      :starts-on="mission.validity_starts_on ?? null"
      :ends-on="mission.validity_ends_on ?? null"
      :value="mission.valeur_produit"
      :compensation-type="mission.type_compensation"
    />
    <p class="mt-4 flex items-start gap-2.5 rounded-lg border border-gray-200 bg-gray-50 px-3.5 py-3 text-sm leading-5 text-gray-700">
      <MapPin class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
      <span class="min-w-0">{{ notice }}</span>
    </p>
  </section>
</template>
