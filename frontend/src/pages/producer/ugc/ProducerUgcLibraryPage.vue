<script setup lang="ts">
/**
 * Bibliothèque d'assets Producteur (UGC 4.7, écran « Mes vidéos UGC »).
 * Liste les livrables VALIDÉS (Unboxing + Avis, booking + candidature) avec
 * aperçu inline (AC7) + téléchargement réel (AC2, lien signé attachment).
 * Surface PARALLÈLE à l'inbox de validation 5A : ici une ARCHIVE persistante
 * (l'asset ne disparaît plus une fois validé — AC3), pas une file d'action.
 * Seule exception : une vidéo retirée par un litige qui a clos le deal (#313) reste
 * visible « plus disponible », sans lecture ni téléchargement, sous l'avis du retrait.
 * Le retrait peut survenir page ouverte : un lien est vérifié avant de télécharger, et un lien ou un
 * lecteur en échec relit la liste sans la cacher (lien expiré, retrait, ou panne).
 */
import { computed, nextTick, onMounted, ref } from 'vue'
import { CircleAlert, FolderDown, Download, Loader2, Play, Video } from 'lucide-vue-next'
import { useToast } from '@/composables/useToast'
import { producerApi } from '@/features/producer/services/producerApi'
import type { DeliverableAssetItem, WithdrawnDeliverableItem } from '@/components/ugc'

const items = ref<DeliverableAssetItem[]>([])
const withdrawn = ref<WithdrawnDeliverableItem[]>([])
const isLoading = ref(false)
const error = ref<string | null>(null)
const previewId = ref<string | null>(null)
const checkingId = ref<string | null>(null)
/** Lecture ou téléchargement impossible pour une autre raison qu'un retrait, sous la vidéo concernée. */
const failure = ref<{ id: string; text: string } | null>(null)
/** Vidéo dont le lecteur a déjà reçu un lien neuf : un second échec est une panne. */
const recoveredId = ref<string | null>(null)
const rootRef = ref<HTMLElement | null>(null)
const toast = useToast()

const dateFormatter = new Intl.DateTimeFormat('fr-FR', {
  day: '2-digit',
  month: 'long',
  year: 'numeric',
})

function formatValidatedAt(iso: string | null): string {
  if (!iso) return '—'
  const date = new Date(iso)
  return Number.isNaN(date.getTime()) ? '—' : dateFormatter.format(date)
}

async function fetchAssets(): Promise<void> {
  isLoading.value = true
  error.value = null
  try {
    const response = await producerApi.listValidatedDeliverables()
    items.value = response.data
    withdrawn.value = response.withdrawn ?? []
  } catch {
    error.value = 'Impossible de charger vos vidéos. Réessayez.'
  } finally {
    isLoading.value = false
  }
}

/** Un avis par deal : ses vidéos retirées partagent le même texte. */
const withdrawalNotices = computed(() => {
  const counts = new Map<string, number>()
  for (const video of withdrawn.value) {
    if (video.notice) counts.set(video.notice, (counts.get(video.notice) ?? 0) + 1)
  }
  return [...counts].map(([text, count]) => ({ text, title: count > 1 ? 'Vidéos retirées' : 'Vidéo retirée' }))
})

const isEmpty = computed(() => items.value.length === 0 && withdrawn.value.length === 0)

function togglePreview(id: string): void {
  failure.value = null
  recoveredId.value = null
  previewId.value = previewId.value === id ? null : id
}

/** Interroge le lien signé sans le suivre : 410 retirée, 403 lien expiré, null si illisible (réseau, navigateur). */
async function linkStatus(url: string): Promise<number | null> {
  try {
    return (await fetch(url, { method: 'HEAD' })).status
  } catch {
    return null
  }
}

const isReachable = (status: number | null): boolean => status !== null && status < 400
/** Lien neuf d'une liste relue à l'instant : seul un refus explicite du serveur le condamne. */
const isRefused = (status: number | null): boolean => status !== null && status >= 400

async function focusElement(selector: string): Promise<void> {
  await nextTick()
  rootRef.value?.querySelector<HTMLElement>(selector)?.focus()
}

/**
 * Relit la liste sans la cacher et rend la vidéo avec ses liens neufs ; null si elle n'y est plus,
 * l'avis de retrait est alors montré. Rejette si la liste ne se charge pas.
 */
