<script setup lang="ts">
/**
 * DataPrivacySection - User data rights (Art. 437-443 Code du Numerique)
 * Provides: data export (portability) and account deletion (right to be forgotten)
 */
import { computed, nextTick, onMounted, ref } from 'vue'
import { isNavigationFailure, useRouter } from 'vue-router'
import { Download, Trash2, AlertTriangle, Loader2, Eye, X } from 'lucide-vue-next'
import apiClient, { getCsrfCookie } from '@/services/apiClient'
import { formatApiError } from '@/services/errorFormatter'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { formatMoney } from '@/utils/money'
import { takeGoogleReauthTicket } from '@/features/auth/googleReauth'
import GoogleSignInButton from '@/features/auth/components/GoogleSignInButton.vue'

interface DeleteAccountResponse {
  message?: string
  warning?: string | null
}

/** Solde sous le minimum de retrait, auquel la personne peut renoncer. Les deux montants viennent du serveur. */
interface WaivableBalance {
  amount: number
  minimum: number
}

const router = useRouter()
const authStore = useAuthStore()
const toast = useToast()

// Export state
const isExporting = ref(false)

// Deletion is confirmed with the password, or — for an account created through
// Google, which has none — with a fresh Google re-authentication ticket.
const hasPassword = computed(() => authStore.hasPassword)

// Set when we come back from the Google re-authentication round-trip.
const reauthToken = ref<string | null>(null)

// Delete state
const showDeleteDialog = ref(false)
const deletePassword = ref('')
const deleteError = ref<string | null>(null)
const isDeleting = ref(false)

const waivableBalance = ref<WaivableBalance | null>(null)
const acceptsWaiver = ref(false)
const waiverError = ref<string | null>(null)
const waiverCheckbox = ref<HTMLInputElement | null>(null)

