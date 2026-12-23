<script setup lang="ts">
import { formatMoney } from '@/utils/money'
import { computed } from 'vue'
import { Calendar, Package, Users, Wallet } from 'lucide-vue-next'
import RStatusDot from '@/components/regie/RStatusDot.vue'
import { missionDisplayStatusDot } from '@/components/regie/statusTone'
import type { SortingState } from '@tanstack/vue-table'
import DataTable from '@/components/data-table/DataTable.vue'
import type { DataTableColumn } from '@/components/data-table/dataTableFeatures'
import { isPrestationMission, type Mission } from '../types'
import { getMissionActionState } from '../composables/missionActionState'
import MissionRowActions from './MissionRowActions.vue'
import { RouterLink } from 'vue-router'
import UgcPriceReviewNotice from '@/components/ugc/UgcPriceReviewNotice.vue'
import { isHeldForPriceReview, PRICE_REVIEW_INTENT_QUERY, type PriceReviewIntent } from '@/components/ugc/priceReview'

withDefaults(
  defineProps<{
    missions: Mission[]
    emailVerified?: boolean
    sorting: SortingState
    page: number
    pageSize: number
    total: number
    lastPage: number
    loading?: boolean
    error?: string | null
    /** table from md, cards below (decided by the page). */
    view?: 'table' | 'cards'
  }>(),
  { emailVerified: true, loading: false, error: null, view: 'table' },
)

const emit = defineEmits<{
  'update:sorting': [sorting: SortingState]
  'page-change': [page: number]
  'page-size-change': [pageSize: number]
  retry: []
  open: [id: string]
  edit: [id: string]
  delete: [id: string]
  close: [id: string]
  reopen: [id: string]
  complete: [id: string]
  viewCandidatures: [id: string]
  viewAttendance: [id: string]
  payCommission: [id: string]
}>()

defineSlots<{ empty?: () => unknown }>()

function isUgc(mission: Mission): boolean {
  return getMissionActionState(mission, true).isUgc
}

function plural(n: number, word: string): string {
  return `${n} ${word}${n > 1 ? 's' : ''}`
}

/** « 1 / 3 » : candidatures reçues / Faces voulues (juste le nombre si les Faces voulues manquent). */
function candidaturesText(m: Mission): string {
  const count = m.candidatures_count ?? 0
  return m.nombre_faces_voulu ? `${count} / ${m.nombre_faces_voulu}` : String(count)
}

function candidaturesAriaLabel(m: Mission): string {
  const count = m.candidatures_count ?? 0
  return m.nombre_faces_voulu
    ? `${plural(count, 'candidature')}, ${plural(m.nombre_faces_voulu, 'Face')} voulue${m.nombre_faces_voulu > 1 ? 's' : ''}`
    : plural(count, 'candidature')
}

/** « Produit : coffret · 2 vidéos », « Prestation : soin · 2 vidéos » d'une mission UGC (à la place du tournage), sans segment vide. */
function ugcSummary(m: Mission): string {
  const parts: string[] = []
  if (m.nom_produit) parts.push(`${isPrestationMission(m) ? 'Prestation' : 'Produit'} : ${m.nom_produit}`)
  if (m.nombre_videos) parts.push(plural(m.nombre_videos, 'vidéo'))
  return parts.length > 0 ? parts.join(' · ') : 'UGC'
}

/** Budget affiché ; « Produit seul » ou « UGC prestation seule » pour une mission UGC sans argent. */
function budgetText(m: Mission): string {
  if (isUgc(m) && !(m.budget > 0)) return isPrestationMission(m) ? 'UGC prestation seule' : 'Produit seul'
  return formatMoney(m.budget)
}

function formatDate(value: string | null | undefined): string {
  if (!value) return '—'
  return new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short', year: 'numeric' }).format(
    new Date(value),
  )
}

