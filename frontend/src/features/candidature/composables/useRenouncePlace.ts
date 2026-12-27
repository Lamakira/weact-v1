import { ref } from 'vue'
import { isAxiosError } from 'axios'
import { candidatureApi } from '../services/candidatureApi'
import { formatApiError } from '@/services/errorFormatter'

/** Refus du serveur que réessayer ne changera pas : place déjà fermée, trop tard, passage confirmé… */
const FINAL_STATUSES = [403, 404, 422]

/** La Face renonce à sa place dans une mission prestation (#337). */
export function useRenouncePlace() {
  const isRenouncing = ref(false)
  const error = ref<string | null>(null)
  const isRefused = ref(false)

  /** @returns le message du serveur, ou null si rien n'est enregistré (`error` dit pourquoi) */
  async function renouncePlace(candidatureId: string): Promise<string | null> {
    if (isRenouncing.value) return null
    isRenouncing.value = true
    reset()

    try {
      return (await candidatureApi.renouncePlace(candidatureId)).message
    } catch (err: unknown) {
      error.value = formatApiError(err, 'Votre renoncement n’a pas été enregistré. Réessayez.')
      isRefused.value = isAxiosError(err) && FINAL_STATUSES.includes(err.response?.status ?? 0)
      return null
    } finally {
      isRenouncing.value = false
    }
  }

  function reset(): void {
    error.value = null
    isRefused.value = false
  }

  return { isRenouncing, error, isRefused, renouncePlace, reset }
}
