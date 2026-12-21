<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { ArrowLeft, CircleCheck, CloudOff, RefreshCw, TriangleAlert } from 'lucide-vue-next'
import { useMediaQuery } from '@/composables/useMediaQuery'
import { useToast } from '@/composables/useToast'
import AdminUgcDisputeDecisionDialog from '@/features/admin/components/AdminUgcDisputeDecisionDialog.vue'
import AdminUgcDisputeDetail from '@/features/admin/components/AdminUgcDisputeDetail.vue'
import AdminUgcDisputeHistory from '@/features/admin/components/AdminUgcDisputeHistory.vue'
import AdminUgcDisputeList from '@/features/admin/components/AdminUgcDisputeList.vue'
import { useAdminUgcDisputeHistory } from '@/features/admin/composables/useAdminUgcDisputeHistory'
import { useAdminUgcDisputes } from '@/features/admin/composables/useAdminUgcDisputes'
import type { AdminUgcDispute, AdminUgcDisputeOption } from '@/features/admin/services/adminUgcDisputesApi'

/**
 * Litiges UGC : liste à gauche, détail et décision à droite. Au téléphone, la liste puis le
 * détail ; `?litige=` porte le litige ouvert (aussi le lien de l'e-mail aux administrateurs).
 */
const route = useRoute()
const router = useRouter()
const toast = useToast()
const isWide = useMediaQuery('(min-width: 1024px)')
const { disputes, closed, isLoaded, isLoading, hasFailed, isResolving, load, resolve } = useAdminUgcDisputes()

const history = useAdminUgcDisputeHistory()

const titleRef = ref<HTMLHeadingElement | null>(null)
const bannerRef = ref<HTMLDivElement | null>(null)
const chosen = ref<{ dispute: AdminUgcDispute; option: AdminUgcDisputeOption } | null>(null)
const noteError = ref<string | null>(null)
const submitError = ref<string | null>(null)

onMounted(load)

/** Un onglet par file ; l'onglet et la page de l'historique vivent dans l'adresse (`?onglet=historique&page=2`). */
const tabs = computed(() => [
  { key: 'open', label: isLoaded.value ? `À trancher (${disputes.value.length})` : 'À trancher', to: { query: {} } },
  { key: 'history', label: 'Historique', to: { query: { onglet: 'historique' } } },
])
const currentTab = computed(() => (route.query.onglet === 'historique' ? 'history' : 'open'))

const historyPage = computed(() => {
  const page = Number(route.query.page)
  return Number.isInteger(page) && page >= 1 ? page : 1
})

/** L'historique se recharge à chaque ouverture : une décision prise entre-temps y figure. */
watch(
  [currentTab, historyPage],
  async ([tab, page], previous) => {
    if (tab !== 'history') {
      history.invalidate()
      return
    }
    if (previous?.[0] !== 'history') history.invalidate()
    const arrived = await history.load(page)
    const last = history.meta.value?.last_page ?? 1
    // Une page au-delà de la dernière (adresse ancienne ou partagée) ramène à la dernière.
    if (arrived && history.rows.value.length === 0 && page > last && last >= 1) {
      await router.replace({ query: { onglet: 'historique', ...(last > 1 ? { page: String(last) } : {}) } })
    }
  },
  { immediate: true },
)

function goToHistoryPage(page: number): void {
  void router.push({ query: { onglet: 'historique', ...(page > 1 ? { page: String(page) } : {}) } })
}

const requestedId = computed(() =>
  currentTab.value === 'open' && typeof route.query.litige === 'string' ? route.query.litige : null,
)

/** Litige affiché : celui de l'adresse, sinon le plus ancien (grand écran seulement). */
const selected = computed((): AdminUgcDispute | null => {
  const id = requestedId.value
  if (id === null) return disputes.value[0] ?? null
  if (closed.value?.dispute.id === id) return closed.value.dispute
  return disputes.value.find((dispute) => dispute.id === id) ?? null
})
const isNoLongerOpen = computed(() => requestedId.value !== null && selected.value === null)
const conflictMessage = computed(() =>
  selected.value !== null && selected.value.id === closed.value?.dispute.id ? closed.value.message : null,
)
const isEmpty = computed(() => disputes.value.length === 0 && requestedId.value === null)
const subtitle = computed(() =>
  currentTab.value === 'history'
    ? 'Décisions et retraits, les plus récents en premier.'
    : 'Litiges ouverts par les Producteurs et les Faces. Les plus anciens en premier.',
)

