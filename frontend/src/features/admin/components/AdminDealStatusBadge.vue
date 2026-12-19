<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { isHeldForPriceReview, PRICE_REVIEW_LABEL, type PriceReviewStatus } from '@/components/ugc/priceReview'

/**
 * Statut d'un booking ou d'une mission pour l'admin. Une demande UGC retenue par la vérification du prix
 * (#316) se lit « À vérifier » ou « Refusée » : son statut stocké dirait seulement « En attente ».
 */
const props = defineProps<{
  deal: { status: string; status_label: string; price_review_status?: PriceReviewStatus | null }
  /** Couleurs du statut stocké. */
  statusClass: string
  /** Fiche : « À vérifier » mène aux demandes à vérifier. Sans effet dans une ligne de liste, déjà cliquable. */
  linked?: boolean
}>()

// Une demande refusée puis annulée garde `refused` : son statut d'annulation compte davantage.
const WAITING_STATUSES = ['pending', 'draft', 'pending_payment']
const review = computed(() =>
  isHeldForPriceReview(props.deal) && WAITING_STATUSES.includes(props.deal.status) ? props.deal.price_review_status : null,
)
const reviewClass = computed(() => (review.value === 'refused' ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-800'))
const baseClass = computed(() => [
  'inline-flex shrink-0 items-center rounded-full font-medium',
  props.linked ? 'px-3 py-1 text-sm' : 'px-2.5 py-0.5 text-xs',
])
</script>

<template>
  <RouterLink
    v-if="linked && review === 'pending'"
    :to="{ name: 'admin-ugc-price-reviews' }"
    :class="[baseClass, reviewClass, 'underline underline-offset-2 hover:bg-amber-200 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2']"
    data-testid="admin-price-review-badge"
  >À vérifier</RouterLink>
  <span v-else-if="review" :class="[baseClass, reviewClass]" data-testid="admin-price-review-badge">
    {{ review === 'pending' ? 'À vérifier' : PRICE_REVIEW_LABEL.refused }}
  </span>
  <span v-else :class="[baseClass, statusClass]">{{ deal.status_label }}</span>
</template>
