<script setup lang="ts">
/**
 * Barre d'alertes du back-office, sous l'en-tête (slot `alerts` de DashboardLayout).
 * Réunit les alertes d'administration et délègue le rendu à la barre partagée
 * AlertBar. Ordre fixe : panne d'envoi d'e-mails, puis alertes inactives.
 * Jamais montée pour un éditeur (les routes d'alertes lui sont refusées).
 */
import { computed, onMounted, onUnmounted } from 'vue'
import { useRouter } from 'vue-router'
import { AlertTriangle, BellOff } from 'lucide-vue-next'
import AlertBar from '@/components/AlertBar.vue'
import type { AccountAlert } from '@/components/accountAlerts'
import { useToast } from '@/composables/useToast'
import { getPushSupport } from '@/features/notification/push/pushClient'
import { useAdminPush } from '@/features/admin/push/adminPush'
import {
  useAdminAlerts,
  formatAlertDate,
  formatRefusedCount,
} from '@/features/admin/composables/useAdminAlerts'

const router = useRouter()
const toast = useToast()
const { mail, devicesCount, publicKey, isLoaded, refresh, start, stop } = useAdminAlerts()
const adminPush = useAdminPush()
const pushSupported = getPushSupport() !== 'unsupported'

onMounted(start)
onUnmounted(stop)

function openAlertsCard(): void {
  void router.push({ name: 'admin-security', hash: '#alertes' })
}

async function activateHere(): Promise<void> {
  const result = await adminPush.enable()
  if (result === 'enabled') {
    toast.success('Alertes activées sur cet appareil')
    void refresh()
  } else if (result === 'denied' || result === 'unavailable') {
    // iPhone hors écran d'accueil, permission bloquée : l'explication vit sur la carte.
    openAlertsCard()
  } else if (result === 'error') {
    toast.error("Impossible d'activer les alertes. Réessayez dans un instant.")
  }
}

const alerts = computed<AccountAlert[]>(() => {
  const list: AccountAlert[] = []
  const status = mail.value
  if (status?.state === 'outage') {
    const refused = `${formatRefusedCount(status.failure_count)} par le serveur d'envoi.`
    list.push({
      id: 'mail-outage',
      tone: 'danger',
      icon: AlertTriangle,
      blocking: true,
      title: "Envoi d'e-mails en panne.",
      message: status.started_at
        ? `Depuis le ${formatAlertDate(status.started_at)}, ${refused}`
        : refused.charAt(0).toUpperCase() + refused.slice(1),
      actionLabel: 'Voir le détail',
      onAction: openAlertsCard,
    })
  }
  if (isLoaded.value && devicesCount.value === 0 && publicKey.value && pushSupported) {
    list.push({
      id: 'push-inactive',
      tone: 'warn',
      icon: BellOff,
      title: 'Alertes inactives.',
      message: 'Aucun de vos appareils ne sera prévenu en cas de panne.',
      actionLabel: 'Activer ici',
      onAction: () => { void activateHere() },
    })
  }
  return list
})
</script>

<template>
  <AlertBar :alerts="alerts" ariaLabel="Alertes d'administration" />
</template>
