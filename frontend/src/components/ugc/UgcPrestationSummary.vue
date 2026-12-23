<script setup lang="ts">
import { computed } from 'vue'
import { Calendar, Camera, Clock } from 'lucide-vue-next'
import { formatMoney } from '@/utils/money'
import { formatPrestationPeriod, formatPrestationPeriodWithYear } from './prestationPeriod'
import { UGC_PRESTATION_ON_SITE_DAYS } from './ugc'

/**
 * Booking prestation (#319, maquette F1) : ce que la Face reçoit, où, quand et pour quelle valeur,
 * lu avant d'accepter et ensuite. Le bloc « Si vous acceptez » n'est montré qu'à la Face qui
 * doit encore répondre. Les preuves de prix arrivent par le slot `proofs`.
 *
 * `owner="mission"` (#334) : la page dit déjà la formule et le Producteur ; restent le nom, la description,
 * le lieu, la période avec son année et la valeur.
 */
const props = withDefaults(
  defineProps<{
    name: string | null
    /** Nom de l'autre partie, pour la ligne sous le titre et le bloc « Si vous acceptez ». */
    counterpartName?: string | null
    description: string | null
    locationLabel: string | null
    /** Ville et quartier publics d'une mission. */
    place?: string | null
    /** Adresse exacte : absente tant que l'API ne la donne pas. */
    address?: string | null
    startsOn: string | null
    endsOn: string | null
    value: number | null
    /** `'hybrid'` = UGC payant ; tout autre valeur = UGC prestation seule. */
    compensationType: string | null
    videoCount?: number | null
    showAcceptNotice?: boolean
    owner?: 'booking' | 'mission'
  }>(),
  { counterpartName: null, place: null, address: null, videoCount: null, showAcceptNotice: false, owner: 'booking' },
)

const location = computed(() => [props.locationLabel, props.place, props.address].filter(Boolean).join(' · '))
const isMission = computed(() => props.owner === 'mission')
const period = computed(() => {
  if (!props.startsOn || !props.endsOn) return ''
  return (isMission.value ? formatPrestationPeriodWithYear : formatPrestationPeriod)(props.startsOn, props.endsOn)
})
const isPaid = computed(() => props.compensationType === 'hybrid')
const videos = computed(() =>
  isPaid.value && props.videoCount ? `${props.videoCount} vidéos` : 'Une vidéo sur place, puis un avis',
)
const subtitle = computed(() => [props.counterpartName, 'Booking prestation'].filter(Boolean).join(' · '))
const counterpart = computed(() => props.counterpartName || 'le Producteur')
</script>

<template>
  <section class="flex min-w-0 flex-col gap-4" data-testid="ugc-prestation-summary">
    <h3 v-if="isMission" class="text-sm font-semibold break-words text-gray-900">{{ name }}</h3>
    <div v-else class="flex min-w-0 items-start gap-3">
      <div class="flex min-w-0 flex-1 flex-col gap-0.5">
        <h3 class="text-[15px] leading-5 font-semibold break-words text-gray-900">{{ name }}</h3>
        <p class="text-sm text-gray-500">{{ subtitle }}</p>
      </div>
      <span class="inline-flex h-6 shrink-0 items-center rounded-full bg-weact/10 px-2 text-xs font-semibold text-weact-700">
        Prestation
      </span>
    </div>

    <p v-if="description" class="text-sm leading-5 break-words whitespace-pre-line text-gray-700" data-testid="prestation-description">
      {{ description }}
    </p>

    <dl v-if="isMission" class="grid grid-cols-[repeat(auto-fit,minmax(150px,1fr))] gap-3 text-sm leading-5">
      <div class="min-w-0 rounded-xl bg-gray-50 p-3">
        <dt class="text-xs text-gray-500">Lieu</dt>
        <dd class="font-semibold break-words text-gray-900" data-testid="prestation-location">{{ location }}</dd>
      </div>
      <div v-if="period" class="min-w-0 rounded-xl bg-gray-50 p-3">
        <dt class="text-xs text-gray-500">Période de validité</dt>
        <dd class="font-semibold text-gray-900" data-testid="prestation-period">{{ period }}</dd>
      </div>
      <div class="min-w-0 rounded-xl bg-gray-50 p-3">
        <dt class="text-xs text-gray-500">Valeur</dt>
        <dd class="font-semibold tabular-nums text-gray-900">{{ formatMoney(value ?? 0) }}</dd>
      </div>
    </dl>
    <div v-else class="rounded-lg bg-gray-50 px-3.5 py-3">
      <dl class="flex flex-col gap-2 text-sm leading-5">
        <div class="flex justify-between gap-4">
          <dt class="shrink-0 text-gray-500">Lieu</dt>
          <dd class="min-w-0 text-right font-medium break-words text-gray-900" data-testid="prestation-location">{{ location }}</dd>
        </div>
        <div v-if="period" class="flex justify-between gap-4">
          <dt class="shrink-0 text-gray-500">Période</dt>
          <dd class="min-w-0 text-right font-medium text-gray-900" data-testid="prestation-period">{{ period }}</dd>
        </div>
        <div class="flex justify-between gap-4">
          <dt class="shrink-0 text-gray-500">Valeur</dt>
          <dd class="min-w-0 text-right font-medium tabular-nums text-gray-900">{{ formatMoney(value ?? 0) }}</dd>
        </div>
        <div class="flex justify-between gap-4">
          <dt class="shrink-0 text-gray-500">Formule</dt>
          <dd class="min-w-0 text-right font-medium text-gray-900">{{ isPaid ? 'UGC payant' : 'UGC prestation seule' }}</dd>
        </div>
        <div class="flex justify-between gap-4">
          <dt class="shrink-0 text-gray-500">Vidéos</dt>
          <dd class="min-w-0 text-right font-medium text-gray-900">{{ videos }}</dd>
        </div>
      </dl>
    </div>

    <slot name="proofs" />

    <div v-if="showAcceptNotice" class="flex flex-col gap-2" data-testid="prestation-accept-notice">
      <p class="text-sm font-semibold text-gray-900">Si vous acceptez</p>
      <ul class="flex flex-col gap-2 text-sm leading-5 text-gray-700">
        <li class="flex items-start gap-2.5">
          <Calendar class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
          <span class="min-w-0">Vous fixez le créneau avec {{ counterpart }} dans la conversation, ouverte dès que vous acceptez.</span>
        </li>
        <li class="flex items-start gap-2.5">
          <Camera class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
          <span class="min-w-0">Sur place, vous confirmez votre passage avec 1 ou 2 photos.</span>
        </li>
        <li class="flex items-start gap-2.5">
          <Clock class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
          <span class="min-w-0">Vous avez ensuite {{ UGC_PRESTATION_ON_SITE_DAYS }}&nbsp;jours pour livrer la vidéo sur place.</span>
        </li>
      </ul>
    </div>
  </section>
</template>