async function reloadVideo(id: string): Promise<DeliverableAssetItem | null> {
  const response = await producerApi.listValidatedDeliverables()
  // Une autre vidéo en cours de lecture garde son lien : le changer la ferait repartir du début.
  const playing = items.value.find((item) => item.id === previewId.value && item.id !== id)
  items.value = response.data.map((item) => (item.id === playing?.id ? playing : item))
  withdrawn.value = response.withdrawn ?? []

  const fresh = items.value.find((item) => item.id === id)
  if (fresh) return fresh

  if (previewId.value === id) previewId.value = null
  const notice = withdrawn.value.find((video) => video.id === id)?.notice
  const index = notice ? withdrawalNotices.value.findIndex(({ text }) => text === notice) : -1
  if (index === -1) toast.error("Cette vidéo n'est plus disponible.")
  await focusElement(index === -1 ? 'h1' : `[data-notice="${index}"]`)
  return null
}

/** Le download_url est signé et la route renvoie Content-Disposition: attachment (D-4.7.c) : une ancre suffit. */
function startDownload(url: string): void {
  const a = document.createElement('a')
  a.href = url
  a.rel = 'noopener'
  document.body.appendChild(a)
  a.click()
  a.remove()
}

async function downloadAsset(item: DeliverableAssetItem): Promise<void> {
  if (checkingId.value !== null) return
  checkingId.value = item.id
  failure.value = null
  try {
    if (isReachable(await linkStatus(item.download_url))) {
      startDownload(item.download_url)
      return
    }
    const fresh = await reloadVideo(item.id)
    if (fresh === null) return
    if (!isRefused(await linkStatus(fresh.download_url))) startDownload(fresh.download_url)
    else failure.value = { id: item.id, text: 'Cette vidéo ne peut pas être téléchargée pour le moment. Réessayez plus tard.' }
  } catch {
    failure.value = { id: item.id, text: "Le téléchargement n'a pas commencé. Vérifiez votre connexion, puis réessayez." }
  } finally {
    checkingId.value = null
  }
}

async function failPlayback(id: string, text: string): Promise<void> {
  previewId.value = null
  failure.value = { id, text }
  await focusElement('[data-testid="ugc-library-failure"]')
}

async function onVideoError(id: string): Promise<void> {
  const broken = 'Cette vidéo ne peut pas être lue pour le moment. Réessayez plus tard.'
  if (recoveredId.value === id) return failPlayback(id, broken)

  recoveredId.value = id
  try {
    const fresh = await reloadVideo(id)
    // Lien neuf : le lecteur reprend avec lui, sauf s'il ne répond pas non plus.
    if (fresh !== null && isRefused(await linkStatus(fresh.video_url))) await failPlayback(id, broken)
  } catch {
    await failPlayback(id, "La lecture s'est arrêtée. Vérifiez votre connexion, puis réessayez.")
  }
}

onMounted(fetchAssets)
</script>

