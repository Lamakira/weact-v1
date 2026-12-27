<script setup lang="ts">
import { computed } from 'vue'
import { Loader2, MapPinCheck } from 'lucide-vue-next'
import { visitOpensText, type PrestationVisitPhase } from './prestationPeriod'
import { UGC_PRESTATION_ON_SITE_DAYS } from './ugc'

/**
 * « Confirmer mon passage » d'une prestation : dans la carte de suivi d'un booking (#320) et dans la carte
 * d'une place de mission (#336). Grisé avec sa raison avant le premier jour ; à ne pas monter une fois la
 * période finie.
 */
const props = defineProps<{
  phase: Extract<PrestationVisitPhase, 'before' | 'open'>
  startsOn?: string | null
  isSubmitting: boolean
  /** Son signalement « prestation non assurée » est ouvert : le passage ne se confirme plus. */
  blocked?: boolean
}>()

const emit = defineEmits<{ confirm: [] }>()

const opensText = computed(() => (props.phase === 'before' && props.startsOn ? visitOpensText(props.startsOn) : null))
const isDisabled = computed(() => props.blocked || props.phase === 'before')
const reasonIds = computed(() =>
  [opensText.value ? 'ugc-visit-phase' : null, props.blocked ? 'ugc-visit-blocked' : null].filter(Boolean).join(' ') || undefined,
)
</script>

<template>
  <div>
    <p
      v-if="opensText"
      id="ugc-visit-phase"
      class="mb-3 text-[13px] leading-[18px] text-pretty text-gray-600"
      data-testid="ugc-visit-phase"
    >
      {{ opensText }}
    </p>
    <p v-else-if="!blocked" class="mb-3 text-[13px] leading-[18px] text-pretty text-gray-600">
      Confirmez une fois la prestation reçue, pendant la période de validité&nbsp;: vous aurez ensuite
      {{ UGC_PRESTATION_ON_SITE_DAYS }}&nbsp;jours pour envoyer la vidéo sur place.
    </p>
    <button
      type="button"
      class="flex min-h-10 w-full items-center justify-center gap-2 rounded-lg bg-weact-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-weact-700 active:bg-weact-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 pointer-coarse:min-h-11"
      :class="isDisabled ? 'disabled:cursor-not-allowed disabled:bg-gray-200 disabled:text-gray-500' : 'disabled:cursor-progress'"
      :disabled="isSubmitting || isDisabled"
      :aria-describedby="reasonIds"
      data-testid="confirm-visit-btn"
      @click="emit('confirm')"
    >
      <Loader2 v-if="isSubmitting" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
      <MapPinCheck v-else class="h-4 w-4" aria-hidden="true" />
      Confirmer mon passage
    </button>
    <p
      v-if="blocked"
      id="ugc-visit-blocked"
      class="mt-2 text-[13px] leading-[18px] text-pretty text-gray-600"
      data-testid="ugc-visit-blocked"
    >
      Votre signalement est ouvert&nbsp;: retirez-le pour confirmer votre passage, ou attendez la décision.
    </p>
  </div>
</template>
