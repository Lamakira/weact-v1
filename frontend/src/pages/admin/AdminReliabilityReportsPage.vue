<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { isAxiosError } from 'axios'
import { CircleCheck, CloudOff, RefreshCw } from 'lucide-vue-next'
import { useToast } from '@/composables/useToast'
import AdminReliabilityReportDialog from '@/features/admin/components/AdminReliabilityReportDialog.vue'
import AdminSupplementCancelDialog from '@/features/admin/components/AdminSupplementCancelDialog.vue'
import { useAdminReliabilityReportCount } from '@/features/admin/composables/useAdminReliabilityReportCount'
import {
  adminReliabilityReportsApi,
  type AdminReliabilityReport,
  type ReliabilityReportDecision,
} from '@/features/admin/services/adminReliabilityReportsApi'
import { formatMoney } from '@/utils/money'

/**
 * Signalements de fiabilité (#317, maquettes A3, A4 et A7) : les ouverts d'abord, puis les
 * derniers classés. `?signalement=` ouvre le classement (survit au rechargement et au partage).
 */
const NOT_SAVED = 'Le classement n\'a pas été enregistré. Vérifiez votre connexion, puis réessayez.'
const NOT_CANCELLED = 'L\'annulation n\'a pas été enregistrée. Vérifiez votre connexion, puis réessayez.'
const HOUR_MS = 60 * 60 * 1000

const route = useRoute()
const router = useRouter()
const toast = useToast()
const count = useAdminReliabilityReportCount()

const reports = ref<AdminReliabilityReport[]>([])
const isLoaded = ref(false)
const hasFailed = ref(false)
const isDeciding = ref(false)
const submitError = ref<string | null>(null)
const isCancelOpen = ref(false)
const isCancelling = ref(false)
const cancelNoteError = ref<string | null>(null)
const titleRef = ref<HTMLHeadingElement | null>(null)

const isLoading = computed(() => !isLoaded.value && !hasFailed.value)
const openCount = computed(() => reports.value.filter((report) => report.status === 'open').length)
const selected = computed(() => {
  const id = route.query.signalement
  return typeof id === 'string' ? (reports.value.find((report) => report.id === id) ?? null) : null
})

onMounted(load)

// Un écart classé ailleurs change la sanction annoncée : relu à chaque ouverture, la saisie reste.
watch(
  () => route.query.signalement,
  (id) => {
    isCancelOpen.value = false
    if (typeof id === 'string' && isLoaded.value) void load()
  },
)

let latestRequest = 0

async function load(): Promise<void> {
  const request = ++latestRequest
  hasFailed.value = false
  try {
    const { data, meta } = await adminReliabilityReportsApi.getReports()
    if (request !== latestRequest) return
    reports.value = data
    count.set(meta.open)
    isLoaded.value = true
  } catch {
    if (request === latestRequest) hasFailed.value = !isLoaded.value
  }
}

/** Ancienneté du signalement : « Il y a 2 h », « Il y a 1 jour ». */
function age(iso: string): string {
  const hours = Math.floor((Date.now() - new Date(iso).getTime()) / HOUR_MS)
  if (hours < 1) return 'Il y a moins d\'1\u00A0h'
  if (hours < 24) return `Il y a ${hours}\u00A0h`
  const days = Math.floor(hours / 24)
  return days === 1 ? 'Il y a 1\u00A0jour' : `Il y a ${days}\u00A0jours`
}

function dealName(report: AdminReliabilityReport): string {
  return report.deal?.product_name || (report.deal ? report.deal.kind_label : 'Deal supprimé')
}

function value(report: AdminReliabilityReport): string {
  return report.declared_value === null ? 'Non renseignée' : formatMoney(report.declared_value)
}

/** « 0 écart sur 12 mois », « 2 écarts sur 12 mois » (#318). */
function gapsLabel(report: AdminReliabilityReport): string {
  return `${report.gaps_in_window}\u00A0écart${report.gaps_in_window > 1 ? 's' : ''} sur 12\u00A0mois`
}

/** État rendu par le serveur après une action : une relecture partie avant ne l'écrase pas. */
function replace(updated: AdminReliabilityReport): void {
  latestRequest += 1
  const wasOpen = reports.value.some((report) => report.id === updated.id && report.status === 'open')
  if (wasOpen && updated.status !== 'open' && count.openCount.value !== null) {
    count.set(Math.max(0, count.openCount.value - 1))
  }
  reports.value = reports.value.map((report) => (report.id === updated.id ? updated : report))
}

async function close(): Promise<void> {
  submitError.value = null
  await router.replace({ query: {} })
}

