<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { Check, Clock, Info } from 'lucide-vue-next'
import { businessTodayIso, formatBusinessDay } from '@/lib/dates'
import { otherParty } from './ugcDisputeText'
import { formatPrestationDay } from './prestationPeriod'

/**
 * Place d'une mission prestation close faute de passage (#338, maquette F5) : pourquoi la Face est suspendue,
 * jusqu'à quand, et ce qui continue. Les dates sont celles du Bénin.
 */
const props = defineProps<{
  /** Vide si le Producteur n'a pas de nom affichable. */
  producerName: string
  /** Prestation à domicile : c'est le Producteur qui passe. */
  atHome?: boolean
  /** Dernier jour de la période, `AAAA-MM-JJ`. */
  validityEndsOn: string
  suspendedAt: string
  reactivationDeadline: string
}>()

const DAY_MS = 24 * 60 * 60 * 1000

const days = computed(() =>
  Math.round((new Date(props.reactivationDeadline).getTime() - new Date(props.suspendedAt).getTime()) / DAY_MS),
)
const visit = computed(() => {
  const producer = otherParty({ role: 'face', otherName: props.producerName || null })
  return props.atHome ? `le passage ${producer.of}` : `de passage chez ${producer.inline}`
})
const liftDay = computed(() => formatPrestationDay(businessTodayIso(new Date(props.reactivationDeadline))))
const points = computed(() => [
  { icon: Info, text: 'Vos candidatures UGC en attente sont retirées.' },
  { icon: Clock, text: `La suspension se lève toute seule le ${liftDay.value}.` },
  { icon: Check, text: 'Vos bookings et vos autres missions continuent normalement.' },
])
</script>

<template>
  <section
    class="flex min-w-0 flex-col gap-4 rounded-[10px] border border-border bg-card p-4"
    aria-labelledby="ugc-place-absence-title"
    data-testid="ugc-place-absence"
  >
    <div class="flex min-w-0 flex-wrap items-start gap-3">
      <div class="flex min-w-0 flex-[1_1_220px] flex-col gap-0.5">
        <h2 id="ugc-place-absence-title" class="text-[15px] leading-5 font-bold text-balance text-foreground">
          Votre accès aux missions UGC est suspendu
        </h2>
        <p class="text-sm leading-5 text-muted-foreground">Jusqu’au {{ formatBusinessDay(reactivationDeadline) }}</p>
      </div>
      <span class="inline-flex min-h-6 items-center rounded-full bg-red-100 px-2 text-xs font-semibold whitespace-nowrap text-red-800">
        Suspendu {{ days }}&nbsp;jours
      </span>
    </div>

    <p class="text-sm leading-5 text-pretty wrap-anywhere text-gray-700">
      Vous n’avez pas confirmé {{ visit }} avant le {{ formatPrestationDay(validityEndsOn) }}, fin de la période de validité. Votre place est fermée.
    </p>

    <ul class="flex flex-col gap-2 text-sm leading-5 text-gray-700">
      <li v-for="point in points" :key="point.text" class="flex items-start gap-2.5">
        <component :is="point.icon" class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
        <span class="min-w-0">{{ point.text }}</span>
      </li>
    </ul>

    <RouterLink
      :to="{ name: 'face-candidatures' }"
      class="inline-flex min-h-11 w-full items-center justify-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#198496] focus-visible:ring-offset-2 sm:w-auto sm:self-start"
      data-testid="ugc-place-absence-missions"
    >
      Voir mes missions
    </RouterLink>
  </section>
</template>
