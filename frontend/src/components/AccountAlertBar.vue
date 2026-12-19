<script setup lang="ts">
/**
 * Barre d'alertes unique du compte (Face et Producer), placée sous l'en-tête du
 * tableau de bord : une seule ligne fine qui affiche les alertes actives une à la
 * fois, dans l'ordre d'urgence fixe suspension UGC, paiement d'abonnement, e-mail à
 * vérifier (voir accountAlerts.ts). Remplace l'empilement de bandeaux.
 *
 * Le rendu (défilement, points, pause, mouvement réduit) vit dans AlertBar ; ce
 * composant ne fait que réunir les sources. Chaque source garde son texte et son
 * action d'origine.
 */
import { computed, ref, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { Ban } from 'lucide-vue-next'
import { useAuthStore } from '@/stores/auth'
import { useUgcSuspension } from '@/composables/useUgcSuspension'
import { useResendVerificationEmail } from '@/composables/useResendVerificationEmail'
import SubscriptionAlertSource from '@/components/SubscriptionAlertSource.vue'
import AlertBar from '@/components/AlertBar.vue'
import { sortAlerts, type AccountAlert } from './accountAlerts'

const props = withDefaults(
  defineProps<{
    /** Les sources suspension UGC et abonnement ne concernent que les Faces */
    audience?: 'face' | 'producer'
    /** Route qui porte sa propre surface d'abonnement : pas d'alerte de paiement */
    hideSubscription?: boolean
  }>(),
  { audience: 'face', hideSubscription: false },
)

const router = useRouter()
const authStore = useAuthStore()
const isFace = props.audience === 'face'

// Suspension UGC (Face uniquement) : auto-récupérée, silencieuse tant que non résolue.
const suspension = isFace ? useUgcSuspension() : null
onMounted(() => { void suspension?.fetchStatus() })

const { isLoading: resending, cooldownSeconds, canResend, handleResend } = useResendVerificationEmail()

// Alerte d'abonnement, remontée par la source sans rendu.
const subscriptionAlert = ref<AccountAlert | null>(null)
const showSubscriptionSource = computed(() => isFace && !props.hideSubscription)

const emailLabel = computed(() => {
  if (cooldownSeconds.value > 0) return `Renvoyer (${cooldownSeconds.value}s)`
  if (resending.value) return 'Envoi en cours...'
  return 'Renvoyer l\'email'
})

const alerts = computed<AccountAlert[]>(() => {
  const list: AccountAlert[] = []
  if (suspension?.isSuspended.value) {
    const cause = suspension.suspension.value?.reason === 'visit_not_confirmed'
      ? "Vous n'avez pas confirmé votre passage à temps."
      : 'Vous avez dépassé une deadline UGC.'
    list.push({
      id: 'ugc-suspension',
      tone: 'danger',
      icon: Ban,
      title: 'Compte suspendu.',
      message: `${cause} Vos missions sont en pause et votre accès UGC est bloqué.`,
      blocking: true,
      actionLabel: 'Voir les détails',
      onAction: () => { void router.push({ name: 'face-ugc-suspension' }) },
    })
  }
  if (showSubscriptionSource.value && subscriptionAlert.value) list.push(subscriptionAlert.value)
  if (!authStore.isEmailVerified) {
    list.push({
      id: 'email-verification',
      tone: 'info',
      title: 'Vérifiez votre adresse email.',
      message: 'Pour accéder à toutes les fonctionnalités de la plateforme, veuillez cliquer sur le lien envoyé lors de votre inscription.',
      actionLabel: emailLabel.value,
      actionDisabled: !canResend.value,
      onAction: () => { void handleResend() },
    })
  }
  return sortAlerts(list)
})
</script>

<template>
  <SubscriptionAlertSource
    v-if="showSubscriptionSource"
    @change="subscriptionAlert = $event"
  />

  <AlertBar :alerts="alerts" ariaLabel="Alertes du compte" />
</template>
