import { ref, type Ref } from 'vue'
import { faceApi } from '../services/faceApi'
import type { UgcPreferenceInfo } from '../ugcPreference'
import { getApiErrorMessage } from '@/features/auth/services/authApi'

interface UseUgcPreferenceReturn {
  preference: Ref<UgcPreferenceInfo | null>
  isLoading: Ref<boolean>
  isSaving: Ref<boolean>
  error: Ref<string | null>
  fetchPreference: () => Promise<void>
  setPaidOnly: (value: boolean) => Promise<boolean>
  clearError: () => void
}

/**
 * Préférence « UGC payants uniquement » de la Face. Enregistrement immédiat :
 * l'interrupteur bascule tout de suite, puis revient à l'état précédent si l'API refuse.
 * État local à l'instance (pas de cache partagé) : le palier peut changer entre deux visites.
 */
export function useUgcPreference(): UseUgcPreferenceReturn {
  const preference = ref<UgcPreferenceInfo | null>(null)
  const isLoading = ref(false)
  const isSaving = ref(false)
  const error = ref<string | null>(null)

  function clearError(): void {
    error.value = null
  }

  async function fetchPreference(): Promise<void> {
    isLoading.value = true
    error.value = null
    try {
      const response = await faceApi.getUgcPreference()
      preference.value = response.data
    } catch (err) {
      error.value = getApiErrorMessage(err)
    } finally {
      isLoading.value = false
    }
  }

  /** Retourne true si l'enregistrement a réussi. */
  async function setPaidOnly(value: boolean): Promise<boolean> {
    const previous = preference.value
    if (!previous || isSaving.value) return false

    isSaving.value = true
    error.value = null
    preference.value = { ...previous, ugc_paid_only: value }

    try {
      const response = await faceApi.updateUgcPreference(value)
      preference.value = response.data
      return true
    } catch (err) {
      preference.value = previous
      error.value = getApiErrorMessage(err)
      return false
    } finally {
      isSaving.value = false
    }
  }

  return { preference, isLoading, isSaving, error, fetchPreference, setPaidOnly, clearError }
}
