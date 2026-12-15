import { computed, ref } from 'vue'
import { useAuthStore } from '@/stores/auth'
import type { PushClient, PushSupport, SubscribeResult } from './pushClient'

/**
 * - checking : état pas encore déterminé
 * - unsupported : navigateur sans push (toggle masqué)
 * - ios-install-required : iPhone/iPad hors écran d'accueil (explication)
 * - unavailable : push désactivé côté serveur, clés VAPID absentes (toggle masqué)
 * - email-unverified : le serveur refuse l'abonnement tant que l'e-mail n'est pas vérifié
 * - denied : permission refusée dans le navigateur (explication)
 * - disabled / enabled : bascule disponible
 */
export type PushStatus =
  | 'checking'
  | 'unsupported'
  | 'ios-install-required'
  | 'unavailable'
  | 'email-unverified'
  | 'denied'
  | 'disabled'
  | 'enabled'

export type EnableResult = SubscribeResult | 'error'

/** Ce dont l'état a besoin d'un client push (voir createPushClient). */
export type WebPushClient = Pick<
  PushClient,
  | 'fetchVapidPublicKey'
  | 'getExistingSubscription'
  | 'syncSubscriptionToServer'
  | 'subscribeThisDevice'
  | 'unsubscribeThisDevice'
> & { getPushSupport: () => PushSupport }

/**
 * État partagé d'une instance push (une par portée) : la bascule et les invites
 * qui l'utilisent restent synchronisées.
 */
export function createWebPushState(
  client: WebPushClient,
  { requiresVerifiedEmail }: { requiresVerifiedEmail: boolean },
) {
  const status = ref<PushStatus>('checking')
  const isBusy = ref(false)

  async function refresh(): Promise<void> {
    const support = client.getPushSupport()
    if (support === 'unsupported') {
      status.value = 'unsupported'
      return
    }
    if (support === 'ios-install-required') {
      status.value = 'ios-install-required'
      return
    }

    const key = await client.fetchVapidPublicKey()
    if (!key) {
      status.value = 'unavailable'
      return
    }

    if (requiresVerifiedEmail && !useAuthStore().isEmailVerified) {
      status.value = 'email-unverified'
      return
    }

    if (Notification.permission === 'denied') {
      status.value = 'denied'
      return
    }

    const subscription = Notification.permission === 'granted' ? await client.getExistingSubscription() : null
    // « Activé » seulement si le serveur a bien (ré)attaché cet appareil au compte courant.
    status.value =
      subscription && (await client.syncSubscriptionToServer(subscription)) ? 'enabled' : 'disabled'
  }

  async function enable(): Promise<EnableResult> {
    if (isBusy.value) return 'error'
    isBusy.value = true
    try {
      const result = await client.subscribeThisDevice()
      await refresh()
      return result
    } catch (error) {
      console.warn('[Push] Enable failed', error)
      await refresh()
      return 'error'
    } finally {
      isBusy.value = false
    }
  }

  async function disable(): Promise<void> {
    if (isBusy.value) return
    isBusy.value = true
    try {
      await client.unsubscribeThisDevice()
    } finally {
      await refresh()
      isBusy.value = false
    }
  }

  /** Remise à zéro de l'état partagé (déconnexion, tests). */
  function reset(): void {
    status.value = 'checking'
    isBusy.value = false
  }

  return {
    status,
    isBusy,
    isEnabled: computed(() => status.value === 'enabled'),
    refresh,
    enable,
    disable,
    reset,
  }
}

export type WebPushState = ReturnType<typeof createWebPushState>
