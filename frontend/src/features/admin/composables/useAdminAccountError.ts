import { ref } from 'vue'

interface FailedAction {
  errors?: Record<string, string[]>
  message?: string
  code?: string | null
}

/**
 * Message d'échec partagé par les actions d'une fiche de compte (Face et Producteur).
 *
 * @param reload Recharge la fiche : un compte supprimé entre-temps perd ses actions
 */
export function useAdminAccountError(reload: () => Promise<void>) {
  const accountError = ref<string | null>(null)

  function clearAccountError(): void {
    accountError.value = null
  }

  /** @param shownFields Champs qui affichent leur propre erreur : elle n'est pas répétée en haut. */
  async function showAccountError(
    result: FailedAction,
    fallback: string,
    shownFields: string[] = [],
  ): Promise<void> {
    const fields = Object.keys(result.errors ?? {})
    const isShownInForm = fields.length > 0 && fields.every((field) => shownFields.includes(field))

    accountError.value = isShownInForm ? null : (result.message ?? fallback)

    if (result.code === 'account_deleted') await reload()
  }

  return { accountError, clearAccountError, showAccountError }
}
