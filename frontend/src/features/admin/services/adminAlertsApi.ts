import adminApiClient, { getCsrfCookie } from './adminApiClient'
import type { PushSubscriptionPayload } from '@/features/notification/push/pushClient'

export interface AdminMailStatus {
  state: 'ok' | 'outage'
  started_at: string | null
  last_failure_at: string | null
  failure_count: number
  last_error: string | null
}

export interface AdminAlertsStatus {
  mail: AdminMailStatus
  push: {
    /** Clé VAPID publique ; null si le push est désactivé côté serveur */
    public_key: string | null
    /** Appareils de l'admin connecté abonnés aux alertes */
    devices_count: number
  }
}

/**
 * Alertes d'administration (panne d'envoi d'e-mails) et abonnements web push des
 * admins. Refusé aux éditeurs (403) : ne jamais l'appeler pour un éditeur.
 */
export const adminAlertsApi = {
  async getStatus(): Promise<AdminAlertsStatus> {
    const response = await adminApiClient.get<{ data: AdminAlertsStatus }>('/admin/alerts/status')
    return response.data.data
  },

  async savePushSubscription(payload: PushSubscriptionPayload): Promise<void> {
    await getCsrfCookie()
    await adminApiClient.post('/admin/push-subscriptions', payload)
  },

  async deletePushSubscription(endpoint: string): Promise<void> {
    await getCsrfCookie()
    await adminApiClient.delete('/admin/push-subscriptions', { data: { endpoint } })
  },
}
