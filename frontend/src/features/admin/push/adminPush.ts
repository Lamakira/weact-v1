import { createPushClient, getPushSupport } from '@/features/notification/push/pushClient'
import { createWebPushState } from '@/features/notification/push/webPushState'
import { adminAlertsApi } from '../services/adminAlertsApi'

/**
 * Web push du BACK-OFFICE (alertes de panne) : enregistrement de service worker
 * propre à la portée `/admin/`, donc un abonnement distinct de celui du compte
 * utilisateur (portée `/`) sur le même appareil. Ce module ne lit ni ne coupe
 * jamais l'enregistrement `/`.
 *
 * Volontairement PAS de désabonnement à la déconnexion admin ni sur un 401 : l'admin
 * veut l'alerte justement quand le back-office est fermé. Seule la bascule l'éteint.
 */
export const adminPushClient = createPushClient({
  scope: '/admin/',
  fetchPublicKey: async () => (await adminAlertsApi.getStatus()).push.public_key ?? null,
  saveSubscription: (payload) => adminAlertsApi.savePushSubscription(payload),
  deleteSubscription: (endpoint) => adminAlertsApi.deletePushSubscription(endpoint),
})

// Les admins n'ont pas de vérification d'e-mail : pas de contrôle « e-mail vérifié ».
const adminPushState = createWebPushState(
  { getPushSupport, ...adminPushClient },
  { requiresVerifiedEmail: false },
)

export function useAdminPush() {
  return adminPushState
}

/** Remise à zéro de l'état partagé (tests). */
export function resetAdminPushState(): void {
  adminPushState.reset()
}