const columns = computed<DataTableColumn<Mission>[]>(() => [
  { id: 'titre', accessorFn: (m) => m.titre, header: 'Mission', enableSorting: false },
  { id: 'status', accessorFn: (m) => m.status, header: 'Statut', enableSorting: true },
  {
    id: 'date_limite_candidature',
    accessorFn: (m) => m.date_limite_candidature,
    header: 'Limite candidature',
    enableSorting: true,
  },
  { id: 'date_tournage', accessorFn: (m) => m.date_tournage, header: 'Tournage', enableSorting: true },
  {
    id: 'candidatures_count',
    accessorFn: (m) => m.candidatures_count ?? 0,
    header: 'Candidatures',
    enableSorting: true,
  },
  { id: 'budget', accessorFn: (m) => m.budget, header: 'Budget', enableSorting: false, meta: { class: 'text-right' } },
  {
    id: 'created_at',
    accessorFn: (m) => m.created_at,
    header: 'Créée le',
    enableSorting: true,
    meta: { class: 'hidden 2xl:table-cell' },
  },
  { id: 'actions', header: 'Actions', enableSorting: false, meta: { sticky: 'right' } },
])

// Lot C4 : toute ligne / carte ouvre la page détail de la mission (les contrôles internes gèrent leur propre clic).
function onRowClick(mission: Mission): void {
  emit('open', mission.id)
}

/** Mission UGC sans preuve de prix retenue par l'admin (#316) : ses actions s'ouvrent sur la page de la mission. */
function priceReview(mission: Mission): 'pending' | 'refused' | null {
  return isUgc(mission) && isHeldForPriceReview(mission) ? mission.price_review_status : null
}

function priceReviewLink(mission: Mission, intent: PriceReviewIntent) {
  return { name: 'producer-mission-detail', params: { id: mission.id }, query: { [PRICE_REVIEW_INTENT_QUERY]: intent } }
}

function priceReviewLinks(mission: Mission) {
  return {
    addProof: priceReviewLink(mission, 'add-proof'),
    resubmit: priceReviewLink(mission, 'resubmit'),
    cancel: priceReviewLink(mission, 'cancel'),
  }
}

function onCardClick(event: MouseEvent, mission: Mission): void {
  if ((event.target as HTMLElement).closest('a, button, input, select, textarea, label')) return
  emit('open', mission.id)
}
</script>

