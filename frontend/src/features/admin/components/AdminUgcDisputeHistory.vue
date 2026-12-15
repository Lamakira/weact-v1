<script setup lang="ts">
import { computed } from 'vue'
import { Archive, CloudOff, RefreshCw } from 'lucide-vue-next'
import Pagination from '@/components/ui/pagination/Pagination.vue'
import { formatBusinessDateTime } from '@/lib/dates'
import { formatMoney } from '@/utils/money'
import type { PaginationMeta } from '../services/adminFinanceApi'
import type { AdminUgcDisputeHistoryRow } from '../services/adminUgcDisputesApi'

/**
 * Historique des litiges clos : un vrai tableau sur grand écran, des lignes empilées au
 * téléphone (même contenu, un seul des deux est affiché, l'autre est retiré de l'arbre
 * d'accessibilité). Aucun calcul : tout vient du serveur.
 */
const props = defineProps<{
  rows: AdminUgcDisputeHistoryRow[]
  meta: PaginationMeta | null
  isLoading: boolean
  isRefreshing: boolean
  hasFailed: boolean
}>()

defineEmits<{
  retry: []
  'page-change': [page: number]
}>()

const ROLE_LABELS = { admin: 'Administrateur', producer: 'Producteur', face: 'Face' } as const

function closedBy(row: AdminUgcDisputeHistoryRow): string {
  return row.closed_by.name ?? ROLE_LABELS[row.closed_by.role]
}

function date(row: AdminUgcDisputeHistoryRow): string {
  return row.closed_at === null ? '—' : formatBusinessDateTime(row.closed_at)
}

/** Texte lu à chaque changement : chargement, puis page affichée. */
const status = computed(() => {
  if (props.isLoading) return 'Chargement de l\'historique…'
  if (props.hasFailed || props.meta === null) return ''
  const count = props.rows.length
  return `Page ${props.meta.current_page} sur ${props.meta.last_page}, ${count} ${count > 1 ? 'litiges' : 'litige'}`
})
</script>

