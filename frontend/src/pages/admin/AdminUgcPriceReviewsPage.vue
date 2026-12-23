<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { ArrowLeft, CircleCheck, CloudOff, Loader2, RefreshCw } from 'lucide-vue-next'
import { isAxiosError } from 'axios'
import { useToast } from '@/composables/useToast'
import { formatApiError } from '@/services/errorFormatter'
import { formatMoney } from '@/utils/money'
import PriceProofList from '@/components/ugc/PriceProofList.vue'
import { businessTodayIso, formatBusinessDay } from '@/lib/dates'
import { ofName } from '@/components/ugc/ugcDisputeText'
import { formatPrestationPeriod, formatPrestationPeriodShort, formatPrestationPeriodWithYear, isPrestationPeriodOver } from '@/components/ugc/prestationPeriod'
import AdminUgcPriceReviewRefuseDialog from '@/features/admin/components/AdminUgcPriceReviewRefuseDialog.vue'
import { useAdminPriceReviewCount } from '@/features/admin/composables/useAdminPriceReviewCount'
import {
  adminUgcPriceReviewsApi,
  formatSubmittedAt,
  PRICE_REVIEW_STALE,
  type AdminUgcPriceReview,
} from '@/features/admin/services/adminUgcPriceReviewsApi'

/**
 * Demandes UGC envoyées sans preuve de prix (#316, maquettes A1, A2, A7) : la liste, puis une
 * demande (`?demande=…&type=booking|mission`) à valider ou à refuser avec un motif.
 */
const route = useRoute()
const router = useRouter()
const toast = useToast()
const count = useAdminPriceReviewCount()

const reviews = ref<AdminUgcPriceReview[]>([])
const isLoading = ref(true)
const hasFailed = ref(false)
const isApproving = ref(false)
const isRefusing = ref(false)
const isRefuseOpen = ref(false)
const noteError = ref<string | null>(null)
const refuseFailure = ref<string | null>(null)
const titleRef = ref<HTMLHeadingElement | null>(null)

async function load(): Promise<void> {
  isLoading.value = true
  hasFailed.value = false
  try {
    reviews.value = await adminUgcPriceReviewsApi.getReviews()
    count.set(reviews.value.length)
  } catch {
    hasFailed.value = true
  } finally {
    isLoading.value = false
  }
}

onMounted(load)

const requestedId = computed(() => (typeof route.query.demande === 'string' ? route.query.demande : null))
const selected = computed(() =>
  requestedId.value === null
    ? null
    : reviews.value.find((review) => review.id === requestedId.value && review.kind === route.query.type) ?? null,
)
const isNoLongerPending = computed(() => requestedId.value !== null && !isLoading.value && !hasFailed.value && selected.value === null)

function openLink(review: AdminUgcPriceReview) {
  return { query: { demande: review.id, type: review.kind } }
}

function requestLabel(review: AdminUgcPriceReview): string {
  if (review.kind === 'mission') return `Mission · ${review.places ?? 1} ${(review.places ?? 1) > 1 ? 'places' : 'place'}`
  return `Booking · ${review.face?.name ?? 'Face'}`
}

function natureLabel(review: AdminUgcPriceReview): string {
  return review.nature === 'prestation' ? 'Prestation' : 'Produit'
}

/** Mission prestation (#341, maquette A2) : deux descriptions, sa formule, ses places et sa clôture. */
function isPrestationMissionReview(review: AdminUgcPriceReview): boolean {
  return review.kind === 'mission' && review.nature === 'prestation'
}

/** « Du 11 janv. au 9 févr. » ; null pour un produit, qui n'a pas de période. */
function periodLabel(review: AdminUgcPriceReview): string | null {
  const { validity_starts_on: startsOn, validity_ends_on: endsOn } = review.prestation ?? {}
  return startsOn && endsOn ? formatPrestationPeriodShort(startsOn, endsOn) || null : null
}

