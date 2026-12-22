<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import { BadgeCheck, Lock } from 'lucide-vue-next'
import { ChronoBadge, DISPUTE_ANCHOR, candidatureDisputeAnchor } from '@/components/ugc'
import { useUgcDeliverableReview } from '@/composables/useUgcDeliverableReview'
import { useUgcValidationCountStore } from '@/stores/ugcValidationCount'
import { useToast } from '@/composables/useToast'

/**
 * Inbox de validation Producteur (design 5A). Deux usages :
 * - page « Validation des livrables » (globale) : aucune prop ; volets empilés sous 1024 px,
 *   vidéo et actions côte à côte à partir de 1280 px ;
 * - onglet Livrables du détail mission : `missionId` restreint la liste à la mission,
 *   `compact` empile les volets, et `changed` prévient le parent après une décision.
 */
const props = defineProps<{
  missionId?: string
  compact?: boolean
}>()

const emit = defineEmits<{
  changed: []
}>()

const { items, isLoading, isSubmitting, error, errorCode, fetchPending, validate, reject, requestRetouche } =
  useUgcDeliverableReview(props.missionId)
const toast = useToast()

// Re-synchronise le badge de nav « X à valider » avec l'inbox (0 GET en plus) :
// fetchPending réassigne `items` au mount/retry/après action ⇒ le watch (lazy)
// repropage la taille de la file dans le store partagé (D-7.2.d).
// La liste filtrée d'une mission ne reflète pas le total global : pas de re-synchro dans ce cas.
const ugcValidationCountStore = useUgcValidationCountStore()
watch(items, () => {
  if (!props.missionId) ugcValidationCountStore.setCount(items.value.length)
})

const selectedId = ref<string | null>(null)
const reviewNote = ref('')
const noteError = ref<string | null>(null)

const selected = computed(() => items.value.find((d) => d.id === selectedId.value) ?? null)

// Litige UGC : c'est l'API qui dit si la vidéo est bloquée, et pourquoi.
const validationBlock = computed(() => selected.value?.validation_block ?? null)
/** Délais arrêtés par un signalement « produit abîmé » (#314) : aucune décision possible, la raison seule. */
const isReviewPaused = computed(() => selected.value?.review_paused === true)
/** Au moins une vidéo dont le délai de 48 h court encore. */
const hasRunningReview = computed(() => items.value.some((item) => item.review_paused !== true))
const PAY_RETURNED_PRODUCER_TEXT =
  'L\'argent de ce deal vous a déjà été rendu\u00A0: valider cette vidéo ne verse rien à la Face.'
const isPayReturned = computed(() => selected.value?.face_pay_returned === true)
// Raison de blocage et/ou mention « argent rendu » : les deux décrivent le bouton Valider.
const validateDescribedBy = computed(() => {
  const ids = [
    validationBlock.value ? 'ugc-validation-block-reason' : null,
    isPayReturned.value ? 'ugc-review-unpaid' : null,
  ].filter(Boolean)
  return ids.length > 0 ? ids.join(' ') : undefined
})

/** Page du deal, à l'emplacement du litige. */
const disputeLink = computed<RouteLocationRaw | null>(() => {
  const item = selected.value
  if (item?.mission_id) {
    return {
      name: 'producer-mission-detail',
      params: { id: item.mission_id },
      query: { tab: 'candidatures' },
      hash: item.owner_id ? `#${candidatureDisputeAnchor(item.owner_id)}` : undefined,
    }
  }
  if (item?.owner_type === 'booking' && item.owner_id) {
    return { name: 'producer-booking-detail', params: { id: item.owner_id }, hash: `#${DISPUTE_ANCHOR}` }
  }
  return null
})

// Aide-mémoire STATIQUE (D-4.4.h) : rien n'est contrôlé, donc aucune coche. Le Producteur juge.
const CHECKLIST = ['Format vertical 9:16', '60\u00A0secondes au plus', 'Hashtags présents', 'Mention WeAct visible']

function selectFirst(): void {
  selectedId.value = items.value[0]?.id ?? null
  reviewNote.value = ''
  noteError.value = null
}

