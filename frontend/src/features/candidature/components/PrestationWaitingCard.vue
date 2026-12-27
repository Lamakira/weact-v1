<script setup lang="ts">
import { computed } from 'vue'
import { TriangleAlert } from 'lucide-vue-next'
import PrestationPlaceFacts from '@/components/ugc/PrestationPlaceFacts.vue'
import { formatPrestationDay } from '@/components/ugc/prestationPeriod'
import type { Mission, MissionCandidature } from '@/features/mission/types'
import { absenceText, lateRenounceText, prestationWaiting } from '../utils/prestationPlace'

/**
 * Place prestation confirmée, en attente de passage (#335, maquette F3) : l'adresse exacte, la période et la
 * date de renoncement.
 *
 * Trois emplacements : `visit` (« Confirmer mon passage », #336, puis ce qui suit la fin de la période),
 * `report` (« Signaler une prestation non assurée », #340) et `renounce` (« Renoncer à ma place », #337), ce
 * dernier seulement tant que la Face le peut sans sanction.
 */
const props = defineProps<{
  mission: Mission
  candidature: MissionCandidature
  /** Le Producteur dans une phrase (« Spa Lumière »). */
  producerName: string
  now: Date
}>()

defineSlots<{ visit?: () => unknown; report?: () => unknown; renounce?: () => unknown }>()

const waiting = computed(() => prestationWaiting(props.mission, props.producerName, props.now))
const renounce = computed(() => (waiting.value.isOver ? null : props.candidature.renounce ?? null))
</script>

<template>
  <section
    class="flex min-w-0 flex-col gap-4 rounded-[10px] border border-border bg-card p-4"
    aria-labelledby="prestation-waiting-title"
    data-testid="prestation-waiting-card"
  >
    <div class="flex min-w-0 flex-wrap items-start gap-3">
      <div class="flex min-w-0 flex-[1_1_220px] flex-col gap-0.5">
        <h2 id="prestation-waiting-title" class="text-[15px] leading-5 font-bold text-foreground">{{ waiting.headline }}</h2>
        <p class="text-sm leading-5 text-pretty wrap-anywhere text-muted-foreground">{{ waiting.text }}</p>
      </div>
      <span
        v-if="waiting.until"
        class="inline-flex min-h-6 items-center rounded-full bg-weact/10 px-2 text-xs font-semibold text-weact-700"
        data-testid="prestation-waiting-until"
      >
        {{ waiting.until }}
      </span>
    </div>

    <PrestationPlaceFacts
      :location-label="mission.prestation_location_label"
      :area="mission.lieu"
      :address="candidature.prestation_address"
      :starts-on="mission.validity_starts_on"
      :ends-on="mission.validity_ends_on"
      :value="mission.valeur_produit"
    />

    <slot name="visit" />

    <slot name="report" />

    <div v-if="renounce" class="flex flex-col gap-3" data-testid="prestation-renounce">
      <p v-if="renounce.without_penalty" class="text-sm leading-5 text-pretty text-gray-700">
        {{ mission.prestation_location === 'at_face_home' ? 'Vous n’êtes plus disponible' : 'Vous ne pouvez plus venir' }}&nbsp;? Renoncez sans sanction jusqu’au {{ formatPrestationDay(renounce.until) }}.
      </p>
      <div v-else class="flex items-start gap-2.5 rounded-lg bg-amber-50 px-3.5 py-3 text-sm leading-5 text-amber-900">
        <TriangleAlert class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
        <div class="min-w-0">
          <p class="font-semibold">Vous ne pouvez plus renoncer</p>
          <p class="text-pretty">{{ lateRenounceText(renounce.until, mission.validity_ends_on, absenceText(mission, false)) }}</p>
        </div>
      </div>
      <!-- Trop tard : plus d'action, l'encadré ci-dessus dit pourquoi -->
      <slot v-if="renounce.without_penalty" name="renounce" />
    </div>
  </section>
</template>