async function decide(status: ReliabilityReportDecision, note: string, actualValue: number | null): Promise<void> {
  if (selected.value === null) return
  const id = selected.value.id
  isDeciding.value = true
  submitError.value = null
  try {
    replace(await adminReliabilityReportsApi.decide(id, status, note, actualValue))
    toast.success('Signalement classé')
    await close()
    // Les écarts sur 12 mois des autres signalements du même Producteur ont changé : liste relue.
    await load()
    await nextTick()
    titleRef.value?.focus()
  } catch (error) {
    const payload = isAxiosError<{ errors?: Record<string, string[]>; error?: { message?: string; report?: AdminReliabilityReport } }>(error)
      ? error.response?.data
      : undefined
    // Déjà classé par un autre administrateur : la fenêtre montre le classement existant.
    if (payload?.error?.report) {
      replace(payload.error.report)
      void load()
    }
    submitError.value = payload?.error?.message
      ?? payload?.errors?.status?.[0]
      ?? payload?.errors?.actual_value?.[0]
      ?? payload?.errors?.note?.[0]
      ?? NOT_SAVED
  } finally {
    isDeciding.value = false
  }
}

function openCancel(): void {
  submitError.value = null
  cancelNoteError.value = null
  isCancelOpen.value = true
}

function closeCancel(): void {
  submitError.value = null
  isCancelOpen.value = false
}

async function cancelSupplement(note: string): Promise<void> {
  if (selected.value === null || isCancelling.value) return
  isCancelling.value = true
  submitError.value = null
  cancelNoteError.value = null
  try {
    const updated = await adminReliabilityReportsApi.cancelSupplement(selected.value.id, note)
    isCancelOpen.value = false
    replace(updated)
    toast.success('Complément annulé')
  } catch (error) {
    const payload = isAxiosError<{ errors?: Record<string, string[]>; error?: { message?: string; report?: AdminReliabilityReport } }>(error)
      ? error.response?.data
      : undefined
    cancelNoteError.value = payload?.errors?.note?.[0] ?? null
    // Payé ou annulé entre-temps : la fiche montre l'état actuel et le refus.
    if (payload?.error?.report) {
      isCancelOpen.value = false
      replace(payload.error.report)
    }
    if (cancelNoteError.value === null) submitError.value = payload?.error?.message ?? NOT_CANCELLED
  } finally {
    isCancelling.value = false
  }
}
</script>

