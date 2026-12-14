<script setup lang="ts">
/**
 * AdminSecurityPage
 * Two-factor management for the logged-in admin: regenerate recovery codes
 * or disable 2FA (both require the current password + a current code).
 * Disabling forces a new enrolment at the next admin request.
 * Also hosts the « Alertes » card (push alerts on this device + mail status),
 * hidden for editors (the alert routes are refused to them).
 */
import { ref, onMounted, watch, nextTick } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { ShieldCheck, Lock, KeyRound, Loader2, Check, AlertTriangle } from 'lucide-vue-next'
import { useAdminTwoFactor } from '@/features/admin/composables/useAdminTwoFactor'
import { useToast } from '@/composables/useToast'
import AdminRecoveryCodes from '@/features/admin/components/AdminRecoveryCodes.vue'
import { FloatingField } from '@/components/ui/form'
import PushToggle from '@/features/notification/components/PushToggle.vue'
import { useAdminAuthStore } from '@/stores/adminAuth'
import { useAdminPush } from '@/features/admin/push/adminPush'
import {
  useAdminAlerts,
  formatAlertDate,
  formatRefusedCount,
} from '@/features/admin/composables/useAdminAlerts'

const router = useRouter()
const route = useRoute()
const toast = useToast()
const adminAuthStore = useAdminAuthStore()
const showAlerts = !adminAuthStore.isEditor
const adminPush = showAlerts ? useAdminPush() : null
const {
  mail,
  isLoaded: alertsLoaded,
  loadError: alertsLoadError,
  refresh: refreshAlerts,
} = useAdminAlerts()
const alertsCard = ref<HTMLElement | null>(null)

// Un échec réseau masque aussi la bascule (clé publique introuvable) : on relance les deux.
function retryAlerts(): void {
  void refreshAlerts()
  void adminPush?.refresh()
}

// Le contenu défile dans <main>, pas dans la fenêtre : on amène nous-mêmes la carte
// à l'écran quand on arrive par le lien « #alertes » (barre d'alertes).
watch(
  () => route.hash,
  async (hash) => {
    if (hash !== '#alertes') return
    await nextTick()
    alertsCard.value?.scrollIntoView?.({ block: 'start', behavior: 'smooth' })
  },
)

onMounted(() => {
  if (!showAlerts) return
  void refreshAlerts()
  if (route.hash === '#alertes') {
    void nextTick(() => alertsCard.value?.scrollIntoView?.({ block: 'start' }))
  }
})
const { status, recoveryCodes, isLoading, fetchStatus, regenerateRecoveryCodes, disable, clearRecoveryCodes } =
  useAdminTwoFactor()

// La carte du dessus (double authentification) et l'état des e-mails arrivent après le
// montage et déplacent la carte « Alertes » : on la ramène à l'écran une fois chargés.
watch([() => status.value !== null, alertsLoaded], async () => {
  if (!showAlerts || route.hash !== '#alertes') return
  await nextTick()
  alertsCard.value?.scrollIntoView?.({ block: 'start' })
})

type Action = 'regenerate' | 'disable' | null

const action = ref<Action>(null)
const password = ref('')
const code = ref('')
const useRecoveryCode = ref(false)
const apiError = ref<string | null>(null)

onMounted(async () => {
  const result = await fetchStatus()
  if (!result.success) {
    apiError.value = result.message ?? 'Une erreur est survenue'
  }
})

function openAction(next: Action): void {
  action.value = next
  password.value = ''
  code.value = ''
  useRecoveryCode.value = false
  apiError.value = null
  clearRecoveryCodes()
}

function cancelAction(): void {
  openAction(null)
}

async function submitAction(): Promise<void> {
  apiError.value = null
  if (!password.value || !code.value.trim()) {
    apiError.value = 'Le mot de passe et le code de vérification sont obligatoires.'
    return
  }

  const payload = {
    password: password.value,
    ...(useRecoveryCode.value ? { recovery_code: code.value.trim() } : { code: code.value.trim() }),
  }

  if (action.value === 'regenerate') {
    const result = await regenerateRecoveryCodes(payload)
    if (!result.success) {
      apiError.value = result.message ?? 'Une erreur est survenue'
      return
    }
    action.value = null
    await fetchStatus()
    return
  }

  if (action.value === 'disable') {
    const result = await disable(payload)
    if (!result.success) {
      apiError.value = result.message ?? 'Une erreur est survenue'
      return
    }
    toast.success('Double authentification désactivée. Vous devrez la réactiver pour continuer.')
    await router.push({ name: 'admin-two-factor-setup' })
  }
}
</script>

