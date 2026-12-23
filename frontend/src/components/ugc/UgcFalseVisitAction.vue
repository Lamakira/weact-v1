<script setup lang="ts">
import { computed, useId } from 'vue'
import { ShieldAlert } from 'lucide-vue-next'
import { formatBusinessShortDateTime } from '@/lib/dates'
import { UGC_DISPUTE_ALREADY_OPEN, UGC_DISPUTE_ALREADY_OPEN_TEXT, type UgcDisputePrestationRight } from './ugcDispute'

/**
 * « Signaler » une fausse confirmation de passage, côté Producteur, sous 72 h : carte du passage d'un booking
 * (#321, maquette P3) et carte d'une place de mission (#340), où il reste visible quand le passage est replié.
 * Le droit vient de l'API ; sans lui, rien n'est affiché.
 */
const props = withDefaults(defineProps<{
  right?: UgcDisputePrestationRight | null
  /** « Aïcha » ou « La Face ». */
  who: string
  /** Les photos du passage sont affichées juste au-dessus. */
  photosShown?: boolean
  /** Prestation à domicile : le Producteur s'est déplacé, pas la Face. */
  atHome?: boolean
}>(), { right: null, photosShown: true, atHome: false })
const emit = defineEmits<{ report: [] }>()

// Une page de mission montre une action par place.
const blockedId = useId()
const question = computed(() => {
  const photos = props.photosShown ? 'ces photos' : 'les photos du passage'
  return props.atHome
    ? `Le passage n’a pas eu lieu, ou ${photos} ne viennent pas de votre prestation\u00A0?`
    : `${props.who} n’est pas venue, ou ${photos} ne viennent pas de chez vous\u00A0?`
})
</script>

<template>
  <div
    v-if="right?.allowed || right?.blocked_reason === UGC_DISPUTE_ALREADY_OPEN"
    class="border-t border-gray-100 pt-4"
    data-testid="ugc-false-visit-zone"
  >
    <p class="text-sm leading-5 text-pretty text-gray-700">
      {{ question }}
      <template v-if="right.deadline_at">
        Vous pouvez le signaler jusqu’au
        <strong class="font-semibold text-gray-900">{{ formatBusinessShortDateTime(right.deadline_at) }}</strong>.
      </template>
    </p>
    <button
      type="button"
      class="mt-3 inline-flex min-h-10 items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:text-gray-400 disabled:hover:bg-white max-sm:w-full pointer-coarse:min-h-11"
      :disabled="!right.allowed"
      :aria-describedby="right.allowed ? undefined : blockedId"
      data-testid="ugc-false-visit-btn"
      @click="emit('report')"
    >
      <ShieldAlert class="h-4 w-4" aria-hidden="true" />
      Signaler
    </button>
    <p
      v-if="!right.allowed"
      :id="blockedId"
      class="mt-2 text-[13px] leading-[18px] text-pretty text-gray-600"
      data-testid="ugc-false-visit-blocked"
    >
      {{ UGC_DISPUTE_ALREADY_OPEN_TEXT }}
    </p>
  </div>
</template>
