<script setup lang="ts">
/**
 * Bibliothèque d'assets Producteur (UGC 4.7, écran « Mes vidéos UGC »).
 * Liste les livrables VALIDÉS (Unboxing + Avis, booking + candidature) avec
 * aperçu inline (AC7) + téléchargement réel (AC2, lien signé attachment).
 * Surface PARALLÈLE à l'inbox de validation 5A : ici une ARCHIVE persistante
 * (l'asset ne disparaît plus une fois validé — AC3), pas une file d'action.
 * Seule exception : une vidéo retirée par un litige qui a clos le deal (#313) reste
 * visible « plus disponible », sans lecture ni téléchargement, sous l'avis du retrait.
 */
import { computed, onMounted, ref } from 'vue'
import { FolderDown, Download, Play, Video } from 'lucide-vue-next'
import { producerApi } from '@/features/producer/services/producerApi'
import type { DeliverableAssetItem, WithdrawnDeliverableItem } from '@/components/ugc'

const items = ref<DeliverableAssetItem[]>([])
const withdrawn = ref<WithdrawnDeliverableItem[]>([])
const isLoading = ref(false)
const error = ref<string | null>(null)
const previewId = ref<string | null>(null)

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
  previewId.value = previewId.value === id ? null : id
}

/**
 * Déclenche le téléchargement : le download_url est déjà signé et la route
 * renvoie Content-Disposition: attachment (D-4.7.c). Un simple ancre suffit.
 */
function downloadAsset(item: DeliverableAssetItem): void {
  const a = document.createElement('a')
  a.href = item.download_url
  a.rel = 'noopener'
  document.body.appendChild(a)
  a.click()
  a.remove()
}

onMounted(fetchAssets)
</script>

<template>
  <div class="h-full">
    <!-- En-tête -->
    <div class="mb-5">
      <div class="flex items-center gap-2.5">
        <div class="flex h-9 w-9 items-center justify-center rounded-lg bg-[rgba(25,132,150,0.08)]">
          <FolderDown class="h-5 w-5 text-[#198496]" />
        </div>
        <div>
          <h1 class="text-base font-semibold text-gray-900">Mes vidéos UGC</h1>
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
        v-for="notice in withdrawalNotices"
        :key="notice.text"
        class="flex items-start gap-2.5 rounded-lg border border-amber-300 bg-amber-100 px-3.5 py-3 text-sm text-amber-800"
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

            <button
              type="button"
              class="mt-auto inline-flex w-full items-center justify-center gap-2 rounded-md bg-[#198496] px-3 py-2 text-xs font-semibold text-white hover:bg-[#147486]"
              data-testid="ugc-library-download"
              @click="downloadAsset(item)"
            >
              <Download class="h-4 w-4" />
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
