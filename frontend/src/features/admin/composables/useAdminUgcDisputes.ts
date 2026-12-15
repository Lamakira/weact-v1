import { computed, ref } from 'vue'
import { isAxiosError } from 'axios'
import { adminUgcDisputesApi, type AdminUgcDispute } from '../services/adminUgcDisputesApi'
import { useAdminUgcDisputeCount } from './useAdminUgcDisputeCount'

const NOT_SAVED = 'La décision n\'a pas été enregistrée. Vérifiez votre connexion, puis réessayez.'

export type UgcDisputeDecisionResult =
  | { kind: 'resolved'; message: string }
  /** Litige déjà tranché ou retiré : `closed` porte la décision existante. */
  | { kind: 'conflict' }
  | { kind: 'invalid_note'; message: string }
  | { kind: 'failed'; message: string }

interface ErrorPayload {
  errors?: Record<string, string[]>
  error?: { message?: string; dispute?: AdminUgcDispute }
}

export function useAdminUgcDisputes() {
  const disputes = ref<AdminUgcDispute[]>([])
  const isLoaded = ref(false)
  const hasFailed = ref(false)
  const isResolving = ref(false)
  /** Dernier litige refusé parce qu'un autre administrateur a été plus rapide. */
  const closed = ref<{ dispute: AdminUgcDispute; message: string } | null>(null)
  const count = useAdminUgcDisputeCount()

  let latestRequest = 0

  function replaceList(list: AdminUgcDispute[]): void {
    disputes.value = list
    count.set(list.length)
  }

  async function load(): Promise<void> {
    const request = ++latestRequest
    hasFailed.value = false
    try {
      const list = await adminUgcDisputesApi.getDisputes()
      if (request !== latestRequest) return
      replaceList(list)
      isLoaded.value = true
    } catch {
      // Après une décision, la liste déjà corrigée localement reste affichée.
      if (request === latestRequest) hasFailed.value = !isLoaded.value
    }
  }

  function removeFromList(id: string): void {
    replaceList(disputes.value.filter((dispute) => dispute.id !== id))
  }

  async function resolve(id: string, outcome: string, notes: string): Promise<UgcDisputeDecisionResult> {
    isResolving.value = true
    try {
      const message = await adminUgcDisputesApi.resolveDispute(id, outcome, notes)
      removeFromList(id)
      void load()
      return { kind: 'resolved', message }
    } catch (error) {
      const payload = isAxiosError<ErrorPayload>(error) ? error.response?.data : undefined

      if (payload?.error?.dispute) {
        closed.value = { dispute: payload.error.dispute, message: payload.error.message ?? '' }
        removeFromList(id)
        void load()
        return { kind: 'conflict' }
      }

      const noteError = payload?.errors?.notes?.[0]
      if (noteError) return { kind: 'invalid_note', message: noteError }

      return { kind: 'failed', message: payload?.error?.message ?? NOT_SAVED }
    } finally {
      isResolving.value = false
    }
  }

  return {
    disputes,
    closed,
    isLoaded,
    isLoading: computed(() => !isLoaded.value && !hasFailed.value),
    hasFailed,
    isResolving,
    load,
    resolve,
  }
}
