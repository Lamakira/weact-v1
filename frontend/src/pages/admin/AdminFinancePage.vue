<script setup lang="ts">
import { formatMoney } from '@/utils/money'
import { onMounted } from 'vue'
import {
  RefreshCw,
  Wallet,
  TrendingUp,
  ArrowDownLeft,
  Landmark,
  Users,
  Lock,
  BarChart3,
  AlertCircle,
} from 'lucide-vue-next'
import { Badge } from '@/components/ui/badge'
import { useAdminFinance } from '@/features/admin/composables/useAdminFinance'
import { useToast } from '@/composables/useToast'
import AdminWithdrawalRequestsTable from '@/features/admin/components/AdminWithdrawalRequestsTable.vue'
import { Skeleton } from '@/components/ui/skeleton'

const toast = useToast()

const {
  overview,
  withdrawals,
  withdrawalRequests,
  withdrawalRequestsPagination,
  currentWithdrawalRequestsStatus,
  isLoadingOverview,
  isLoadingWithdrawals,
  isLoadingWithdrawalRequests,
  isSubmittingWithdrawalRequest,
  error,
  withdrawalRequestError,
  withdrawalRequestSuccess,
  fetchOverview,
  fetchWithdrawals,
  fetchWithdrawalRequests,
  approveWithdrawalRequest,
  rejectWithdrawalRequest,
} = useAdminFinance()

onMounted(() => {
  fetchOverview()
  fetchWithdrawals()
  fetchWithdrawalRequests()
})

// Confirmation par toast (le bandeau inline du tableau a été retiré). Le message
// serveur reste la source de vérité — il précise le montant traité ; on ne
// retombe sur un libellé générique que s'il est absent. En cas d'échec, le
// composable remplit withdrawalRequestError et le tableau l'affiche inline :
// une erreur doit rester à l'écran, contrairement à une confirmation.
async function handleApproveWithdrawalRequest(id: string): Promise<void> {
  if (await approveWithdrawalRequest(id)) {
    toast.success(withdrawalRequestSuccess.value ?? 'Demande de retrait approuvée.')
  }
}

async function handleRejectWithdrawalRequest(id: string, notes: string): Promise<void> {
  if (await rejectWithdrawalRequest(id, notes)) {
    toast.success(withdrawalRequestSuccess.value ?? 'Demande de retrait rejetée.')
  }
}

