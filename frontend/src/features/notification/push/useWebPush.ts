import {
  fetchVapidPublicKey,
  getExistingSubscription,
  getPushSupport,
  syncSubscriptionToServer,
  subscribeThisDevice,
  unsubscribeThisDevice,
} from './webPush'
import { createWebPushState } from './webPushState'

export type { PushStatus } from './webPushState'

// État partagé du compte utilisateur : la bascule du panneau et l'invite du tableau de bord restent synchronisées.
const userPushState = createWebPushState(
  {
    getPushSupport: () => getPushSupport(),
    fetchVapidPublicKey: () => fetchVapidPublicKey(),
    getExistingSubscription: () => getExistingSubscription(),
    syncSubscriptionToServer: (subscription) => syncSubscriptionToServer(subscription),
    subscribeThisDevice: () => subscribeThisDevice(),
    unsubscribeThisDevice: () => unsubscribeThisDevice(),
  },
  { requiresVerifiedEmail: true },
)

export function useWebPush() {
  return userPushState
}

/** Remise à zéro de l'état partagé (déconnexion, tests). */
export function resetWebPushState(): void {
  userPushState.reset()
}