<template>
  <DataTable
    :columns="columns"
    :data="missions"
    :row-id="(m: Mission) => m.id"
    :sorting="sorting"
    :page="page"
    :page-size="pageSize"
    :total="total"
    :last-page="lastPage"
    :loading="loading"
    :error="error"
    :view="view"
    caption="Liste de vos missions"
    error-hint="Impossible de charger vos missions pour le moment."
    :row-clickable="true"
    @update:sorting="emit('update:sorting', $event)"
    @page-change="emit('page-change', $event)"
    @page-size-change="emit('page-size-change', $event)"
    @retry="emit('retry')"
    @row-click="onRowClick"
  >
    <template #empty><slot name="empty" /></template>

    <template #cell-titre="{ row }">
      <div class="min-w-0 max-w-[18rem]">
        <p class="truncate font-semibold text-foreground">{{ row.titre }}</p>
        <span class="mt-1 inline-block rounded-full px-2 py-0.5 text-[11px] font-medium text-ink-2 ring-1 ring-line">
          {{ isUgc(row) ? 'UGC' : row.type_mission_label }}
        </span>
      </div>
    </template>

    <template #cell-status="{ row }">
      <RStatusDot v-bind="missionDisplayStatusDot(row)" class="text-[13px] text-ink" />
    </template>

    <template #cell-date_limite_candidature="{ row }">
      <span class="text-muted-foreground">{{ formatDate(row.date_limite_candidature) }}</span>
    </template>

    <template #cell-date_tournage="{ row }">
      <!-- Pas de tournage pour une mission UGC : on affiche le produit et le nombre de vidéos. -->
      <span class="text-muted-foreground">{{ isUgc(row) ? ugcSummary(row) : formatDate(row.date_tournage) }}</span>
    </template>

    <template #cell-candidatures_count="{ row }">
      <span class="text-ink" :aria-label="candidaturesAriaLabel(row)">{{ candidaturesText(row) }}</span>
    </template>

    <template #cell-budget="{ row }">
      <span class="block text-right font-semibold tabular-nums text-foreground" data-testid="mission-table-budget">{{ budgetText(row) }}</span>
    </template>

    <template #cell-created_at="{ row }">
      <span class="text-muted-foreground">{{ formatDate(row.created_at) }}</span>
    </template>

    <template #cell-actions="{ row }">
      <!-- Mission retenue par l'admin (#316) : son action mène à la page ; le menu garde « Supprimer ». -->
      <RouterLink
        v-if="priceReview(row)"
        :to="priceReviewLink(row, priceReview(row) === 'refused' ? 'resubmit' : 'add-proof')"
        class="mb-2 inline-flex min-h-9 items-center justify-center whitespace-nowrap rounded-lg border border-border bg-card px-3 text-sm font-semibold text-foreground transition-colors hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
        data-testid="mission-price-review-action"
      >
        {{ priceReview(row) === 'refused' ? 'Corriger et renvoyer' : 'Ajouter une preuve de prix' }}
      </RouterLink>
      <MissionRowActions
        :mission="row"
        :email-verified="emailVerified"
        @edit="emit('edit', $event)"
        @delete="emit('delete', $event)"
        @close="emit('close', $event)"
        @reopen="emit('reopen', $event)"
        @complete="emit('complete', $event)"
        @view-candidatures="emit('viewCandidatures', $event)"
        @view-attendance="emit('viewAttendance', $event)"
        @pay-commission="emit('payCommission', $event)"
      />
    </template>

    <!-- Compact mobile card, built from the same row data -->
    <template #card="{ row }">
      <article
        class="w-full cursor-pointer rounded-xl border border-border bg-card p-4 shadow-sm"
        :data-testid="`mission-card-${row.id}`"
        @click="onCardClick($event, row)"
      >
        <div class="flex items-start justify-between gap-3">
          <h3 class="min-w-0 text-base font-bold leading-tight text-foreground">{{ row.titre }}</h3>
          <RStatusDot v-bind="missionDisplayStatusDot(row)" class="shrink-0 text-[13px] text-ink" />
        </div>

        <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1.5 text-sm text-muted-foreground">
          <span class="rounded-full px-2 py-0.5 text-[11px] font-medium text-ink-2 ring-1 ring-line">
            {{ isUgc(row) ? 'UGC' : row.type_mission_label }}
          </span>
          <span class="inline-flex items-center gap-1.5">
            <Users class="h-4 w-4 text-primary/70" aria-hidden="true" />
            {{ row.candidatures_count ?? 0 }} candidature{{ (row.candidatures_count ?? 0) > 1 ? 's' : '' }}
          </span>
          <span class="inline-flex items-center gap-1.5">
            <Calendar class="h-4 w-4 text-primary/70" aria-hidden="true" />
            Limite {{ formatDate(row.date_limite_candidature) }}
          </span>
          <span v-if="!isUgc(row)" class="inline-flex items-center gap-1.5">
            <Calendar class="h-4 w-4 text-primary/70" aria-hidden="true" />
            Tournage {{ formatDate(row.date_tournage) }}
          </span>
          <span v-else class="inline-flex items-center gap-1.5" data-testid="mission-card-ugc-summary">
            <Package class="h-4 w-4 text-primary/70" aria-hidden="true" />
            {{ ugcSummary(row) }}
          </span>
          <span class="inline-flex items-center gap-1.5 font-semibold text-foreground">
            <Wallet class="h-4 w-4 text-primary/70" aria-hidden="true" />
            {{ budgetText(row) }}
          </span>
        </div>

        <UgcPriceReviewNotice
          v-if="priceReview(row)"
          class="mt-3 border-t border-border pt-3"
          :status="priceReview(row) ?? 'pending'"
          audience="Les Faces ne voient votre mission qu’après."
          :note="row.price_review_note ?? null"
          :expires-at="row.price_review_expires_at"
          :can-cancel="getMissionActionState(row, emailVerified).canDelete"
          :links="priceReviewLinks(row)"
          hide-pill
        />
        <MissionRowActions
          v-else
          class="mt-3 border-t border-border pt-3"
          :mission="row"
          :email-verified="emailVerified"
          @edit="emit('edit', $event)"
          @delete="emit('delete', $event)"
          @close="emit('close', $event)"
          @reopen="emit('reopen', $event)"
          @complete="emit('complete', $event)"
          @view-candidatures="emit('viewCandidatures', $event)"
          @view-attendance="emit('viewAttendance', $event)"
          @pay-commission="emit('payCommission', $event)"
        />
      </article>
    </template>
  </DataTable>
</template>