function formatDate(iso: string): string {
  return new Intl.DateTimeFormat('fr-FR', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(new Date(iso))
}

function handleRefresh(): void {
  fetchOverview()
  fetchWithdrawals()
  fetchWithdrawalRequests(currentWithdrawalRequestsStatus.value)
}
</script>

<template>
  <div class="space-y-6">
    <!-- Header -->
    <div class="flex items-center justify-between">
      <div>
        <h1 class="text-2xl font-bold text-gray-900">Vue financière</h1>
        <p class="mt-1 text-sm text-gray-500">Suivi en temps réel des flux financiers de la plateforme</p>
      </div>
      <button
        type="button"
        class="inline-flex items-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 shadow-sm transition hover:bg-gray-50 disabled:opacity-50"
        :disabled="isLoadingOverview"
        @click="handleRefresh"
      >
        <RefreshCw class="h-4 w-4" :class="{ 'animate-spin': isLoadingOverview }" />
        Actualiser
      </button>
    </div>

    <!-- Error -->
    <div
      v-if="error"
      class="flex items-center gap-3 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700"
    >
      <AlertCircle class="h-5 w-5 shrink-0" />
      {{ error }}
    </div>

    <!-- Main 3 Financial Cards -->
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">

      <!-- Rétractable -->
      <div class="rounded-2xl border border-green-100 bg-gradient-to-br from-green-50 to-white p-6 shadow-sm">
        <div class="flex items-start justify-between">
          <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-green-100">
            <Wallet class="h-6 w-6 text-green-600" />
          </div>
          <span class="rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-medium text-green-700">Disponible</span>
        </div>
        <div class="mt-4">
          <Skeleton v-if="isLoadingOverview" class="h-8 w-40" />
          <p v-else class="text-2xl font-bold text-gray-900">
            {{ formatMoney(overview?.retirable.amount ?? 0) }}
          </p>
          <p class="mt-1 text-sm text-gray-500">Soldes wallets (Faces + Producers)</p>
          <div v-if="overview && !isLoadingOverview" class="mt-3 space-y-1.5">
            <div class="flex items-center justify-between text-xs">
              <span class="flex items-center gap-1 text-gray-500"><Users class="h-3 w-3" /> Faces</span>
              <span class="font-medium text-gray-700">{{ formatMoney(overview.retirable.face_balance) }}</span>
            </div>
            <div class="flex items-center justify-between text-xs">
              <span class="flex items-center gap-1 text-gray-500"><Wallet class="h-3 w-3" /> Producers</span>
              <span class="font-medium text-gray-700">{{ formatMoney(overview.retirable.producer_balance) }}</span>
            </div>
          </div>
        </div>
      </div>

      <!-- Appartient aux Faces -->
      <div class="rounded-2xl border border-blue-100 bg-gradient-to-br from-blue-50 to-white p-6 shadow-sm">
        <div class="flex items-start justify-between">
          <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-blue-100">
            <Users class="h-6 w-6 text-blue-600" />
          </div>
          <span class="rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-medium text-blue-700">Faces</span>
        </div>
        <div class="mt-4">
          <Skeleton v-if="isLoadingOverview" class="h-8 w-40" />
          <p v-else class="text-2xl font-bold text-gray-900">
            {{ formatMoney(overview?.faces.amount ?? 0) }}
          </p>
          <p class="mt-1 text-sm text-gray-500">Total appartenant aux Faces</p>
          <!-- Breakdown -->
          <div v-if="overview && !isLoadingOverview" class="mt-3 space-y-1.5">
            <div class="flex items-center justify-between text-xs">
              <span class="flex items-center gap-1 text-gray-500"><Wallet class="h-3 w-3" /> Wallets</span>
              <span class="font-medium text-gray-700">{{ formatMoney(overview.faces.wallet_balance) }}</span>
            </div>
            <div class="flex items-center justify-between text-xs">
              <span class="flex items-center gap-1 text-gray-500"><Lock class="h-3 w-3" /> Escrow bookings</span>
              <span class="font-medium text-gray-700">{{ formatMoney(overview.faces.escrow_booking) }}</span>
            </div>
            <div class="flex items-center justify-between text-xs">
              <span class="flex items-center gap-1 text-gray-500"><Lock class="h-3 w-3" /> Escrow missions</span>
              <span class="font-medium text-gray-700">{{ formatMoney(overview.faces.escrow_mission) }}</span>
            </div>
          </div>
        </div>
      </div>

      <!-- Revenus plateforme -->
      <div class="rounded-2xl border border-violet-100 bg-gradient-to-br from-violet-50 to-white p-6 shadow-sm">
        <div class="flex items-start justify-between">
          <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-violet-100">
            <TrendingUp class="h-6 w-6 text-violet-600" />
          </div>
          <span class="rounded-full bg-violet-100 px-2.5 py-0.5 text-xs font-medium text-violet-700">Revenus</span>
        </div>
        <div class="mt-4">
          <Skeleton v-if="isLoadingOverview" class="h-8 w-40" />
          <p v-else class="text-2xl font-bold text-gray-900">
            {{ formatMoney(overview?.platform.amount ?? 0) }}
          </p>
          <p class="mt-1 text-sm text-gray-500">Commissions encaissées</p>
          <!-- Breakdown -->
          <div v-if="overview && !isLoadingOverview" class="mt-3 space-y-1.5">
            <div class="flex items-center justify-between text-xs">
              <span class="text-gray-500">Via bookings</span>
              <span class="font-medium text-gray-700">{{ formatMoney(overview.platform.from_bookings) }}</span>
            </div>
            <div class="flex items-center justify-between text-xs">
              <span class="text-gray-500">Via missions</span>
              <span class="font-medium text-gray-700">{{ formatMoney(overview.platform.from_missions) }}</span>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Secondary Stats -->
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">

      <!-- Volume total -->
      <div class="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
        <div class="flex items-center gap-3">
          <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-amber-50">
            <BarChart3 class="h-5 w-5 text-amber-500" />
          </div>
          <div>
            <p class="text-xs text-gray-500 uppercase tracking-wider">Volume total traité</p>
            <Skeleton v-if="isLoadingOverview" class="mt-1 h-6 w-32" />
            <p v-else class="text-lg font-bold text-gray-900">{{ formatMoney(overview?.volume.total ?? 0) }}</p>
          </div>
        </div>
        <div v-if="overview && !isLoadingOverview" class="mt-3 flex gap-6 border-t border-gray-50 pt-3">
          <div class="text-xs">
            <span class="text-gray-400">Bookings</span>
            <p class="font-semibold text-gray-700">{{ formatMoney(overview.volume.bookings) }}</p>
          </div>
          <div class="text-xs">
            <span class="text-gray-400">Missions</span>
            <p class="font-semibold text-gray-700">{{ formatMoney(overview.volume.missions) }}</p>
          </div>
        </div>
      </div>

      <!-- Retraits -->
      <div class="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
        <div class="flex items-center gap-3">
          <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-orange-50">
            <ArrowDownLeft class="h-5 w-5 text-orange-500" />
          </div>
          <div>
            <p class="text-xs text-gray-500 uppercase tracking-wider">Retraits effectués</p>
            <Skeleton v-if="isLoadingOverview" class="mt-1 h-6 w-32" />
            <p v-else class="text-lg font-bold text-gray-900">{{ formatMoney(overview?.withdrawals.total_amount ?? 0) }}</p>
          </div>
        </div>
        <div v-if="overview && !isLoadingOverview" class="mt-3 border-t border-gray-50 pt-3">
          <p class="text-xs text-gray-500">
            <span class="font-semibold text-gray-700">{{ overview.withdrawals.count }}</span>
            retrait{{ overview.withdrawals.count > 1 ? 's' : '' }} complété{{ overview.withdrawals.count > 1 ? 's' : '' }}
          </p>
          <p v-if="overview.waived_balances.count > 0" class="mt-1 text-xs text-gray-500" data-testid="waived-balances">
            À part&nbsp;: <span class="font-semibold text-gray-700">{{ formatMoney(overview.waived_balances.total_amount) }}</span>
            de petits soldes abandonnés à la suppression d'un compte
          </p>
        </div>
      </div>

      <!-- Solde FedaPay -->
      <div class="rounded-2xl border border-teal-100 bg-white p-5 shadow-sm">
        <div class="flex items-center gap-3">
          <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-teal-50">
            <Landmark class="h-5 w-5 text-teal-600" />
          </div>
          <div class="min-w-0">
            <p class="text-xs text-gray-500 uppercase tracking-wider">Solde FedaPay</p>
            <Skeleton v-if="isLoadingOverview" class="mt-1 h-6 w-32" />
            <p v-else class="text-lg font-bold text-gray-900">
              {{
                overview?.fedapay_balance.available
                  ? formatMoney(overview?.fedapay_balance.total_amount ?? 0)
                  : 'Indisponible'
              }}
            </p>
          </div>
        </div>
        <div v-if="overview && !isLoadingOverview" class="mt-3 border-t border-gray-50 pt-3">
          <p v-if="overview.fedapay_balance.available" class="text-xs text-gray-500">
            Mis à jour le {{ formatDate(overview.fedapay_balance.refreshed_at) }}
          </p>
          <p v-else class="text-xs text-red-600">
            {{ overview.fedapay_balance.error }}
          </p>
        </div>
      </div>
    </div>

    <div class="space-y-4">
      <div class="flex items-center gap-3">
        <h2 class="text-lg font-semibold text-gray-900">Demandes de retrait en attente</h2>
        <Badge
          v-if="(overview?.withdrawal_requests.pending_count ?? 0) > 0"
          variant="destructive"
        >
          {{ overview?.withdrawal_requests.pending_count }} en attente
        </Badge>
      </div>

      <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <div class="rounded-2xl border border-red-100 bg-gradient-to-br from-red-50 to-white p-5 shadow-sm">
          <p class="text-xs uppercase tracking-wider text-red-500">Volume en attente</p>
          <Skeleton v-if="isLoadingOverview" class="mt-2 h-8 w-36" />
          <p v-else class="mt-2 text-2xl font-bold text-gray-900">
            {{ formatMoney(overview?.withdrawal_requests.pending_amount ?? 0) }}
          </p>
          <p class="mt-2 text-sm text-gray-500">Montant cumulé des retraits manuels pas encore traités.</p>
        </div>

        <div class="rounded-2xl border border-amber-100 bg-gradient-to-br from-amber-50 to-white p-5 shadow-sm">
          <p class="text-xs uppercase tracking-wider text-amber-600">Charge opérationnelle</p>
          <Skeleton v-if="isLoadingOverview" class="mt-2 h-8 w-24" />
          <p v-else class="mt-2 text-2xl font-bold text-gray-900">
            {{ overview?.withdrawal_requests.pending_count ?? 0 }}
          </p>
          <p class="mt-2 text-sm text-gray-500">
            Demande{{ (overview?.withdrawal_requests.pending_count ?? 0) > 1 ? 's' : '' }} à traiter dans le panel admin.
          </p>
        </div>
      </div>

      <AdminWithdrawalRequestsTable
        :requests="withdrawalRequests"
        :pagination="withdrawalRequestsPagination"
        :selected-status="currentWithdrawalRequestsStatus"
        :is-loading="isLoadingWithdrawalRequests"
        :is-submitting="isSubmittingWithdrawalRequest"
        :error="withdrawalRequestError"
        @refresh="fetchWithdrawalRequests(currentWithdrawalRequestsStatus)"
        @status-change="fetchWithdrawalRequests($event, 1)"
        @page-change="fetchWithdrawalRequests(currentWithdrawalRequestsStatus, $event)"
        @approve="handleApproveWithdrawalRequest"
        @reject="handleRejectWithdrawalRequest"
      />
    </div>

    <!-- Recent Withdrawals Table -->
    <div class="rounded-2xl border border-gray-100 bg-white shadow-sm">
      <div class="border-b border-gray-100 px-6 py-4">
        <h2 class="text-base font-semibold text-gray-900">Retraits récents</h2>
        <p class="mt-0.5 text-sm text-gray-500">Les 20 derniers retraits complétés</p>
      </div>

      <!-- Loading -->
      <div v-if="isLoadingWithdrawals" class="space-y-3 p-6">
        <Skeleton v-for="i in 5" :key="i" class="h-10 w-full" />
      </div>

      <!-- Empty -->
      <div v-else-if="withdrawals.length === 0" class="px-6 py-12 text-center text-sm text-gray-400">
        Aucun retrait enregistré.
      </div>

      <!-- Table -->
      <div v-else class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead>
            <tr class="border-b border-gray-50 bg-gray-50/50">
              <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Date</th>
              <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Utilisateur</th>
              <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Description</th>
              <th class="px-6 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500">Montant</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-50">
            <tr
              v-for="tx in withdrawals"
              :key="tx.id"
              class="transition-colors hover:bg-gray-50/50"
            >
              <td class="whitespace-nowrap px-6 py-3 text-gray-500">{{ formatDate(tx.created_at) }}</td>
              <td class="px-6 py-3 text-gray-700">{{ tx.user_email ?? '—' }}</td>
              <td class="px-6 py-3 text-gray-500">{{ tx.description }}</td>
              <td class="whitespace-nowrap px-6 py-3 text-right font-semibold text-orange-600">
                − {{ formatMoney(tx.amount) }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>