<template>
  <div ref="rootRef" class="h-full">
    <!-- En-tête -->
    <div class="mb-5">
      <div class="flex items-center gap-2.5">
        <div class="flex h-9 w-9 items-center justify-center rounded-lg bg-[rgba(25,132,150,0.08)]">
          <FolderDown class="h-5 w-5 text-[#198496]" />
        </div>
        <div>
          <h1 tabindex="-1" class="text-base font-semibold text-gray-900 focus:outline-none">Mes vidéos UGC</h1>
          <p class="text-xs text-gray-500">Retrouvez et téléchargez vos vidéos validées.</p>
        </div>
      </div>
    </div>

    <!-- Loading -->
    <div
      v-if="isLoading"
      class="flex h-64 items-center justify-center text-sm text-gray-500"
      data-testid="ugc-library-loading"
    >
      Chargement de vos vidéos…
    </div>

    <!-- Error -->
    <div
      v-else-if="error && isEmpty"
      class="flex h-64 flex-col items-center justify-center gap-2 text-center"
      data-testid="ugc-library-error"
    >
      <p class="text-sm font-medium text-red-600">{{ error }}</p>
      <button
        type="button"
        class="text-xs font-medium text-[#198496] hover:underline"
        @click="fetchAssets"
      >
        Réessayer
      </button>
    </div>

    <!-- Empty -->
    <div
      v-else-if="isEmpty"
      class="flex h-64 flex-col items-center justify-center gap-3 text-center"
      data-testid="ugc-library-empty"
    >
      <div class="flex h-12 w-12 items-center justify-center rounded-full bg-[rgba(25,132,150,0.08)]">
        <FolderDown class="h-6 w-6 text-[#198496]" />
      </div>
      <p class="text-sm font-semibold text-gray-900">Aucune vidéo validée pour le moment</p>
      <p class="text-xs text-gray-500">
        Vos vidéos UGC validées apparaîtront ici, prêtes à être téléchargées.
      </p>
    </div>

    <div v-else class="flex flex-col gap-4">
      <!-- Avis de retrait : un par deal clos par litige (maquette P5) -->
      <div
        v-for="(notice, index) in withdrawalNotices"
        :key="notice.text"
        tabindex="-1"
        :data-notice="index"
        class="flex items-start gap-2.5 rounded-lg border border-amber-300 bg-amber-100 px-3.5 py-3 text-sm text-amber-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-700"
        data-testid="ugc-library-withdrawn-notice"
      >
        <Video class="mt-0.5 h-4 w-4 flex-none" aria-hidden="true" />
        <div class="min-w-0">
          <p class="font-semibold">{{ notice.title }}</p>
          <p class="mt-0.5">{{ notice.text }}</p>
        </div>
      </div>

      <!-- Grille de cartes -->
      <div
        class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4"
        data-testid="ugc-library-grid"
      >
        <div
          v-for="item in items"
          :key="item.id"
          class="flex flex-col overflow-hidden rounded-xl border border-gray-200 bg-white"
          data-testid="ugc-library-card"
        >
          <!-- Aperçu : miniature, swap vers <video> au clic (AC7) -->
          <div class="relative aspect-video bg-black">
            <video
              v-if="previewId === item.id"
              :key="item.id"
              :src="item.video_url"
              controls
              autoplay
              class="h-full w-full bg-black object-contain"
              data-testid="ugc-library-video"
              @error="onVideoError(item.id)"
            >
              Votre navigateur ne supporte pas la lecture vidéo.
            </video>
            <button
              v-else
              type="button"
              class="group relative block h-full w-full cursor-pointer"
              data-testid="ugc-library-preview"
              @click="togglePreview(item.id)"
            >
              <img
                v-if="item.thumbnail_url"
                :src="item.thumbnail_url"
                alt=""
                class="h-full w-full object-cover"
              />
              <div v-else class="h-full w-full bg-gray-800" aria-hidden="true" />
              <span
                class="absolute inset-0 flex items-center justify-center bg-black/20 transition group-hover:bg-black/30"
              >
                <span class="flex h-11 w-11 items-center justify-center rounded-full bg-white/90 shadow">
                  <Play class="h-5 w-5 text-[#198496]" />
                </span>
              </span>
            </button>
          </div>

          <!-- Métadonnées -->
          <div class="flex flex-1 flex-col gap-2 p-4">
            <div class="flex items-center justify-between gap-2">
              <span class="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-700">
                {{ item.kind_label }}
              </span>
              <span class="text-[11px] text-gray-400">{{ formatValidatedAt(item.validated_at) }}</span>
            </div>
            <div class="min-w-0">
              <div class="truncate text-sm font-semibold text-gray-900">{{ item.face_name ?? '—' }}</div>
              <div class="truncate text-xs text-gray-500">{{ item.product_name ?? '—' }}</div>
            </div>

            <p
              v-if="failure?.id === item.id"
              role="alert"
              tabindex="-1"
              class="flex items-start gap-1.5 text-xs text-red-700 focus:outline-none"
              data-testid="ugc-library-failure"
            >
              <CircleAlert class="mt-px h-3.5 w-3.5 flex-none" aria-hidden="true" />
              {{ failure.text }}
            </p>

            <button
              type="button"
              class="mt-auto inline-flex w-full items-center justify-center gap-2 rounded-md bg-[#198496] px-3 py-2 text-xs font-semibold text-white hover:bg-[#147486]"
              :aria-busy="checkingId === item.id"
              data-testid="ugc-library-download"
              @click="downloadAsset(item)"
            >
              <Loader2 v-if="checkingId === item.id" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
              <Download v-else class="h-4 w-4" aria-hidden="true" />
              Télécharger
            </button>
          </div>
        </div>

        <!-- Retirées : ni lecture ni téléchargement -->
        <div
          v-for="video in withdrawn"
          :key="video.id"
          class="flex flex-col overflow-hidden rounded-xl border border-gray-200 bg-white"
          data-testid="ugc-library-withdrawn-card"
        >
          <div class="flex aspect-video flex-col items-center justify-center gap-1.5 bg-gray-100 text-gray-600">
            <Video class="h-5 w-5" aria-hidden="true" />
            <span class="text-xs font-semibold">Plus disponible</span>
          </div>
          <div class="flex flex-1 flex-col gap-2 p-4">
            <div class="flex items-center justify-between gap-2">
              <span class="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-700">
                {{ video.kind_label }}
              </span>
            </div>
            <div class="min-w-0">
              <div class="truncate text-sm font-semibold text-gray-900">{{ video.face_name ?? '—' }}</div>
              <div class="truncate text-xs text-gray-500">{{ video.product_name ?? '—' }}</div>
            </div>
            <p class="text-xs text-gray-600">Retirée le {{ formatValidatedAt(video.withdrawn_at) }} après un litige</p>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