async function handleExport() {
  isExporting.value = true
  try {
    const response = await apiClient.get('/user/data-export')
    const jsonStr = JSON.stringify(response.data.data, null, 2)
    const blob = new Blob([jsonStr], { type: 'application/json' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `weact-mes-donnees-${new Date().toISOString().slice(0, 10)}.json`
    document.body.appendChild(a)
    a.click()
    document.body.removeChild(a)
    URL.revokeObjectURL(url)
    toast.success('Vos données ont été exportées avec succès.')
  } catch {
    toast.error('Erreur lors de l\'export. Veuillez réessayer.')
  } finally {
    isExporting.value = false
  }
}

// Coming back from Google: pick the ticket up and reopen the dialog where the
// user left it. Taking it clears the storage — one confirmation, one use.
onMounted(() => {
  const token = takeGoogleReauthTicket('delete_account', authStore.user?.id)

  if (token !== null) {
    reauthToken.value = token
    showDeleteDialog.value = true
    void loadWaivableBalance()
  }
})

function openDeleteDialog() {
  showDeleteDialog.value = true
  deletePassword.value = ''
  deleteError.value = null
  offerWaiver(null)
  void loadWaivableBalance()
}

function closeDeleteDialog() {
  showDeleteDialog.value = false
  deletePassword.value = ''
  deleteError.value = null
  reauthToken.value = null
  offerWaiver(null)
}

// Toujours décochée : on ne renonce qu'au montant affiché.
function offerWaiver(balance: WaivableBalance | null) {
  waivableBalance.value = balance
  acceptsWaiver.value = false
  waiverError.value = null
}

// Sans réponse, pas de case : le serveur refuse alors la suppression en rendant le montant.
async function loadWaivableBalance() {
  try {
    const response = await apiClient.get<{ data: { waivable_balance: WaivableBalance | null } }>('/wallet')
    if (showDeleteDialog.value) offerWaiver(response.data.data.waivable_balance)
  } catch {
    // Voir plus haut.
  }
}

/** Refus du serveur qui porte sur le solde ; `undefined` pour tout autre échec. */
function waivableBalanceFrom(err: unknown): WaivableBalance | null | undefined {
  const error = (err as { response?: { data?: { error?: { code?: string; details?: { waivable_balance?: WaivableBalance | null } } } } })
    ?.response?.data?.error

  return error?.code === 'BALANCE_WAIVER_REQUIRED' ? (error.details?.waivable_balance ?? null) : undefined
}

// Leaves the page for good once the session is gone. The leave guard of the page
// we are on (or any aborted navigation) must never keep a deleted user here.
async function goHomeLoggedOut() {
  try {
    const failure = await router.replace({ name: 'home' })
    if (isNavigationFailure(failure)) window.location.assign('/')
  } catch {
    window.location.assign('/')
  }
}

function isUnauthenticated(err: unknown): boolean {
  return (err as { response?: { status?: number } })?.response?.status === 401
}

async function handleDelete() {
  if (isDeleting.value) return

  if (reauthToken.value === null && !deletePassword.value) {
    deleteError.value = 'Veuillez entrer votre mot de passe.'
    return
  }

  isDeleting.value = true
  deleteError.value = null
  waiverError.value = null

  try {
    await getCsrfCookie()
    const response = await apiClient.delete<DeleteAccountResponse>('/user/account', {
      data: {
        ...(reauthToken.value !== null
          ? { reauth_token: reauthToken.value }
          : { password: deletePassword.value }),
        ...(acceptsWaiver.value && waivableBalance.value ? { waived_balance: waivableBalance.value.amount } : {}),
      },
    })

    closeDeleteDialog()
    authStore.clearAuth()
    await goHomeLoggedOut()
    toast.success(response.data.message || 'Votre compte a été supprimé. Vos données ont été anonymisées.')
    if (response.data.warning) {
      toast.warning(response.data.warning, { duration: 7000 })
    }
  } catch (err) {
    // Session already gone (account deleted in another tab, token expired): the
    // account may no longer exist, so log out rather than show a raw 401.
    if (isUnauthenticated(err)) {
      closeDeleteDialog()
      authStore.clearAuth()
      await goHomeLoggedOut()
      toast.info('Votre session a expiré. Reconnectez-vous si votre compte existe encore.')
      return
    }
    const offered = waivableBalanceFrom(err)
    if (offered) {
      offerWaiver(offered)
      waiverError.value = formatApiError(err)
      // La confirmation Google reste valable : le serveur a refusé avant de la consommer.
      await nextTick()
      waiverCheckbox.value?.focus()
      return
    }
    // Le solde est retombé à zéro ou peut être retiré : la case n'a plus d'objet.
    if (offered === null) offerWaiver(null)

    deleteError.value = formatApiError(err, 'Erreur lors de la suppression. Vérifiez votre mot de passe.')
    // A spent or expired ticket must not be retried: send the user back through
    // the Google confirmation.
    reauthToken.value = null
  } finally {
    isDeleting.value = false
  }
}
</script>

<template>
  <div class="space-y-4">
    <div class="flex items-center gap-2 mb-2">
      <Eye :size="18" class="text-teal-600" />
      <h2 class="text-base font-medium text-gray-900">Mes données personnelles</h2>
    </div>
    <p class="text-xs text-gray-500 leading-relaxed">
      Conformément aux articles 437 à 443 du Code du Numérique du Bénin, vous disposez d'un droit d'accès,
      de portabilité et de suppression de vos données personnelles.
    </p>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
      <!-- Export button -->
      <button
        @click="handleExport"
        :disabled="isExporting"
        class="flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-medium text-[#198496] bg-[#198496]/5 border border-[#198496]/15 rounded-lg hover:bg-[#198496]/10 transition-colors disabled:opacity-50 cursor-pointer"
      >
        <Loader2 v-if="isExporting" :size="16" class="animate-spin" />
        <Download v-else :size="16" />
        Télécharger mes données
      </button>

      <!-- Delete button -->
      <button
        @click="openDeleteDialog"
        class="flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-medium text-red-600 bg-red-50 border border-red-100 rounded-lg hover:bg-red-100 transition-colors cursor-pointer"
        data-testid="delete-account-button"
      >
        <Trash2 :size="16" />
        Supprimer mon compte
      </button>
    </div>
  </div>

  <!-- Delete confirmation dialog -->
  <Teleport to="body">
    <div
      v-if="showDeleteDialog"
      class="fixed inset-0 z-[9999] flex items-center justify-center p-4"
    >
      <div class="absolute inset-0 bg-black/50" @click="closeDeleteDialog" />

      <div class="relative bg-white rounded-lg shadow-xl max-w-md w-full">
        <!-- Header -->
        <div class="flex items-center justify-between p-4 border-b border-gray-100">
          <div class="flex items-center gap-2 text-red-600">
            <AlertTriangle :size="18" />
            <h3 class="text-sm font-semibold">Supprimer mon compte</h3>
          </div>
          <button @click="closeDeleteDialog" class="p-1 text-gray-400 hover:text-gray-600 cursor-pointer">
            <X :size="18" />
          </button>
        </div>

        <!-- Body -->
        <div class="p-4 space-y-4">
          <div class="p-3 bg-red-50 rounded-md border border-red-100">
            <p class="text-xs text-red-700 leading-relaxed font-medium">
              Cette action est irréversible. Votre compte sera désactivé et vos données personnelles seront anonymisées :
            </p>
            <ul class="mt-2 text-xs text-red-600 space-y-1 list-disc pl-4">
              <li>Votre profil ne sera plus visible publiquement</li>
              <li>Votre nom, email et informations personnelles seront anonymisés</li>
              <li>Vos photos et vidéos seront supprimées</li>
              <li>Vous ne pourrez plus vous connecter</li>
              <li>L'historique des transactions sera conservé (obligation légale de 10 ans)</li>
            </ul>
          </div>

          <div v-if="waivableBalance && (hasPassword || reauthToken !== null)" data-testid="waive-balance">
            <label class="flex items-start gap-2.5 py-1 cursor-pointer">
              <input
                ref="waiverCheckbox"
                v-model="acceptsWaiver"
                type="checkbox"
                name="waive_balance"
                class="mt-0.5 h-4 w-4 rounded border-gray-300 text-red-600 focus:ring-2 focus:ring-red-400 cursor-pointer"
                aria-describedby="waive-balance-help waive-balance-error"
                :aria-invalid="waiverError !== null"
                data-testid="waive-balance-checkbox"
              />
              <span class="text-sm text-gray-900">Je renonce à mes {{ formatMoney(waivableBalance.amount) }}</span>
            </label>
            <p id="waive-balance-help" class="ml-6 text-xs text-gray-600 leading-relaxed">
              Cette somme ne peut pas vous être versée&nbsp;: le minimum de retrait est de
              {{ formatMoney(waivableBalance.minimum) }}.
            </p>
            <p
              id="waive-balance-error"
              class="ml-6 text-xs text-red-600"
              :class="{ 'mt-1': waiverError }"
              role="alert"
              data-testid="waive-balance-error"
            >{{ waiverError }}</p>
          </div>

          <div v-if="reauthToken !== null" data-testid="delete-reauth-confirmed">
            <p class="text-xs text-green-700 leading-relaxed">
              Identité confirmée avec Google. Vous pouvez supprimer votre compte.
            </p>
            <p v-if="deleteError" class="mt-1 text-xs text-red-500">{{ deleteError }}</p>
          </div>

          <div v-else-if="!hasPassword" data-testid="delete-requires-reauth">
            <p class="text-xs text-gray-700 leading-relaxed mb-3">
              Vous vous connectez avec Google. Confirmez votre identité pour continuer — ou
              définissez un mot de passe dans la section « Définir un mot de passe ».
            </p>
            <GoogleSignInButton
              intent="reauth"
              reauth-purpose="delete_account"
              label="Confirmer avec Google"
            />
            <p v-if="deleteError" class="mt-1 text-xs text-red-500">{{ deleteError }}</p>
          </div>

          <div v-else>
            <label for="delete-password" class="block text-xs font-medium text-gray-700 mb-1">
              Confirmez avec votre mot de passe
            </label>
            <input
              id="delete-password"
              v-model="deletePassword"
              type="password"
              name="delete_account_password"
              autocomplete="current-password"
              class="w-full px-3 py-2 text-sm border border-gray-300 rounded-md focus:ring-2 focus:ring-red-300 focus:border-red-400 outline-none"
              placeholder="Votre mot de passe actuel"
              @keyup.enter="handleDelete"
            />
            <p v-if="deleteError" class="mt-1 text-xs text-red-500">{{ deleteError }}</p>
          </div>
        </div>

        <!-- Footer -->
        <div class="flex items-center justify-end gap-2 p-4 border-t border-gray-100">
          <button
            @click="closeDeleteDialog"
            class="px-3 py-1.5 text-xs font-medium text-gray-700 bg-gray-100 rounded hover:bg-gray-200 transition-colors cursor-pointer"
          >
            Annuler
          </button>
          <button
            v-if="hasPassword || reauthToken !== null"
            @click="handleDelete"
            :disabled="isDeleting || (reauthToken === null && !deletePassword)"
            class="px-3 py-1.5 text-xs font-medium text-white bg-red-600 rounded hover:bg-red-700 transition-colors disabled:opacity-50 cursor-pointer"
            data-testid="confirm-delete-button"
          >
            <span v-if="isDeleting" class="flex items-center gap-1">
              <Loader2 :size="14" class="animate-spin" />
              Suppression...
            </span>
            <span v-else>Supprimer définitivement</span>
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
