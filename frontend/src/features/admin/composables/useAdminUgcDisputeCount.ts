import { ref } from 'vue'
import { adminUgcDisputesApi } from '../services/adminUgcDisputesApi'

/**
 * Nombre de litiges UGC à trancher, partagé entre le menu du back-office et la page.
 * `null` = inconnu (pas encore chargé, ou échec) : le menu n'affiche alors aucun badge.
 * Refusé aux éditeurs : ne jamais appeler `refresh` pour un éditeur.
 */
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
    count = await adminUgcDisputesApi.getOpenCount()
  } catch {
    count = null
  }
  if (requested === version) openCount.value = count
}

export function useAdminUgcDisputeCount() {
  return { openCount, set, refresh }
}

/** Remise à zéro de l'état partagé (tests). */
export function resetAdminUgcDisputeCount(): void {
  version += 1
  openCount.value = null
}