/** La période s'affiche pour toutes les demandes dès qu'une mission prestation attend (#341, maquette A1). */
const showsPeriods = computed(() => reviews.value.some(isPrestationMissionReview))

/** « Booking · Prestation · Il y a 2 h », « Mission · 3 places · Produit · Hier à 18:40 » ; la période en plus quand elle s'affiche. */
function cardMeta(review: AdminUgcPriceReview): string {
  const kind = review.kind === 'mission' ? requestLabel(review) : 'Booking'
  const period = showsPeriods.value ? periodLabel(review) : null
  return [kind, natureLabel(review), period, review.submitted_at ? formatSubmittedAt(review.submitted_at) : null].filter(Boolean).join(' · ')
}

/** « Spa Lumière · booking prestation pour Aïcha Dossou · envoyé il y a 2 h ». */
function contextLine(review: AdminUgcPriceReview): string {
  const sent = review.submitted_at ? formatSubmittedAt(review.submitted_at) : null
  const when = sent ? sent.charAt(0).toLowerCase() + sent.slice(1) : null
  // Le Producteur et les places ont leur ligne plus bas.
  if (isPrestationMissionReview(review)) return ['Mission', 'Prestation', when ? `envoyée ${when}` : null].filter(Boolean).join(' · ')
  if (review.kind === 'mission') {
    const places = review.places ?? 1
    return [review.producer.name, `mission ${review.nature === 'prestation' ? 'prestation' : 'produit'} · ${places} ${places > 1 ? 'places' : 'place'}`, when ? `envoyée ${when}` : null]
      .filter(Boolean)
      .join(' · ')
  }
  const kind = review.nature === 'prestation' ? 'booking prestation' : 'booking produit'
  return [review.producer.name, `${kind} pour ${review.face?.name ?? 'la Face'}`, when ? `envoyé ${when}` : null].filter(Boolean).join(' · ')
}

/** Prestation dont la période est finie : le serveur refuse la validation. */
const isPeriodOver = computed(() => isPrestationPeriodOver(selected.value?.prestation?.validity_ends_on))
/** Mission dont le dernier jour de candidature est passé au Bénin. Miroir de Mission::candidatureDeadlinePassed. */
const isDeadlinePassed = computed(() => {
  const deadline = selected.value?.candidature_deadline
  return !!deadline && businessTodayIso() > deadline
})
/** Pourquoi la demande ne peut plus être validée, null sinon. */
const refuseOnlyReason = computed(() => {
  if (isPeriodOver.value) return 'La période de validité est terminée\u00A0: refusez cette demande.'
  if (isDeadlinePassed.value) return 'La date limite de candidature est passée\u00A0: refusez cette demande.'
  return null
})

/** Ce qui se passe à la validation (texte de la maquette A2 pour un booking). */
function approvalOutcome(review: AdminUgcPriceReview): string {
  if (review.kind === 'booking') {
    // La demande part vers la Face seulement après le paiement de la commission (C9).
    return `Si vous validez, ${review.producer.name} a ${review.payment_window_hours}\u00A0h pour régler la commission. `
      + `La demande part vers ${review.face?.name ?? 'la Face'} après ce paiement, avec une fenêtre d’acceptation complète de ${review.acceptance_window_days}\u00A0jours.`
  }
  return review.type_compensation === 'hybrid'
    ? 'Si vous validez, la mission est publiée et les Faces peuvent y candidater.'
    : `Si vous validez, ${review.producer.name} peut régler la commission. La mission est publiée ensuite.`
}

function provenGapsText(count: number): string {
  if (count === 0) return 'Aucun en 12 mois'
  return `${count} en 12 mois`
}

const prestationPlace = computed(() => {
  const prestation = selected.value?.prestation
  if (!prestation) return null
  return [prestation.location_label, prestation.address].filter(Boolean).join(' · ') || null
})