<template>
  <div class="space-y-6 max-w-2xl">
    <div>
      <h1 class="text-2xl font-bold text-gray-900 flex items-center gap-2">
        <ShieldCheck class="h-6 w-6 text-primary-600" />
        Sécurité du compte
      </h1>
      <p class="mt-1 text-sm text-gray-500">Gérez la double authentification de votre compte.</p>
    </div>

    <div v-if="isLoading && !status" class="flex justify-center py-8" data-testid="security-loading">
      <Loader2 class="h-8 w-8 text-primary-500 animate-spin" />
    </div>

    <div
      v-if="apiError && !action"
      class="rounded-lg bg-red-50 p-3 border border-red-200"
      role="alert"
      data-testid="api-error"
    >
      <p class="text-sm text-red-700">{{ apiError }}</p>
    </div>

    <div
      v-if="status"
      class="rounded-2xl border border-gray-100 bg-white p-6 shadow-sm space-y-4"
      data-testid="two-factor-card"
    >
      <div class="flex items-center justify-between">
        <h2 class="text-sm font-medium text-gray-900">Application d'authentification (TOTP)</h2>
        <span
          class="text-xs font-medium px-2 py-1 rounded-full"
          :class="status.enabled ? 'bg-green-50 text-green-700' : 'bg-amber-50 text-amber-700'"
          data-testid="two-factor-status"
        >
          {{ status.enabled ? 'Activée' : 'Non activée' }}
        </span>
      </div>

      <template v-if="status.enabled">
        <p class="text-sm text-gray-600" data-testid="recovery-remaining">
          Codes de secours restants : <strong>{{ status.recovery_codes_remaining }}</strong>
        </p>

        <!-- Freshly regenerated codes (shown once) -->
        <AdminRecoveryCodes v-if="recoveryCodes.length > 0" :codes="recoveryCodes" />

        <div v-if="!action" class="flex flex-wrap gap-3">
          <button
            type="button"
            class="inline-flex items-center gap-2 px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition-colors"
            data-testid="regenerate-button"
            @click="openAction('regenerate')"
          >
            <KeyRound class="h-4 w-4" />
            Régénérer les codes de secours
          </button>
          <button
            type="button"
            class="inline-flex items-center gap-2 px-4 py-2 text-sm font-medium text-red-700 bg-red-50 border border-red-200 rounded-lg hover:bg-red-100 transition-colors"
            data-testid="disable-button"
            @click="openAction('disable')"
          >
            Désactiver la double authentification
          </button>
        </div>

        <!-- Re-authentication form -->
        <form v-else class="space-y-4" data-testid="reauth-form" @submit.prevent="submitAction">
          <p class="text-sm text-gray-600">
            {{
              action === 'disable'
                ? 'Désactiver la double authentification vous obligera à la reconfigurer immédiatement. Confirmez avec votre mot de passe et un code.'
                : 'Les anciens codes de secours seront invalidés. Confirmez avec votre mot de passe et un code.'
            }}
          </p>

          <div
            v-if="apiError"
            class="rounded-lg bg-red-50 p-3 border border-red-200"
            role="alert"
            data-testid="api-error"
          >
            <p class="text-sm text-red-700">{{ apiError }}</p>
          </div>

          <FloatingField
            id="admin-security-password"
            v-model="password"
            type="password"
            label="Mot de passe actuel"
            :icon="Lock"
            autocomplete="current-password"
            password-toggle
            required
            data-testid="reauth-password"
          />
          <FloatingField
            id="admin-security-code"
            v-model="code"
            type="text"
            :label="useRecoveryCode ? 'Code de secours' : 'Code de vérification'"
            :icon="KeyRound"
            autocomplete="one-time-code"
            required
            data-testid="reauth-code"
          />
          <button
            type="button"
            class="text-sm text-primary-600 hover:text-primary-700"
            data-testid="reauth-toggle-recovery"
            @click="useRecoveryCode = !useRecoveryCode; code = ''"
          >
            {{ useRecoveryCode ? "Utiliser le code de l'application" : 'Utiliser un code de secours' }}
          </button>

          <div class="flex gap-3">
            <button
              type="submit"
              :disabled="isLoading"
              class="inline-flex items-center gap-2 px-4 py-2 text-sm font-medium text-white rounded-lg disabled:opacity-50 disabled:cursor-not-allowed transition-colors"
              :class="action === 'disable' ? 'bg-red-600 hover:bg-red-700' : 'bg-primary-500 hover:bg-primary-700'"
              data-testid="reauth-submit"
            >
              <Loader2 v-if="isLoading" class="h-4 w-4 animate-spin" />
              {{ action === 'disable' ? 'Désactiver' : 'Régénérer' }}
            </button>
            <button
              type="button"
              class="px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition-colors"
              data-testid="reauth-cancel"
              @click="cancelAction"
            >
              Annuler
            </button>
          </div>
        </form>
      </template>

      <template v-else>
        <p class="text-sm text-gray-600">
          La double authentification n'est pas activée sur votre compte.
        </p>
        <button
          type="button"
          class="px-4 py-2 text-sm font-medium text-white bg-primary-500 rounded-lg hover:bg-primary-700 transition-colors"
          data-testid="go-setup-button"
          @click="router.push({ name: 'admin-two-factor-setup' })"
        >
          Activer la double authentification
        </button>
      </template>
    </div>

    <!-- Alertes de panne : bascule de l'appareil + état de l'envoi d'e-mails -->
    <section
      v-if="showAlerts && adminPush"
      id="alertes"
      ref="alertsCard"
      class="rounded-2xl border border-gray-100 bg-white p-6 shadow-sm space-y-4 scroll-mt-6"
      aria-labelledby="alertes-title"
      data-testid="alerts-card"
    >
      <h2 id="alertes-title" class="text-sm font-medium text-gray-900">Alertes</h2>

      <PushToggle
        :push="adminPush"
        label="Alertes sur cet appareil"
        description="Une notification dès qu'une panne est détectée, même back-office fermé."
        enabled-toast="Alertes activées sur cet appareil"
        disabled-toast="Alertes désactivées sur cet appareil"
        error-toast="Impossible d'activer les alertes. Réessayez dans un instant."
        bare
        @change="refreshAlerts"
      />

      <div class="border-t border-gray-100 pt-4" data-testid="alerts-mail-status">
        <p class="text-sm font-medium text-gray-900">Envoi d'e-mails</p>

        <div
          v-if="alertsLoaded && mail?.state === 'outage'"
          class="mt-1 space-y-1"
        >
          <p
            class="flex items-center gap-1.5 text-sm font-medium text-red-700"
            data-testid="alerts-mail-outage"
          >
            <AlertTriangle class="h-4 w-4 shrink-0" aria-hidden="true" />
            <span>{{ mail.started_at ? `En panne depuis le ${formatAlertDate(mail.started_at)}` : 'En panne' }}</span>
          </p>
          <p class="text-sm text-gray-600" data-testid="alerts-mail-last-failure">
            <template v-if="mail.last_failure_at">Dernier refus le {{ formatAlertDate(mail.last_failure_at) }}. </template>{{ formatRefusedCount(mail.failure_count) }}.
          </p>
          <p
            v-if="mail.last_error"
            class="font-mono text-xs text-gray-500 break-words"
            translate="no"
            data-testid="alerts-mail-error-detail"
          >{{ mail.last_error }}</p>
        </div>

        <p
          v-else-if="alertsLoaded"
          class="mt-1 flex items-center gap-1.5 text-sm text-gray-600"
          data-testid="alerts-mail-ok"
        >
          <Check class="h-4 w-4 shrink-0" aria-hidden="true" />
          <span>Fonctionne</span>
        </p>

        <div
          v-else-if="alertsLoadError"
          class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-2"
          role="alert"
          data-testid="alerts-mail-load-error"
        >
          <p class="text-sm text-gray-600">Impossible de charger l'état des alertes.</p>
          <button
            type="button"
            class="inline-flex items-center px-3 py-1 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-2 pointer-coarse:min-h-11"
            data-testid="alerts-mail-retry"
            @click="retryAlerts"
          >
            Réessayer
          </button>
        </div>

        <div
          v-else
          class="mt-1 h-5 w-40 max-w-full rounded bg-gray-100 animate-pulse motion-reduce:animate-none"
          aria-hidden="true"
          data-testid="alerts-mail-skeleton"
        />
      </div>
    </section>
  </div>
</template>
