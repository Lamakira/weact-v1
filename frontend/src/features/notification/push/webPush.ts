import apiClient from '@/services/apiClient'
import { createPushClient } from './pushClient'

/**
 * Web push du compte UTILISATEUR (Face, Producer) : portée de service worker `/`
 * et routes `/me/push-subscriptions`. La mécanique vit dans pushClient.ts ; le
 * back-office a sa propre instance (features/admin/push/adminPush.ts).
 */

export {
  getPushSupport,
  isIosDevice,
  isStandalone,
  urlBase64ToUint8Array,
  type PushSupport,
  type SubscribeResult,
} from './pushClient'

const userPushClient = createPushClient({
  scope: '/',
  fetchPublicKey: () =>
    apiClient
      .get<{ data: { public_key: string | null } }>('/push/public-key')
      .then((response) => response.data.data.public_key ?? null),
  saveSubscription: (payload) => apiClient.post('/me/push-subscriptions', payload),
  deleteSubscription: (endpoint) => apiClient.delete('/me/push-subscriptions', { data: { endpoint } }),
})

export const {
  fetchVapidPublicKey,
  resetVapidPublicKeyCache,
  registerPushServiceWorker,
  getExistingSubscription,
  subscribeThisDevice,
  syncSubscriptionToServer,
  resyncExistingSubscription,
  unsubscribeBrowserOnly,
  unsubscribeThisDevice,
} = userPushClient