const prestationPeriod = computed(() => {
  const prestation = selected.value?.prestation
  if (!prestation?.validity_starts_on || !prestation.validity_ends_on) return null
  const format = selected.value?.kind === 'mission' ? formatPrestationPeriodWithYear : formatPrestationPeriod
  return format(prestation.validity_starts_on, prestation.validity_ends_on) || null
})

function errorCode(error: unknown): string | null {
  if (!isAxiosError(error)) return null
  const data = error.response?.data as { error?: { code?: string } } | undefined
  return data?.error?.code ?? null
}

/** Demande traitée ailleurs entre-temps : on le dit et on recharge la liste. */
function isAlreadyDecided(error: unknown): boolean {
  return errorCode(error) === 'PRICE_REVIEW_ALREADY_DECIDED'
}

/** Demande changée depuis l'affichage (renvoi du Producteur) : rien n'est décidé, on recharge. */
function isStale(error: unknown): boolean {
  return errorCode(error) === PRICE_REVIEW_STALE
}

const STALE_MESSAGE = 'La demande a changé\u00A0: relisez-la avant de décider.'

function staleMessage(error: unknown): string {
  const data = isAxiosError(error) ? (error.response?.data as { error?: { message?: string } } | undefined) : undefined
  return data?.error?.message ?? STALE_MESSAGE
}

/** Décision enregistrée : la demande n'est plus à vérifier, même si la liste ne se recharge pas. */
async function backToList(message: string): Promise<void> {
  toast.success(message)
  count.set(Math.max(0, reviews.value.length - 1))
  await router.replace({ query: {} })
  await load()
  await nextTick()
  titleRef.value?.focus()
}

async function approve(): Promise<void> {
  const review = selected.value
  if (review === null || isApproving.value || refuseOnlyReason.value !== null) return
  isApproving.value = true
  try {
    await backToList(await adminUgcPriceReviewsApi.approve(review))
  } catch (error) {
    if (isAlreadyDecided(error)) {
      toast.error('Cette demande a déjà été traitée.')
      await load()
    } else if (isStale(error)) {
      toast.error(staleMessage(error))
      await load()
    } else {
      toast.error(formatApiError(error, 'La validation n’a pas pu être enregistrée. Réessayez.'))
    }
  } finally {
    isApproving.value = false
  }
}

function openRefuse(): void {
  noteError.value = null
  refuseFailure.value = null
  isRefuseOpen.value = true
}

async function refuse(note: string): Promise<void> {
  const review = selected.value
  if (review === null || isRefusing.value) return
  isRefusing.value = true
  noteError.value = null
  refuseFailure.value = null
  try {
    const message = await adminUgcPriceReviewsApi.refuse(review, note)
    isRefuseOpen.value = false
    await backToList(message)
  } catch (error) {
    if (isAlreadyDecided(error)) {
      isRefuseOpen.value = false
      toast.error('Cette demande a déjà été traitée.')
      await load()
    } else if (isStale(error)) {
      isRefuseOpen.value = false
      toast.error(staleMessage(error))
      await load()
    } else if (isAxiosError(error) && error.response?.status === 422) {
      noteError.value = formatApiError(error)
    } else {
      refuseFailure.value = formatApiError(error, 'Le refus n’a pas pu être enregistré. Réessayez.')
    }
  } finally {
    isRefusing.value = false
  }
}
</script>

