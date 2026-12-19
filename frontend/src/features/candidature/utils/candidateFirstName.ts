import type { FaceSummary } from '../types'

/**
 * Prénom de la Face dans une phrase : l'API donne « prénom nom ». Null sans nom, ou si son compte est
 * supprimé (« Utilisateur supprimé ») : la phrase dit alors « la Face ».
 */
export function candidateFirstName(face: Pick<FaceSummary, 'display_name' | 'is_deleted'>): string | null {
  return face.is_deleted ? null : face.display_name.split(' ')[0] || null
}