<template>
  <div>
    <header class="flex flex-wrap items-start justify-between gap-3">
      <div class="min-w-0">
        <h1 ref="titleRef" tabindex="-1" class="text-2xl font-bold text-ink focus:outline-none">Signalements de fiabilité</h1>
        <p class="mt-1 text-dash text-ink-2">Créés quand une Face répond « Non » à la question de valeur</p>
      </div>
      <span
        v-if="isLoaded && openCount > 0"
        class="inline-flex h-6 items-center whitespace-nowrap rounded-full bg-amber-100 px-2 text-xs font-semibold text-amber-800"
        data-testid="reliability-open-count"
      >
        {{ openCount }} à classer
      </span>
    </header>

    <div class="mt-5">
      <div v-if="isLoading" class="space-y-2">
        <p role="status" class="sr-only">Chargement des signalements…</p>
        <div
          v-for="n in 3"
          :key="n"
          class="animate-pulse space-y-2.5 rounded-xl border border-line bg-white p-4 motion-reduce:animate-none"
          aria-hidden="true"
        >
          <div class="h-3 w-1/2 rounded bg-gray-200" />
          <div class="h-3 w-3/4 rounded bg-gray-100" />
        </div>
      </div>

      <div v-else-if="hasFailed" role="alert" class="rounded-xl border border-line bg-white px-6 py-9 text-center" data-testid="reliability-failed">
        <CloudOff class="mx-auto h-6 w-6 text-red-700" aria-hidden="true" />
        <h2 class="mt-2 text-base font-semibold text-ink">La liste n'a pas pu se charger</h2>
        <p class="mt-1 text-dash text-ink-2">Vérifiez votre connexion, puis réessayez.</p>
        <button
          type="button"
          class="mt-3 inline-flex min-h-10 items-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-dash font-semibold text-ink transition-colors hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 pointer-coarse:min-h-11"
          data-testid="reliability-retry"
          @click="load"
        >
          <RefreshCw class="h-4 w-4" aria-hidden="true" />
          Réessayer
        </button>
      </div>

      <div v-else-if="reports.length === 0" class="rounded-xl border border-line bg-white px-6 py-9 text-center" data-testid="reliability-empty">
        <CircleCheck class="mx-auto h-6 w-6 text-ink-3" aria-hidden="true" />
        <h2 class="mt-2 text-base font-semibold text-ink">Aucun signalement à classer</h2>
        <p class="mt-1 text-dash text-ink-2">Un « Non » d'une Face à la question de valeur apparaîtra ici.</p>
      </div>

      <template v-else>
        <!-- Ordinateur : tableau (maquette A3) -->
        <div class="overflow-x-auto rounded-xl border border-line bg-white max-lg:hidden">
          <table class="w-full border-collapse text-dash" data-testid="reliability-table">
            <caption class="sr-only">Signalements de fiabilité, les ouverts d'abord</caption>
            <thead>
              <tr class="text-left text-xs font-semibold text-ink-2">
                <th scope="col" class="whitespace-nowrap border-b border-line px-3 py-2.5">Producteur</th>
                <th scope="col" class="whitespace-nowrap border-b border-line px-3 py-2.5">Deal</th>
                <th scope="col" class="whitespace-nowrap border-b border-line px-3 py-2.5 text-right">Valeur déclarée</th>
                <th scope="col" class="whitespace-nowrap border-b border-line px-3 py-2.5">Face</th>
                <th scope="col" class="whitespace-nowrap border-b border-line px-3 py-2.5">Signalé</th>
                <th scope="col" class="whitespace-nowrap border-b border-line px-3 py-2.5 text-right">Écarts sur 12 mois</th>
                <th scope="col" class="whitespace-nowrap border-b border-line px-3 py-2.5">État</th>
                <th scope="col" class="border-b border-line px-3 py-2.5"><span class="sr-only">Action</span></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="report in reports" :key="report.id" :data-testid="`reliability-row-${report.id}`">
                <td class="border-b border-gray-100 px-3 py-3 font-medium text-ink">{{ report.producer.display_name }}</td>
                <td class="border-b border-gray-100 px-3 py-3 text-ink-2">{{ dealName(report) }}</td>
                <td class="whitespace-nowrap border-b border-gray-100 px-3 py-3 text-right tabular-nums text-ink-2">{{ value(report) }}</td>
                <td class="border-b border-gray-100 px-3 py-3 text-ink-2">{{ report.face.display_name }}</td>
                <td class="whitespace-nowrap border-b border-gray-100 px-3 py-3 text-ink-2">{{ age(report.reported_at) }}</td>
                <td class="whitespace-nowrap border-b border-gray-100 px-3 py-3 text-right tabular-nums text-ink-2" data-testid="reliability-gaps">{{ report.gaps_in_window }}</td>
                <td class="whitespace-nowrap border-b border-gray-100 px-3 py-3 text-ink-2">{{ report.status_label }}</td>
                <td class="border-b border-gray-100 px-3 py-3">
                  <RouterLink
                    :to="{ query: { signalement: report.id } }"
                    class="rounded-sm font-semibold text-weact-700 hover:text-weact-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600"
                    :aria-label="`Ouvrir le signalement : ${dealName(report)}, ${report.producer.display_name}`"
                  >
                    Ouvrir
                  </RouterLink>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Téléphone : une carte par signalement -->
        <ul class="overflow-hidden rounded-xl border border-line bg-white lg:hidden" aria-label="Signalements de fiabilité" data-testid="reliability-list">
          <li v-for="report in reports" :key="report.id" class="border-b border-gray-100 last:border-b-0">
            <RouterLink
              :to="{ query: { signalement: report.id } }"
              class="block px-4 py-3 hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-weact-600"
            >
              <span class="flex items-baseline justify-between gap-3">
                <span class="min-w-0 break-words font-semibold text-ink">{{ dealName(report) }}</span>
                <span class="flex-none tabular-nums text-dash text-ink">{{ value(report) }}</span>
              </span>
              <span class="mt-0.5 block text-dash text-ink-2">{{ report.producer.display_name }} · {{ report.face.display_name }}</span>
              <span class="mt-0.5 block text-xs text-ink-2">{{ report.status_label }} · {{ age(report.reported_at) }} · {{ gapsLabel(report) }}</span>
            </RouterLink>
          </li>
        </ul>
      </template>
    </div>

    <AdminReliabilityReportDialog
      v-if="selected"
      :key="selected.id"
      :report="selected"
      :is-submitting="isDeciding"
      :submit-error="isCancelOpen ? null : submitError"
      @close="close"
      @decide="decide"
      @cancel-supplement="openCancel"
    />
    <AdminSupplementCancelDialog
      v-if="isCancelOpen && selected?.supplement"
      :producer-name="selected.producer.display_name"
      :amount="selected.supplement.amount"
      :is-submitting="isCancelling"
      :note-error="cancelNoteError"
      :submit-error="submitError"
      @close="closeCancel"
      @confirm="cancelSupplement"
    />
  </div>
</template>
