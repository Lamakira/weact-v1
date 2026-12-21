import { ref, type Ref } from 'vue'

export interface AdminOpenCount {
  /** `null` = inconnu (pas encore chargé, ou échec) : le menu n'affiche alors aucun badge. */
  openCount: Ref<number | null>
  set: (count: number) => void
  /** Refusé aux éditeurs : ne jamais appeler pour un éditeur. */
  refresh: () => Promise<void>
  /** Remise à zéro de l'état partagé (tests). */
  reset: () => void
}

/** Nombre d'éléments à traiter, partagé entre le menu du back-office et la page qui les traite. */
export function createAdminOpenCount(fetchCount: () => Promise<number>): AdminOpenCount {
  const openCount = ref<number | null>(null)

  /** Toute écriture périme les requêtes déjà parties : la page connaît le nombre exact. */
  let version = 0

  function set(count: number): void {
    version += 1
    openCount.value = count
  }

  async function refresh(): Promise<void> {
    version += 1
    const requested = version
    let count: number | null
    try {
      count = await fetchCount()
    } catch {
      count = null
    }
    if (requested === version) openCount.value = count
  }

  function reset(): void {
    version += 1
    openCount.value = null
  }

  return { openCount, set, refresh, reset }
}