onMounted(async () => {
  await fetchPending()
  selectFirst()
})

function selectItem(id: string): void {
  selectedId.value = id
  reviewNote.value = ''
  noteError.value = null
}

async function afterAction(deliverable: unknown, okMessage: string): Promise<void> {
  if (deliverable) {
    toast.success(okMessage)
    await fetchPending()
    selectFirst()
    emit('changed')
    return
  }
  if (errorCode.value === 'INVALID_STATUS' || errorCode.value === 'UGC_DEADLINES_PAUSED') {
    toast.error(error.value || 'Ce livrable n’est plus en attente de validation.')
    // Vidéo toujours dans la file (un litige vient de s'ouvrir) : rester dessus, note et
    // focus gardés, pour que la raison s'affiche à côté du bouton.
    await fetchPending({ silent: true })
    if (!selected.value) selectFirst()
    emit('changed')
    return
  }
  toast.error(error.value || 'Action impossible. Réessayez.')
}

async function onValidate(): Promise<void> {
  if (!selected.value || isSubmitting.value || validationBlock.value) return
  await afterAction(await validate(selected.value.id), 'Livrable validé')
}

function requireNote(): boolean {
  if (reviewNote.value.trim().length < 5) {
    noteError.value = 'Indiquez un motif (5 caractères min.).'
    return false
  }
  noteError.value = null
  return true
}

async function onReject(): Promise<void> {
  if (!selected.value || isSubmitting.value || isReviewPaused.value || !requireNote()) return
  await afterAction(await reject(selected.value.id, reviewNote.value.trim()), 'Livrable refusé')
}

async function onRetouche(): Promise<void> {
  if (!selected.value || isSubmitting.value || isReviewPaused.value || !requireNote()) return
  await afterAction(await requestRetouche(selected.value.id, reviewNote.value.trim()), 'Retouche demandée')
}
</script>

