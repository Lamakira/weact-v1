<script setup lang="ts">
import { computed } from 'vue'
import { Camera, Clock, Info, MapPin, TriangleAlert } from 'lucide-vue-next'
import PrestationPlaceFacts from '@/components/ugc/PrestationPlaceFacts.vue'
import { UGC_PRESTATION_ON_SITE_DAYS } from '@/components/ugc/ugc'
import { UGC_SUSPENDED_FOR, formatPrestationDay } from '@/components/ugc/prestationPeriod'
import { formatBusinessShortDateTime } from '@/lib/dates'
import type { Mission, MissionCandidature } from '@/features/mission/types'
import { absenceText, lateRenounceText, prestationConfirmText } from '../utils/prestationPlace'

/**
 * Face retenue sur une mission prestation (#335, maquette F2) : ce qu'elle lit AVANT de confirmer sa place,
 * dont la date jusqu'à laquelle renoncer sans sanction, ou l'avertissement quand cette date est passée.
 * Le bouton de confirmation reste l'action principale de la page (FaceMissionHub).
 */
const props = defineProps<{
  mission: Mission
  candidature: MissionCandidature
}>()

const isOnSite = computed(() => props.mission.prestation_location !== 'at_face_home')
const renounce = computed(() => props.candidature.renounce ?? null)
const isLate = computed(() => renounce.value?.without_penalty === false)
const deadline = computed(() =>
  props.candidature.reconfirm_deadline ? `Avant le ${formatBusinessShortDateTime(props.candidature.reconfirm_deadline)}` : null,
)
</script>

<template>
  <section
    class="flex min-w-0 flex-col gap-4 rounded-[10px] border border-border bg-card p-4"
    aria-labelledby="prestation-confirm-title"
    data-testid="prestation-confirm-card"
  >
    <div class="flex min-w-0 flex-wrap items-start gap-3">
      <div class="flex min-w-0 flex-[1_1_220px] flex-col gap-0.5">
        <h2 id="prestation-confirm-title" class="text-[15px] leading-5 font-bold text-foreground">Votre candidature est acceptée</h2>
        <p class="text-sm leading-5 text-pretty text-muted-foreground">{{ prestationConfirmText(mission, candidature) }}</p>
      </div>
      <span
        v-if="deadline"
        class="inline-flex min-h-6 items-center rounded-full bg-amber-100 px-2 text-xs font-semibold text-amber-800"
        data-testid="prestation-confirm-deadline"
      >
        {{ deadline }}
      </span>
    </div>

    <PrestationPlaceFacts
      :location-label="mission.prestation_location_label"
      :area="mission.lieu"
      :starts-on="mission.validity_starts_on"
      :ends-on="mission.validity_ends_on"
      :value="mission.valeur_produit"
    />

    <ul class="flex flex-col gap-2 text-sm leading-5 text-gray-700">
      <li class="flex items-start gap-2.5">
        <MapPin class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
        <span v-if="isOnSite" class="min-w-0">Dès votre confirmation, vous voyez l’adresse exacte. Fixez votre créneau dans la conversation.</span>
        <span v-else class="min-w-0">Le Producteur vient chez vous. Vous lui donnez votre adresse et fixez votre créneau dans la conversation.</span>
      </li>
      <li class="flex items-start gap-2.5">
        <Camera class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
        <span class="min-w-0">{{ isOnSite ? 'Sur place' : 'Le jour venu' }}, vous confirmez votre passage avec 1 ou 2&nbsp;photos.</span>
      </li>
      <li class="flex items-start gap-2.5">
        <Clock class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
        <span class="min-w-0">Vous avez ensuite {{ UGC_PRESTATION_ON_SITE_DAYS }}&nbsp;jours pour livrer la vidéo sur place.</span>
      </li>
    </ul>

    <div
      v-if="renounce && isLate"
      class="flex items-start gap-2.5 rounded-lg bg-amber-50 px-3.5 py-3 text-sm leading-5 text-amber-900"
      data-testid="prestation-renounce-late"
    >
      <TriangleAlert class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
      <div class="min-w-0">
        <p class="font-semibold">Plus de renoncement sans sanction</p>
        <p class="text-pretty">{{ lateRenounceText(renounce.until, mission.validity_ends_on, absenceText(mission, true)) }}</p>
      </div>
    </div>
    <div
      v-else-if="renounce"
      class="flex items-start gap-2.5 rounded-lg bg-gray-50 px-3.5 py-3 text-sm leading-5 text-gray-700"
      data-testid="prestation-renounce-until"
    >
      <Info class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
      <p class="min-w-0 text-pretty">
        Vous pouvez renoncer sans sanction jusqu’au {{ formatPrestationDay(renounce.until) }}. Après cette date, {{ isOnSite ? 'ne pas venir est une absence' : 'un passage non confirmé est une absence' }}&nbsp;: votre accès aux missions UGC est {{ UGC_SUSPENDED_FOR }}.
      </p>
    </div>
  </section>
</template>