<template>
  <div>
    <header v-if="requestedId === null" class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 ref="titleRef" tabindex="-1" class="text-2xl font-bold text-ink focus:outline-none">Demandes à vérifier</h1>
        <p class="mt-1 text-dash text-ink-2">Bookings et missions UGC envoyés sans preuve de prix</p>
      </div>
      <p v-if="!isLoading && !hasFailed && reviews.length > 0" class="text-dash font-semibold text-ink" data-testid="price-reviews-count">
        {{ reviews.length }} en attente
      </p>
    </header>

    <div class="mt-4">
      <div v-if="isLoading" class="space-y-2" data-testid="price-reviews-loading">
        <p role="status" class="sr-only">Chargement des demandes…</p>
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

      <div v-else-if="hasFailed" role="alert" class="rounded-xl border border-line bg-white px-6 py-9 text-center" data-testid="price-reviews-failure">
        <CloudOff class="mx-auto h-6 w-6 text-red-700" aria-hidden="true" />
        <h2 class="mt-2 text-base font-semibold text-ink">La liste n’a pas pu se charger</h2>
        <p class="mt-1 text-dash text-ink-2">Vérifiez votre connexion, puis réessayez.</p>
        <button
          type="button"
          class="mt-3 inline-flex min-h-10 items-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-dash font-semibold text-ink transition-colors hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 pointer-coarse:min-h-11"
          data-testid="price-reviews-retry"
          @click="load"
        >
          <RefreshCw class="h-4 w-4" aria-hidden="true" />
          Réessayer
        </button>
      </div>

      <!-- Une demande (A2) -->
      <template v-else-if="requestedId !== null">
        <RouterLink
          :to="{ query: {} }"
          class="mb-3 inline-flex min-h-11 items-center gap-2 rounded-sm text-dash text-ink-2 hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600"
          data-testid="price-review-back"
        >
          <ArrowLeft class="h-4 w-4" aria-hidden="true" />
          Demandes à vérifier
        </RouterLink>

        <div v-if="isNoLongerPending" class="rounded-xl border border-line bg-white px-6 py-9 text-center" data-testid="price-review-gone">
          <CircleCheck class="mx-auto h-6 w-6 text-ink-3" aria-hidden="true" />
          <h1 class="mt-2 text-base font-semibold text-ink">Cette demande n’est plus à vérifier</h1>
          <p class="mt-1 text-dash text-ink-2">Elle a été traitée, corrigée ou annulée depuis l’ouverture de ce lien.</p>
        </div>

        <article
          v-else-if="selected"
          class="max-w-2xl rounded-xl border border-line bg-white p-5 sm:p-6"
          data-testid="price-review-detail"
        >
          <h1 class="break-words text-xl font-bold text-ink">{{ selected.title }}</h1>
          <p class="mt-1 text-dash text-ink-2" data-testid="price-review-context">{{ contextLine(selected) }}</p>
          <p v-if="selected.description" class="mt-4 whitespace-pre-line break-words text-dash text-ink">{{ selected.description }}</p>

          <template v-if="isPrestationMissionReview(selected) && selected.prestation?.description">
            <h2 class="mt-4 text-dash font-semibold text-ink">Ce que chaque Face reçoit</h2>
            <p class="mt-1 whitespace-pre-line break-words text-dash text-ink" data-testid="price-review-prestation-description">{{ selected.prestation.description }}</p>
          </template>

          <dl class="mt-5 divide-y divide-line border-y border-line text-dash">
            <template v-if="isPrestationMissionReview(selected)">
              <div class="flex justify-between gap-4 py-2.5">
                <dt class="text-ink-2">Producteur</dt>
                <dd class="min-w-0 break-words text-right text-ink">{{ selected.producer.name }}</dd>
              </div>
              <div class="flex justify-between gap-4 py-2.5">
                <dt class="text-ink-2">Prestation</dt>
                <dd class="min-w-0 break-words text-right text-ink">{{ selected.product_name }}</dd>
              </div>
              <div class="flex justify-between gap-4 py-2.5">
                <dt class="text-ink-2">Formule</dt>
                <dd class="text-right text-ink" data-testid="price-review-formula">{{ selected.type_compensation === 'hybrid' ? 'UGC payant' : 'UGC prestation seule' }}</dd>
              </div>
              <div class="flex justify-between gap-4 py-2.5">
                <dt class="text-ink-2">Places</dt>
                <dd class="text-right tabular-nums text-ink" data-testid="price-review-places">{{ selected.places ?? 1 }}</dd>
              </div>
            </template>
            <div class="flex justify-between gap-4 py-2.5">
              <dt class="text-ink-2">Valeur déclarée</dt>
              <dd class="text-right font-semibold tabular-nums text-ink" data-testid="price-review-value">{{ formatMoney(selected.declared_value) }}</dd>
            </div>
            <div class="flex justify-between gap-4 py-2.5">
              <dt class="text-ink-2">Commission UGC payée</dt>
              <dd class="text-right text-ink" data-testid="price-review-commission">Pas encore&nbsp;: après validation</dd>
            </div>
            <div v-if="prestationPlace" class="flex justify-between gap-4 py-2.5">
              <dt class="text-ink-2">Lieu</dt>
              <dd class="min-w-0 break-words text-right text-ink">{{ prestationPlace }}</dd>
            </div>
            <div v-if="prestationPeriod" class="flex justify-between gap-4 py-2.5">
              <dt class="text-ink-2">Période</dt>
              <dd class="text-right text-ink" data-testid="price-review-period">{{ prestationPeriod }}</dd>
            </div>
            <div v-if="isPrestationMissionReview(selected) && selected.candidature_deadline" class="flex justify-between gap-4 py-2.5">
              <dt class="text-ink-2">Clôture des candidatures</dt>
              <dd class="text-right text-ink" data-testid="price-review-deadline">{{ formatBusinessDay(selected.candidature_deadline) }}</dd>
            </div>
            <div class="flex justify-between gap-4 py-2.5">
              <dt class="text-ink-2">Preuve de prix</dt>
              <dd class="text-right text-ink">{{ selected.price_proofs.length > 0 ? selected.price_proofs.length : 'Aucune' }}</dd>
            </div>
            <div class="flex justify-between gap-4 py-2.5">
              <dt class="text-ink-2">Écarts prouvés {{ ofName(selected.producer.name) }}</dt>
              <dd class="text-right text-ink" data-testid="price-review-gaps">{{ provenGapsText(selected.proven_gaps) }}</dd>
            </div>
          </dl>
          <PriceProofList v-if="selected.price_proofs.length > 0" class="mt-4" :proofs="selected.price_proofs" />

          <p id="price-review-outcome" class="mt-5 text-dash text-ink" data-testid="price-review-outcome">
            {{ refuseOnlyReason ?? approvalOutcome(selected) }}
          </p>

          <div class="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end sm:gap-2.5">
            <button
              type="button"
              class="min-h-10 rounded-lg border border-gray-300 bg-white px-4 text-dash font-semibold text-ink transition-colors hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:text-gray-400 pointer-coarse:min-h-11"
              :disabled="isApproving"
              data-testid="price-review-refuse"
              @click="openRefuse"
            >
              Refuser…
            </button>
            <button
              type="button"
              class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-weact-600 px-4 text-dash font-semibold text-white transition-colors hover:bg-weact-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 pointer-coarse:min-h-11"
              :class="refuseOnlyReason ? 'disabled:cursor-not-allowed disabled:bg-gray-200 disabled:text-gray-500' : 'disabled:cursor-progress'"
              :disabled="isApproving || refuseOnlyReason !== null"
              :aria-describedby="refuseOnlyReason ? 'price-review-outcome' : undefined"
              data-testid="price-review-approve"
              @click="approve"
            >
              <Loader2 v-if="isApproving" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
              Valider la demande
            </button>
          </div>
        </article>
      </template>

      <!-- Vide (A7) -->
      <div v-else-if="reviews.length === 0" class="rounded-xl border border-line bg-white px-6 py-9 text-center" data-testid="price-reviews-empty">
        <CircleCheck class="mx-auto h-6 w-6 text-ink-3" aria-hidden="true" />
        <h2 class="mt-2 text-base font-semibold text-ink">Aucune demande à vérifier</h2>
        <p class="mt-1 text-dash text-ink-2">Les demandes envoyées sans preuve de prix apparaîtront ici.</p>
      </div>

      <template v-else>
        <!-- Téléphone : une carte par demande, comme les signalements de fiabilité -->
        <ul class="overflow-hidden rounded-xl border border-line bg-white lg:hidden" aria-label="Demandes à vérifier" data-testid="price-reviews-cards">
          <li v-for="review in reviews" :key="`${review.kind}-${review.id}`" class="border-b border-gray-100 last:border-b-0">
            <RouterLink
              :to="openLink(review)"
              class="block px-4 py-3 hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-weact-600"
              data-testid="price-reviews-card"
            >
              <span class="flex items-baseline justify-between gap-3">
                <span class="min-w-0 break-words font-semibold text-ink">{{ review.title }}</span>
                <span class="flex-none tabular-nums text-dash text-ink">{{ formatMoney(review.declared_value) }}</span>
              </span>
              <span class="mt-0.5 block break-words text-dash text-ink-2">{{ [review.producer.name, review.face?.name].filter(Boolean).join(' · ') }}</span>
              <span class="mt-0.5 block text-xs text-ink-2">{{ cardMeta(review) }}</span>
            </RouterLink>
          </li>
        </ul>

        <!-- Liste (A1) -->
        <div class="overflow-x-auto rounded-xl border border-line bg-white max-lg:hidden" data-testid="price-reviews-list">
          <table class="w-full min-w-[640px] text-left text-dash">
            <caption class="sr-only">Demandes à vérifier, les plus récentes en premier</caption>
            <thead class="border-b border-line text-xs text-ink-2">
              <tr>
                <th scope="col" class="px-4 py-2.5 font-medium">Producteur</th>
                <th scope="col" class="px-4 py-2.5 font-medium">Demande</th>
                <th scope="col" class="px-4 py-2.5 font-medium">Nature</th>
                <th v-if="showsPeriods" scope="col" class="px-4 py-2.5 font-medium">Période</th>
                <th scope="col" class="px-4 py-2.5 text-right font-medium">Valeur déclarée</th>
                <th scope="col" class="px-4 py-2.5 font-medium">Envoyée</th>
                <th scope="col" class="px-4 py-2.5"><span class="sr-only">Action</span></th>
              </tr>
            </thead>
            <tbody class="divide-y divide-line">
              <tr v-for="review in reviews" :key="`${review.kind}-${review.id}`" data-testid="price-reviews-row">
                <td class="px-4 py-3 font-semibold text-ink">{{ review.producer.name }}</td>
                <td class="px-4 py-3 text-ink">{{ requestLabel(review) }}</td>
                <td class="px-4 py-3 text-ink-2">{{ natureLabel(review) }}</td>
                <td v-if="showsPeriods" class="whitespace-nowrap px-4 py-3 text-ink-2" data-testid="price-reviews-period">{{ periodLabel(review) ?? 'Sans objet' }}</td>
                <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums text-ink">{{ formatMoney(review.declared_value) }}</td>
                <td class="whitespace-nowrap px-4 py-3 text-ink-2">{{ review.submitted_at ? formatSubmittedAt(review.submitted_at) : '' }}</td>
                <td class="px-4 py-3 text-right">
                  <RouterLink
                    :to="openLink(review)"
                    class="inline-flex min-h-9 items-center rounded-lg border border-gray-300 px-3 font-semibold text-ink transition-colors hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 pointer-coarse:min-h-11"
                    :aria-label="`Ouvrir la demande ${ofName(review.producer.name)} : ${review.title}`"
                    data-testid="price-reviews-open"
                  >
                    Ouvrir
                  </RouterLink>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </template>
    </div>

    <AdminUgcPriceReviewRefuseDialog
      v-if="isRefuseOpen && selected"
      :producer-name="selected.producer.name"
      :title="selected.title"
      :is-submitting="isRefusing"
      :note-error="noteError"
      :submit-error="refuseFailure"
      @close="isRefuseOpen = false"
      @confirm="refuse"
    />
  </div>
</template>
