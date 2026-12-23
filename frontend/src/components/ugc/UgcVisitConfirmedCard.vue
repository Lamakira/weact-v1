<script setup lang="ts">
import { computed, useId } from 'vue'
import { ShieldAlert } from 'lucide-vue-next'
import { formatBusinessDateTime, formatBusinessShortDateTime } from '@/lib/dates'
import StatusPill from './StatusPill.vue'
import ProductPhotoGallery from './ProductPhotoGallery.vue'
import { UGC_PRESTATION_AVIS_DAYS, tunnelStatusToPillKind, type Shipment } from './ugc'
import { UGC_DISPUTE_ALREADY_OPEN, UGC_DISPUTE_ALREADY_OPEN_TEXT, type UgcDisputePrestationRight } from './ugcDispute'

/**
 * Passage confirmé, côté Producteur, sur un booking (#320, maquette P3) ou une place de mission (#336, R3) : quand la Face est passée, ses photos et les
 * échéances des vidéos. Le Producteur ne voit jamais la réponse de la Face à la question de valeur.
 * Les dates viennent du serveur. Sous 72 h, il peut signaler une fausse confirmation (#321).
 */
const props = withDefaults(defineProps<{
  shipment: Shipment
  /** « Aïcha » ; null : « La Face ». */
  faceName: string | null
  prestationName: string | null
  /** Deal clos hors litige : ce libellé, neutre, remplace l'état du tunnel. */
  closedLabel?: string | null
  /** Droit de signaler une fausse confirmation de passage (#321), tel que l'API le donne. */
  falseVisit?: UgcDisputePrestationRight | null
  /** Nature du deal, après le nom de la prestation. */
  dealLabel?: string
  /** Posée dans une carte qui a déjà son cadre (place de mission) : ni bordure ni marge. */
  embedded?: boolean
  /** La carte qui la porte affiche déjà l'état du deal : ne pas l'écrire deux fois. */
  hideStatus?: boolean
}>(), { closedLabel: null, falseVisit: null, dealLabel: 'Booking prestation', embedded: false, hideStatus: false })

// Une page de mission montre une carte par place : le titre de chacune a son identifiant.
const titleId = useId()

const emit = defineEmits<{ 'report-false-visit': [] }>()

/** Un autre litige est ouvert : le bouton reste là, grisé, avec la raison dessous. */
const isFalseVisitBlocked = computed(() => props.falseVisit?.blocked_reason === UGC_DISPUTE_ALREADY_OPEN)
const showFalseVisit = computed(() => !props.closedLabel && (props.falseVisit?.allowed === true || isFalseVisitBlocked.value))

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

const avisLine = computed(() => {
  if (props.shipment.tunnel_status === 'avis_in_review') return 'Envoyé, à valider'
  return props.shipment.avis_deadline_at
    ? `Avant le ${formatBusinessDateTime(props.shipment.avis_deadline_at, 'long')}`
    : `${UGC_PRESTATION_AVIS_DAYS}\u00A0jours après la validation de la vidéo sur place`
})
</script>

<template>
  <section
    v-if="shipment.recu_le"
    class="flex min-w-0 flex-col gap-4"
    :class="{ 'rounded-xl border border-gray-200 bg-white p-5': !embedded }"
    :aria-labelledby="titleId"
    data-testid="ugc-visit-confirmed-card"
  >
    <div class="flex min-w-0 items-start gap-3" :class="{ 'flex-wrap': embedded }">
      <div class="flex min-w-0 flex-col gap-0.5" :class="embedded ? 'flex-[1_1_180px]' : 'flex-1'">
        <component :is="embedded ? 'h4' : 'h2'" :id="titleId" class="text-[15px] font-semibold leading-5 text-gray-900">
          {{ who }} a confirmé son passage le {{ formatBusinessDateTime(shipment.recu_le, 'long') }}
        </component>
        <p class="text-sm leading-5 text-pretty text-gray-500">
          <template v-if="prestationName">{{ prestationName }} · </template>{{ dealLabel }}
        </p>
      </div>
      <StatusPill v-if="!hideStatus" class="shrink-0" :kind="pillKind">{{ closedLabel || shipment.tunnel_status_label }}</StatusPill>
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

    <!-- Maquette P3 : fausse confirmation de passage, sous 72 h -->
    <div v-if="showFalseVisit" class="border-t border-gray-100 pt-4" data-testid="ugc-false-visit-zone">
      <p class="text-sm leading-5 text-pretty text-gray-700">
        {{ who }} n’est pas venue, ou ces photos ne viennent pas de chez vous&nbsp;?
        <template v-if="falseVisit?.deadline_at">
          Vous pouvez le signaler jusqu’au
          <strong class="font-semibold text-gray-900">{{ formatBusinessShortDateTime(falseVisit.deadline_at) }}</strong>.
        </template>
      </p>
      <button
        type="button"
        class="mt-3 inline-flex min-h-10 items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:text-gray-400 disabled:hover:bg-white max-sm:w-full pointer-coarse:min-h-11"
        :disabled="isFalseVisitBlocked"
        :aria-describedby="isFalseVisitBlocked ? 'ugc-false-visit-blocked' : undefined"
        data-testid="ugc-false-visit-btn"
        @click="emit('report-false-visit')"
      >
        <ShieldAlert class="h-4 w-4" aria-hidden="true" />
        Signaler
      </button>
      <p
        v-if="isFalseVisitBlocked"
        id="ugc-false-visit-blocked"
        class="mt-2 text-[13px] leading-[18px] text-pretty text-gray-600"
        data-testid="ugc-false-visit-blocked"
      >
        {{ UGC_DISPUTE_ALREADY_OPEN_TEXT }}
      </p>
    </div>
  </section>
</template>