// Téléphone : liste et détail se remplacent, le focus suit l'écran affiché.
watch(requestedId, async () => {
  if (isWide.value || chosen.value !== null) return
  await nextTick()
  const heading = requestedId.value === null ? titleRef.value : document.getElementById('litige-titre')
  heading?.focus({ preventScroll: true })
})

function choose(option: AdminUgcDisputeOption): void {
  if (selected.value === null) return
  noteError.value = null
  submitError.value = null
  chosen.value = { dispute: selected.value, option }
}

async function confirm(notes: string): Promise<void> {
  if (chosen.value === null) return
  const { dispute, option } = chosen.value
  noteError.value = null
  submitError.value = null

  const result = await resolve(dispute.id, option.outcome, notes, option.refund_amount)

  if (result.kind === 'invalid_note') {
    noteError.value = result.message
    return
  }
  if (result.kind === 'failed') {
    submitError.value = result.message
    return
  }
  if (result.kind === 'changed') {
    // La fenêtre reste ouverte sur la nouvelle conséquence, à relire puis à confirmer.
    const updated = result.dispute.options.find((candidate) => candidate.outcome === option.outcome)
    chosen.value = updated ? { dispute: result.dispute, option: updated } : null
    if (updated) submitError.value = result.message
    else toast.error(result.message)
    return
  }

  if (result.kind === 'resolved') {
    toast.success(result.message)
    await router.replace({ query: {} })
  } else {
    // L'adresse garde le litige perdu : la page montre la décision déjà prise.
    await router.replace({ query: { litige: dispute.id } })
  }
  chosen.value = null
  await nextTick()
  ;(result.kind === 'resolved' ? titleRef.value : bannerRef.value)?.focus()
}

function showDecision(): void {
  const decision = document.getElementById('decision-du-litige')
  decision?.scrollIntoView({ block: 'start' })
  decision?.focus({ preventScroll: true })
}
</script>

