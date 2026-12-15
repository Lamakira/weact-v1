import { computed, ref } from 'vue'
import { adminUgcDisputesApi, type AdminUgcDisputeHistoryRow } from '../services/adminUgcDisputesApi'
import type { PaginationMeta } from '../services/adminFinanceApi'

/**
 * Historique des litiges UGC : une page à la fois, la page demandée vient de l'adresse.
 * `invalidate` oublie ce qui a été chargé : la prochaine ouverture de l'onglet repart d'un
 * chargement, jamais d'une liste périmée par une décision prise entre-temps.
 */
export function useAdminUgcDisputeHistory() {
  const rows = ref<AdminUgcDisputeHistoryRow[]>([])
  const meta = ref<PaginationMeta | null>(null)
  const isLoaded = ref(false)
  const hasFailed = ref(false)
  const isRefreshing = ref(false)

  let latestRequest = 0

  /** Vrai : la page est arrivée. Faux : échec, ou réponse périmée par une demande plus récente. */
  async function load(page: number): Promise<boolean> {
    const request = ++latestRequest
    hasFailed.value = false
    isRefreshing.value = isLoaded.value
    try {
      const result = await adminUgcDisputesApi.getHistory(page)
      if (request !== latestRequest) return false
      rows.value = result.data
      meta.value = result.meta
      isLoaded.value = true
      return true
    } catch {
      if (request === latestRequest) hasFailed.value = true
      return false
    } finally {
      if (request === latestRequest) isRefreshing.value = false
    }
  }

  function invalidate(): void {
    latestRequest += 1
    isLoaded.value = false
    hasFailed.value = false
    isRefreshing.value = false
    rows.value = []
    meta.value = null
  }

  return {
    rows,
    meta,
    isLoaded,
    hasFailed,
    isRefreshing,
    isLoading: computed(() => !isLoaded.value && !hasFailed.value),
    load,
    invalidate,
  }
}