<template>
  <div :class="compact ? '' : 'h-full'">
    <!-- Loading -->
    <div
      v-if="isLoading"
      class="flex h-64 items-center justify-center text-sm text-gray-500"
      data-testid="ugc-review-loading"
    >
      Chargement des livrables…
    </div>

    <!-- Error (fetch en échec, rien à afficher) -->
    <div
      v-else-if="error && !items.length"
      class="flex h-64 flex-col items-center justify-center gap-2 text-center"
      data-testid="ugc-review-error"
    >
      <p class="text-sm font-medium text-red-600">{{ error }}</p>
      <button
        type="button"
        class="text-xs font-medium text-[#198496] hover:underline"
        @click="fetchPending()"
      >
        Réessayer
      </button>
    </div>

    <!-- Empty -->
    <div
      v-else-if="!items.length"
      class="flex h-64 flex-col items-center justify-center gap-3 text-center"
      data-testid="ugc-review-empty"
    >
      <div class="flex h-12 w-12 items-center justify-center rounded-full bg-[rgba(25,132,150,0.08)]">
        <BadgeCheck class="h-6 w-6 text-[#198496]" />
      </div>
      <p class="text-sm font-semibold text-gray-900">Aucun livrable en attente</p>
      <p class="text-xs text-gray-500">Les vidéos déposées par les Faces apparaîtront ici pour validation.</p>
    </div>

    <!-- 2 panes (design 5A), empilés sur petit écran -->
    <div
      v-else
      class="grid grid-cols-1 gap-5"
      :class="compact ? '' : 'lg:grid-cols-[320px_minmax(0,1fr)] lg:items-start xl:h-full xl:items-stretch'"
      data-testid="ugc-review-panes"
    >
      <!-- Pane gauche : liste -->
      <div
        class="flex flex-col overflow-hidden rounded-xl border border-gray-200 bg-white"
        data-testid="ugc-review-list"
      >
        <div class="border-b border-gray-100 p-4">
          <div class="mb-2 text-[10px] font-bold uppercase tracking-widest text-gray-400">À valider</div>
          <div class="flex items-baseline justify-between">
            <h2 class="text-sm font-semibold text-gray-900">
              {{ items.length }} livrable{{ items.length > 1 ? 's' : '' }} en attente
            </h2>
            <span v-if="hasRunningReview" class="text-[11px] text-gray-500">SLA : 48 h</span>
          </div>
        </div>
        <div class="flex-1 divide-y divide-gray-100 overflow-auto" :class="compact ? 'max-h-72' : 'max-h-72 lg:max-h-none'">
          <button
            v-for="d in items"
            :key="d.id"
            type="button"
            class="block w-full cursor-pointer border-l-2 p-3 text-left"
            :class="
              d.id === selectedId
                ? 'border-[#198496] bg-[rgba(25,132,150,0.04)]'
                : 'border-transparent hover:bg-gray-50'
            "
            data-testid="ugc-review-item"
            @click="selectItem(d.id)"
          >
            <div class="flex items-center gap-2.5">
              <img
                v-if="d.thumbnail_url"
                :src="d.thumbnail_url"
                alt=""
                class="h-12 w-12 shrink-0 rounded-md object-cover"
              />
              <div v-else class="h-12 w-12 shrink-0 rounded-md bg-gray-100" aria-hidden="true" />
              <div class="min-w-0 flex-1">
                <div class="truncate text-xs font-semibold text-gray-900">{{ d.face_name ?? '—' }}</div>
                <div class="truncate text-[10px] text-gray-500">{{ d.product_name ?? '—' }}</div>
                <div class="mt-1 flex items-center gap-1.5">
                  <span class="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-700">
                    {{ d.kind_label }}
                  </span>
                  <ChronoBadge :start-at="d.submitted_at" :deadline-at="d.review_due_at" />
                </div>
              </div>
            </div>
          </button>
        </div>
      </div>

      <!-- Pane droite : preview + checklist + actions -->
      <div
        v-if="selected"
        class="flex flex-col overflow-hidden rounded-xl border border-gray-200 bg-white"
        data-testid="ugc-review-detail"
      >
        <div class="flex items-center justify-between gap-3 border-b border-gray-100 p-4">
          <div class="min-w-0">
            <div class="text-[10px] font-bold uppercase tracking-widest text-[#198496]">
              Livrable · {{ selected.kind_label }}
            </div>
            <div class="mt-0.5 text-sm font-semibold text-gray-900">
              {{ selected.face_name ?? '—' }} · {{ selected.product_name ?? '—' }}
            </div>
          </div>
          <ChronoBadge class="shrink-0" size="lg" :start-at="selected.submitted_at" :deadline-at="selected.review_due_at" />
        </div>

        <div
          class="grid flex-1 grid-cols-1"
          :class="compact ? '' : 'xl:grid-cols-[minmax(0,1fr)_300px] xl:overflow-hidden'"
          data-testid="ugc-review-detail-panes"
        >
          <!-- Lecteur vidéo -->
          <div class="flex items-center justify-center bg-black p-4">
            <video
              :key="selected.id"
              :src="selected.video_url"
              controls
              class="max-h-[60vh] w-auto max-w-full rounded-md bg-black"
              :class="compact ? '' : 'xl:max-h-[70vh]'"
              data-testid="ugc-review-video"
            >
              Votre navigateur ne supporte pas la lecture vidéo.
            </video>
          </div>

          <!-- Panneau latéral -->
          <div class="overflow-auto border-gray-100 p-5" :class="compact ? 'border-t' : 'border-t xl:border-l xl:border-t-0'">
            <div class="mb-2 text-[10px] font-bold uppercase tracking-widest text-gray-400">Brief original</div>
            <p class="text-xs leading-relaxed text-gray-700" data-testid="ugc-review-brief">
              <template v-if="selected.nature === 'prestation'">
                Vidéo sur place 30-60 s · format vertical · mise en avant du lieu et de la prestation.
              </template>
              <template v-else>Déballage 30-60 s · format vertical · mise en avant de la texture et de l’ambiance du produit.</template>
            </p>

            <div data-testid="ugc-review-checklist">
              <div class="mb-2 mt-5 text-[10px] font-bold uppercase tracking-widest text-gray-400">
                À vérifier avant de valider
              </div>
              <ul class="list-disc space-y-1.5 pl-4 text-xs text-gray-700 marker:text-gray-400">
                <li v-for="item in CHECKLIST" :key="item">{{ item }}</li>
              </ul>
            </div>

            <div
              v-if="validationBlock"
              class="mt-5 rounded-lg border border-amber-200 bg-amber-50 p-3.5"
              data-testid="ugc-review-validation-block"
            >
              <div id="ugc-validation-block-reason">
                <p class="flex items-center gap-2 text-sm font-semibold text-gray-900">
                  <Lock class="h-4 w-4 shrink-0 text-amber-800" aria-hidden="true" />
                  {{ validationBlock.title }}
                </p>
                <p class="mt-2 text-xs leading-relaxed text-amber-900">{{ validationBlock.message }}</p>
              </div>
              <RouterLink
                v-if="disputeLink"
                :to="disputeLink"
                class="mt-1.5 inline-flex min-h-6 items-center text-xs font-semibold text-[#146c7a] underline hover:text-[#0e5565]"
                data-testid="review-open-dispute"
              >
                Voir le litige
              </RouterLink>
            </div>

            <p
              v-if="isPayReturned"
              id="ugc-review-unpaid"
              class="mt-5 text-xs leading-relaxed text-gray-600"
              data-testid="ugc-review-unpaid"
            >
              {{ PAY_RETURNED_PRODUCER_TEXT }}
            </p>

            <!-- Délais arrêtés (#314) : aucune décision, seule la raison ci-dessus reste -->
            <template v-if="!isReviewPaused">
              <!-- aria-disabled plutôt que disabled : le bouton reste atteignable au clavier, avec sa raison -->
              <button
                type="button"
                class="w-full rounded-md border px-3 py-2 text-xs font-semibold max-lg:min-h-11 max-lg:text-sm disabled:cursor-not-allowed disabled:opacity-50"
                :class="[
                  validationBlock
                    ? 'mt-3 cursor-not-allowed border-gray-200 bg-gray-100 text-gray-500'
                    : [isPayReturned ? 'mt-2' : 'mt-5', 'border-transparent bg-[#198496] text-white hover:bg-[#147486]'],
                ]"
                :disabled="isSubmitting"
                :aria-disabled="validationBlock ? 'true' : undefined"
                :aria-describedby="validateDescribedBy"
                data-testid="ugc-review-validate"
                @click="onValidate"
              >
                Valider
              </button>

              <div class="mt-5">
                <label class="mb-1.5 block text-xs font-medium text-gray-700" for="ugc-review-note">
                  Note pour {{ selected.face_name ?? 'la Face' }}
                </label>
                <textarea
                  id="ugc-review-note"
                  v-model="reviewNote"
                  rows="3"
                  class="w-full rounded-md border border-gray-200 bg-white px-3 py-2 text-xs max-lg:text-base focus:border-[#198496] focus:outline-none focus:ring-2 focus:ring-[#198496]/20"
                  aria-describedby="ugc-review-note-hint"
                  data-testid="ugc-review-note"
                />
                <p id="ugc-review-note-hint" class="mt-1 text-[11px] text-gray-500">
                  Obligatoire pour demander une retouche ou rejeter
                </p>
                <p v-if="noteError" class="mt-1 text-[11px] text-red-600" data-testid="ugc-review-note-error">
                  {{ noteError }}
                </p>
              </div>

              <div class="mt-3 grid grid-cols-2 gap-2">
                <button
                  type="button"
                  class="w-full rounded-md border border-gray-300 px-3 py-2 text-xs font-medium text-gray-700 max-lg:min-h-11 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50"
                  :disabled="isSubmitting"
                  data-testid="ugc-review-retouche"
                  @click="onRetouche"
                >
                  Demander retouche
                </button>
                <button
                  type="button"
                  class="w-full rounded-md border border-red-300 px-3 py-2 text-xs font-medium text-red-600 max-lg:min-h-11 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-50"
                  :disabled="isSubmitting"
                  data-testid="ugc-review-reject"
                  @click="onReject"
                >
                  Rejeter
                </button>
              </div>
            </template>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