<template>
  <div>
    <header :class="requestedId !== null ? 'max-lg:hidden' : ''">
      <h1 ref="titleRef" tabindex="-1" class="text-2xl font-bold text-ink focus:outline-none">Litiges UGC</h1>
      <p class="mt-1 text-dash text-ink-2">{{ subtitle }}</p>

      <nav class="mt-5 flex gap-5 border-b border-line" aria-label="Files de litiges">
        <RouterLink
          v-for="tab in tabs"
          :key="tab.key"
          :to="tab.to"
          class="-mb-px inline-flex min-h-10 items-center rounded-t-sm border-b-2 px-0.5 text-dash font-semibold focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 pointer-coarse:min-h-11"
          :class="tab.key === currentTab ? 'border-weact-600 text-weact-700' : 'border-transparent text-ink-2 hover:text-ink'"
          :aria-current="tab.key === currentTab ? 'page' : undefined"
          :data-testid="`ugc-disputes-tab-${tab.key}`"
        >
          {{ tab.label }}
        </RouterLink>
      </nav>
    </header>

    <div v-if="currentTab === 'history'" class="mt-4">
      <AdminUgcDisputeHistory
        :rows="history.rows.value"
        :meta="history.meta.value"
        :is-loading="history.isLoading.value"
        :is-refreshing="history.isRefreshing.value"
        :has-failed="history.hasFailed.value"
        @retry="history.load(historyPage)"
        @page-change="goToHistoryPage"
      />
    </div>

    <div v-else :class="requestedId !== null ? 'mt-4 max-lg:mt-0' : 'mt-4'">
      <div v-if="isLoading" class="max-w-sm space-y-2">
        <p role="status" class="sr-only">Chargement des litiges…</p>
        <div
          v-for="n in 3"
          :key="n"
          class="animate-pulse space-y-2.5 rounded-xl border border-line bg-white p-4 motion-reduce:animate-none"
          aria-hidden="true"
        >
          <div class="h-3 w-1/2 rounded bg-gray-200" />
          <div class="h-3 w-3/4 rounded bg-gray-100" />
        </div>
      </div>

      <div v-else-if="hasFailed" role="alert" class="rounded-xl border border-line bg-white px-6 py-9 text-center">
        <CloudOff class="mx-auto h-6 w-6 text-red-700" aria-hidden="true" />
        <h2 class="mt-2 text-base font-semibold text-ink">Les litiges ne s'affichent pas</h2>
        <p class="mt-1 text-dash text-ink-2">Le chargement a échoué. Vérifiez votre connexion.</p>
        <button
          type="button"
          class="mt-3 inline-flex min-h-10 items-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-dash font-semibold text-ink transition-colors hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 pointer-coarse:min-h-11"
          @click="load"
          data-testid="ugc-disputes-retry"
        >
          <RefreshCw class="h-4 w-4" aria-hidden="true" />
          Réessayer
        </button>
      </div>

      <div v-else-if="isEmpty" class="rounded-xl border border-line bg-white px-6 py-9 text-center">
        <CircleCheck class="mx-auto h-6 w-6 text-ink-3" aria-hidden="true" />
        <h2 class="mt-2 text-base font-semibold text-ink">Aucun litige à trancher</h2>
        <p class="mt-1 text-dash text-ink-2">Les nouveaux litiges arrivent ici. Un e-mail et un push vous préviennent.</p>
      </div>

      <div v-else class="grid gap-5 lg:grid-cols-[240px_minmax(0,1fr)] xl:grid-cols-[264px_minmax(0,1fr)]">
        <div :class="requestedId !== null ? 'max-lg:hidden' : ''" data-testid="ugc-disputes-list">
          <AdminUgcDisputeList v-if="disputes.length > 0" :disputes="disputes" :selected-id="selected?.id ?? null" />
          <p v-else class="text-dash text-ink-2">Aucun autre litige à trancher</p>
        </div>

        <div class="min-w-0" :class="requestedId === null ? 'max-lg:hidden' : ''" data-testid="ugc-disputes-detail-column">
          <RouterLink
            :to="{ query: {} }"
            class="mb-3 inline-flex min-h-11 items-center gap-2 rounded-sm text-dash text-ink-2 hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 lg:hidden"
            data-testid="ugc-disputes-back"
          >
            <ArrowLeft class="h-4 w-4" aria-hidden="true" />
            Retour
          </RouterLink>

          <div
            v-if="conflictMessage"
            ref="bannerRef"
            role="alert"
            tabindex="-1"
            class="mb-4 flex items-start gap-3 rounded-xl bg-amber-50 p-3.5 text-dash text-amber-900 focus:outline-none"
          >
            <TriangleAlert class="mt-0.5 h-4 w-4 flex-none" aria-hidden="true" />
            <div>
              <p>{{ conflictMessage }}</p>
              <a
                href="#decision-du-litige"
                class="mt-1 inline-block rounded-sm font-semibold text-weact-800 underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600"
                @click.prevent="showDecision"
                data-testid="ugc-disputes-show-decision"
              >Voir la décision</a>
            </div>
          </div>

          <div v-if="isNoLongerOpen" class="rounded-xl border border-line bg-white px-6 py-9 text-center">
            <CircleCheck class="mx-auto h-6 w-6 text-ink-3" aria-hidden="true" />
            <h2 id="litige-titre" tabindex="-1" class="mt-2 text-base font-semibold text-ink focus:outline-none">Ce litige n'est plus à trancher</h2>
            <p class="mt-1 text-dash text-ink-2">Il a été tranché ou retiré depuis l'ouverture de ce lien.</p>
          </div>
          <AdminUgcDisputeDetail v-else-if="selected" :key="selected.id" :dispute="selected" @choose="choose" />
        </div>
      </div>
    </div>

    <AdminUgcDisputeDecisionDialog
      v-if="chosen"
      :option="chosen.option"
      :is-submitting="isResolving"
      :note-error="noteError"
      :submit-error="submitError"
      @close="chosen = null"
      @confirm="confirm"
    />
  </div>
</template>
