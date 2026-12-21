/**
 * Textes de la suppression d'un compte par l'admin, les mêmes pour une Face et un Producteur.
 */
export const ACCOUNT_DELETION_TITLE = 'Supprimer ce compte ?'
export const ACCOUNT_DELETION_CONFIRM = 'Supprimer le compte'
export const ACCOUNT_DELETION_SUCCESS = 'Compte supprimé'
/** Sur la fiche d'un compte déjà supprimé, à la place des actions. */
export const ACCOUNT_DELETED_LABEL = 'Compte supprimé'
export const ACCOUNT_DELETION_FAILURE = "Le compte n'a pas pu être supprimé. Réessayez."
export const ACCOUNT_UPDATE_FAILURE = "Les modifications n'ont pas pu être enregistrées. Réessayez."

export function accountToggleFailure(isActive: boolean): string {
  return `Le compte n'a pas pu être ${isActive ? 'désactivé' : 'activé'}. Réessayez.`
}

export function accountDeletionMessage(accountName: string): string {
  return `Les informations personnelles de ${accountName} seront effacées et la connexion à ce compte sera impossible. Ses paiements restent dans la comptabilité, sans son nom. Cette action est irréversible.`
}