<template>
  <div>
    <p role="status" class="sr-only">{{ status }}</p>

    <div v-if="isLoading" class="overflow-hidden rounded-xl border border-line bg-white" aria-hidden="true">
      <div
        v-for="n in 4"
        :key="n"
        class="animate-pulse space-y-2.5 border-b border-line px-4 py-4 last:border-b-0 motion-reduce:animate-none"
      >
        <div class="h-3 w-1/3 rounded bg-gray-200" />
        <div class="h-3 w-2/3 rounded bg-gray-100" />
      </div>
    </div>

    <div v-else-if="hasFailed" role="alert" class="rounded-xl border border-line bg-white px-6 py-9 text-center">
      <CloudOff class="mx-auto h-6 w-6 text-red-700" aria-hidden="true" />
      <h2 class="mt-2 text-base font-semibold text-ink">L'historique ne s'affiche pas</h2>
      <p class="mt-1 text-dash text-ink-2">Le chargement a échoué. Vérifiez votre connexion.</p>
      <button
        type="button"
        class="mt-3 inline-flex min-h-10 items-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-dash font-semibold text-ink transition-colors hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 pointer-coarse:min-h-11"
        @click="$emit('retry')"
      >
        <RefreshCw class="h-4 w-4" aria-hidden="true" />
        Réessayer
      </button>
    </div>

    <div v-else-if="rows.length === 0" class="rounded-xl border border-line bg-white px-6 py-9 text-center">
      <Archive class="mx-auto h-6 w-6 text-ink-3" aria-hidden="true" />
      <h2 class="mt-2 text-base font-semibold text-ink">Aucun litige clos</h2>
      <p class="mt-1 text-dash text-ink-2">Les litiges tranchés ou retirés s'affichent ici.</p>
    </div>

    <div v-else :aria-busy="isRefreshing" :class="isRefreshing ? 'opacity-60 transition-opacity' : ''">
      <!-- Ordinateur : vrai tableau -->
      <div data-testid="ugc-history-table" class="max-lg:hidden overflow-hidden rounded-xl border border-line bg-white">
        <table class="w-full table-fixed border-collapse text-left text-dash">
          <caption class="sr-only">Litiges UGC tranchés ou retirés, du plus récent au plus ancien</caption>
          <thead class="bg-gray-50 text-xs font-semibold text-ink-2">
            <tr>
              <th scope="col" class="w-[17%] px-4 py-3">Litige</th>
              <th scope="col" class="w-[18%] px-4 py-3">Parties</th>
              <th scope="col" class="px-4 py-3">Décision et motif</th>
              <th scope="col" class="w-[12%] px-4 py-3 text-right">Rendu</th>
              <th scope="col" class="w-[18%] px-4 py-3">Le, par</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in rows" :key="row.id" class="border-t border-line align-top">
              <th scope="row" class="px-4 py-3.5 font-normal">
                <span class="block font-semibold text-ink">{{ row.type_label }}</span>
                <span class="block text-xs text-ink-2">
                  {{ row.deal_kind_label === null ? 'Deal supprimé' : `${row.deal_kind_label} · ${row.formula_label}` }}
                </span>
              </th>
              <td class="break-words px-4 py-3.5 text-ink">
                <template v-if="row.face && row.producer">
                  <span class="block"><span class="sr-only">Face : </span>{{ row.face.display_name }}</span>
                  <span class="block"><span class="sr-only">Producteur : </span>{{ row.producer.display_name }}</span>
                </template>
                <span v-else class="text-ink-2">Parties non disponibles</span>
              </td>
              <td class="break-words px-4 py-3.5">
                <span class="block font-semibold text-ink">{{ row.decision_label }}</span>
                <span v-if="row.decision_detail" class="block text-ink-2">{{ row.decision_detail }}</span>
              </td>
              <td class="px-4 py-3.5 text-right tabular-nums text-ink">
                <template v-if="row.refunded_amount !== null">{{ formatMoney(row.refunded_amount) }}</template>
                <template v-else><span aria-hidden="true">—</span><span class="sr-only">Aucun montant</span></template>
              </td>
              <td class="break-words px-4 py-3.5">
                <span class="block text-ink">{{ date(row) }}</span>
                <span class="block text-ink-2">{{ closedBy(row) }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Téléphone : lignes empilées -->
      <ul data-testid="ugc-history-list" class="lg:hidden overflow-hidden rounded-xl border border-line bg-white" aria-label="Litiges UGC tranchés ou retirés">
        <li v-for="row in rows" :key="row.id" class="space-y-2 border-b border-line px-4 py-3.5 last:border-b-0">
          <div>
            <p class="font-semibold text-ink">{{ row.type_label }}</p>
            <p class="text-xs text-ink-2">
              {{ row.deal_kind_label === null ? 'Deal supprimé' : `${row.deal_kind_label} · ${row.formula_label}` }}
            </p>
          </div>
          <p class="break-words text-dash text-ink">
            <template v-if="row.face && row.producer">
              <span class="block"><span class="sr-only">Face : </span>{{ row.face.display_name }}</span>
              <span class="block"><span class="sr-only">Producteur : </span>{{ row.producer.display_name }}</span>
            </template>
            <span v-else class="text-ink-2">Parties non disponibles</span>
          </p>
          <div class="break-words text-dash">
            <p class="font-semibold text-ink">{{ row.decision_label }}</p>
            <p v-if="row.decision_detail" class="text-ink-2">{{ row.decision_detail }}</p>
          </div>
          <dl class="flex flex-wrap justify-between gap-x-4 gap-y-1 text-dash">
            <div v-if="row.refunded_amount !== null" class="flex gap-1.5">
              <dt class="text-ink-2">Rendu</dt>
              <dd class="tabular-nums text-ink">{{ formatMoney(row.refunded_amount) }}</dd>
            </div>
            <div v-else class="flex gap-1.5">
              <dt class="text-ink-2">Rendu</dt>
              <dd class="text-ink-2">Aucun montant</dd>
            </div>
            <div class="flex gap-1.5">
              <dt class="text-ink-2">Le</dt>
              <dd class="text-ink">{{ date(row) }}</dd>
            </div>
            <div class="flex gap-1.5">
              <dt class="text-ink-2">Par</dt>
              <dd class="text-ink">{{ closedBy(row) }}</dd>
            </div>
          </dl>
        </li>
      </ul>

      <Pagination
        v-if="meta && meta.last_page > 1"
        class="mt-4"
        :current-page="meta.current_page"
        :total-pages="meta.last_page"
        @page-change="$emit('page-change', $event)"
      />
    </div>
  </div>
</template>
