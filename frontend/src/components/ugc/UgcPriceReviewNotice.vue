<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import { TriangleAlert, Upload } from 'lucide-vue-next'
import { formatBusinessLastMoment } from '@/lib/dates'
import { PRICE_REVIEW_LABEL } from './priceReview'

/**
 * Demande UGC sans preuve de prix, vue par le Producteur (#316, maquette P2) : « À vérifier par
 * l'admin » (ajouter une preuve, annuler) ou « Refusée » avec le motif (corriger et renvoyer).
 * Dans une liste, les actions mènent à la page de la demande (`links`) ; sur la page, elles émettent.
 */
const props = withDefaults(
  defineProps<{
    status: 'pending' | 'refused'
    /** Qui ne voit pas encore la demande : « Aïcha ne voit votre demande qu’après. » */
    audience: string
    note?: string | null
    /** Instant où la demande est close sans validation (pending) ou sans renvoi (refused). */
    expiresAt?: string | null
    /** Nom de la demande et sous-titre ; omis sur la page de la demande, où l'en-tête les porte. */
    title?: string | null
    subtitle?: string | null
    canCancel?: boolean
    links?: { addProof: RouteLocationRaw; resubmit: RouteLocationRaw; cancel: RouteLocationRaw } | null
    /** Sans la pastille : la carte qui l'accueille affiche déjà l'état. */
    hidePill?: boolean
  }>(),
  { note: null, expiresAt: null, title: null, subtitle: null, canCancel: true, links: null, hidePill: false },
)

const emit = defineEmits<{
  'add-proof': []
  resubmit: []
  cancel: []
}>()

const isRefused = computed(() => props.status === 'refused')
const expiry = computed(() => (props.expiresAt ? formatBusinessLastMoment(props.expiresAt) : null))

const SECONDARY =
  'inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2'
const GHOST =
  'inline-flex min-h-11 items-center justify-center rounded-lg px-4 text-sm font-semibold text-weact-700 transition-colors hover:bg-weact-50 active:bg-weact-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2'
const PRIMARY =
  'inline-flex min-h-11 items-center justify-center rounded-lg border border-weact-600 bg-weact-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-weact-700 active:bg-weact-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2'
</script>

<template>
  <section
    class="relative z-10 flex min-w-0 flex-col gap-4"
    :aria-label="title ? undefined : PRICE_REVIEW_LABEL[status]"
    data-testid="price-review-notice"
    :data-status="status"
  >
    <div v-if="title || !hidePill" class="flex min-w-0 items-start gap-3">
      <div v-if="title" class="flex min-w-0 flex-1 flex-col gap-0.5">
        <h3 class="text-[15px] font-semibold leading-5 text-gray-900 break-words">{{ title }}</h3>
        <p v-if="subtitle" class="text-sm text-gray-500 text-pretty">{{ subtitle }}</p>
      </div>
      <span
        v-if="!hidePill"
        class="inline-flex h-6 shrink-0 items-center whitespace-nowrap rounded-full px-2 text-xs font-semibold"
        :class="isRefused ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-800'"
        data-testid="price-review-pill"
      >
        {{ PRICE_REVIEW_LABEL[status] }}
      </span>
    </div>

    <template v-if="isRefused">
      <div
        v-if="note"
        class="flex items-start gap-2.5 rounded-lg border border-red-200 bg-red-50 px-3.5 py-3 text-sm text-red-800"
        data-testid="price-review-note"
      >
        <TriangleAlert class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
        <div class="min-w-0 break-words">
          <strong class="mb-0.5 block font-semibold">Motif de l’administrateur</strong>
          «&nbsp;{{ note }}&nbsp;»
        </div>
      </div>
      <p class="text-sm text-gray-700 text-pretty">Corrigez la valeur ou ajoutez une preuve de prix, puis renvoyez la demande.</p>
      <p v-if="expiry" class="text-sm text-gray-700 text-pretty" data-testid="price-review-expiry">
        À renvoyer jusqu’au <strong class="font-semibold text-gray-900">{{ expiry }}</strong>. Ensuite, la demande sera close et ne pourra plus être corrigée.
      </p>
      <div class="flex min-w-0 flex-wrap gap-2">
        <RouterLink v-if="links" :to="links.resubmit" :class="PRIMARY" data-testid="price-review-resubmit">Corriger et renvoyer</RouterLink>
        <button v-else type="button" :class="PRIMARY" data-testid="price-review-resubmit" @click="emit('resubmit')">Corriger et renvoyer</button>
      </div>
    </template>

    <template v-else>
      <p class="text-sm text-gray-700 text-pretty" data-testid="price-review-text">
        Vous n’avez pas joint de preuve de prix. Un administrateur vérifie la valeur déclarée, en général sous 24&nbsp;h. {{ audience }}
      </p>
      <p v-if="expiry" class="text-sm text-gray-700 text-pretty" data-testid="price-review-expiry">
        La demande reste ouverte jusqu’au <strong class="font-semibold text-gray-900">{{ expiry }}</strong>. Sans validation d’ici là, elle sera close.
      </p>
      <div class="flex min-w-0 flex-wrap gap-2">
        <RouterLink v-if="links" :to="links.addProof" :class="SECONDARY" data-testid="price-review-add-proof">
          <Upload class="h-4 w-4 shrink-0" aria-hidden="true" />Ajouter une preuve de prix
        </RouterLink>
        <button v-else type="button" :class="SECONDARY" data-testid="price-review-add-proof" @click="emit('add-proof')">
          <Upload class="h-4 w-4 shrink-0" aria-hidden="true" />Ajouter une preuve de prix
        </button>
        <template v-if="canCancel">
          <RouterLink v-if="links" :to="links.cancel" :class="GHOST" data-testid="price-review-cancel">Annuler la demande</RouterLink>
          <button v-else type="button" :class="GHOST" data-testid="price-review-cancel" @click="emit('cancel')">Annuler la demande</button>
        </template>
      </div>
    </template>
  </section>
</template>
