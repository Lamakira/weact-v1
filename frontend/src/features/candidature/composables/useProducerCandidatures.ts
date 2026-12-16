import { ref, computed } from 'vue'
import { isAxiosError } from 'axios'
import type { CandidatureStatusType, ProducerCandidature } from '../types'
import { candidatureApi } from '../services/candidatureApi'
import { getApiErrorMessage } from '@/features/auth/services/authApi'

/**
 * Composable for fetching and managing Producer's mission candidatures list
 * @param missionId The mission ID to fetch candidatures for
 */
export function useProducerCandidatures(missionId: string) {
  const candidatures = ref<ProducerCandidature[]>([])
  const isLoading = ref(false)
  const error = ref<string | null>(null)

  // Pagination state
  const currentPage = ref(1)
  const lastPage = ref(1)
  const total = ref(0)
  const perPage = ref(15)

  // Filter state
  const statusFilter = ref<CandidatureStatusType | ''>('')

  // Request tracking to prevent race conditions
  let currentRequestId = 0

  // Computed
  const hasNextPage = computed(() => currentPage.value < lastPage.value)
  const hasPrevPage = computed(() => currentPage.value > 1)
  const isEmpty = computed(() => candidatures.value.length === 0 && !isLoading.value)

  /**
   * Fetch candidatures with current page and filter
   * Uses request tracking to prevent race conditions when filter changes rapidly
   * `candidatureId` : page qui contient cette candidature, au lieu de `page`
   */
  async function fetchCandidatures(page: number = 1, candidatureId?: string): Promise<void> {
    const requestId = ++currentRequestId
    isLoading.value = true
    error.value = null

    try {
      const response = await candidatureApi.getMissionCandidatures(
        missionId,
        page,
        statusFilter.value,
        candidatureId,
      )

      // Ignore stale responses from previous requests
      if (requestId !== currentRequestId) return

      candidatures.value = response.data
      currentPage.value = response.meta.current_page
      lastPage.value = response.meta.last_page
      total.value = response.meta.total
      perPage.value = response.meta.per_page
    } catch (err: unknown) {
      // Ignore errors from stale requests
      if (requestId !== currentRequestId) return

      if (isAxiosError(err)) {
        if (err.response?.status === 401) {
          error.value = 'Veuillez vous connecter pour voir les candidatures'
        } else if (err.response?.status === 403) {
          error.value = 'Cette mission ne vous appartient pas'
        } else if (err.response?.status === 404) {
          error.value = 'Mission non trouvée'
        } else {
          error.value = getApiErrorMessage(err)
        }
      } else {
        error.value = 'Une erreur inattendue est survenue'
      }
    } finally {
      // Only update loading state if this is the current request
      if (requestId === currentRequestId) {
        isLoading.value = false
      }
    }
  }

  /**
   * Go to next page
   */
  async function nextPage(): Promise<void> {
    if (hasNextPage.value) {
      await fetchCandidatures(currentPage.value + 1)
    }
  }

  /**
   * Go to previous page
   */
  async function prevPage(): Promise<void> {
    if (hasPrevPage.value) {
      await fetchCandidatures(currentPage.value - 1)
    }
  }

  /**
   * Go to specific page
   */
  async function goToPage(page: number): Promise<void> {
    if (page >= 1 && page <= lastPage.value) {
      await fetchCandidatures(page)
    }
  }

  /**
   * Set status filter and refetch from page 1
   */
  async function setStatusFilter(status: CandidatureStatusType | ''): Promise<void> {
    statusFilter.value = status
    await fetchCandidatures(1)
  }

  /**
   * Clear filter and refetch
   */
  async function clearFilter(): Promise<void> {
    await setStatusFilter('')
  }

  /**
   * Refresh current page
   */
  async function refresh(): Promise<void> {
    await fetchCandidatures(currentPage.value)
  }

  /** Affiche la page où se trouve cette candidature ; le filtre n'est levé que s'il la cache. */
  async function showCandidature(candidatureId: string): Promise<void> {
    const isListed = (): boolean => candidatures.value.some((c) => c.id === candidatureId)
    if (isListed() && !isLoading.value) return
    await fetchCandidatures(1, candidatureId)
    if (isListed() || statusFilter.value === '') return
    statusFilter.value = ''
    await fetchCandidatures(1, candidatureId)
  }

  function updateCandidature(candidatureId: string, changes: Partial<ProducerCandidature>): void {
    const candidature = candidatures.value.find((c) => c.id === candidatureId)
    if (candidature) Object.assign(candidature, changes)
  }

  /**
   * Relit une seule candidature, à sa place dans la liste : ni spinner, ni changement de filtre ou
   * de page, même si son nouveau statut ne correspond plus au filtre.
   */
  async function reloadCandidature(candidatureId: string): Promise<void> {
    try {
      const response = await candidatureApi.getMissionCandidatures(missionId, 1, '', candidatureId)
      const fresh = response.data.find((c) => c.id === candidatureId)
      const index = candidatures.value.findIndex((c) => c.id === candidatureId)
      if (fresh && index >= 0) candidatures.value[index] = fresh
    } catch {
      // Relecture silencieuse : la carte garde ce que la dernière réponse en a dit.
    }
  }

  return {
    // State
    candidatures,
    isLoading,
    error,
    // Pagination
    currentPage,
    lastPage,
    total,
    perPage,
    hasNextPage,
    hasPrevPage,
    isEmpty,
    // Filter
    statusFilter,
    // Actions
    fetchCandidatures,
    nextPage,
    prevPage,
    goToPage,
    setStatusFilter,
    clearFilter,
    refresh,
    showCandidature,
    updateCandidature,
    reloadCandidature,
  }
}
