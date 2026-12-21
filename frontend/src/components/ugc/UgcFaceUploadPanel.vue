<script setup lang="ts">
import { computed, ref } from 'vue'
import { AlertTriangle, UploadCloud } from 'lucide-vue-next'
import { useChrono } from '@/composables/useChrono'
import { formatBusinessDateTime } from '@/lib/dates'
import ChronoRing from './ChronoRing.vue'
import { PAY_RETURNED_UPLOAD_TEXT, activeUpload, videoLabel, type Deliverable, type Shipment, type UgcUploadProgress } from './ugc'

/**
 * Vidéo attendue de la Face (Unboxing puis Avis) : délai restant, motif d'un refus et choix du
 * fichier. Vit dans la carte de suivi, ou dans la carte du litige pendant une contestation.
 * Ne rend rien quand aucune vidéo n'est attendue. Présentationnel : l'envoi appartient à la page.
 */
const props = withDefaults(
  defineProps<{
    shipment: Shipment
    /** Livrables du deal : note de refus et départ du délai de l'Avis. */
    deliverables?: Deliverable[]
    isUploading?: boolean
    uploadProgress?: UgcUploadProgress | null
    /** Sans les consignes ni l'avertissement, quand la carte qui l'accueille les dit déjà. */
    compact?: boolean
    /** Argent du deal rendu au Producteur : la vidéo ne sera pas payée (remplace l'avertissement de suspension). */
    unpaid?: boolean
    /** Booking prestation (#320) : l'Unboxing est la vidéo sur place. */
    prestation?: boolean
  }>(),
  { deliverables: () => [], isUploading: false, uploadProgress: null, compact: false, unpaid: false, prestation: false },
)

const emit = defineEmits<{ upload: [file: File] }>()

const upload = computed(() => activeUpload(props.shipment, props.deliverables))
const kindLabel = computed(() => videoLabel(upload.value?.kind ?? 'unboxing', props.prestation))
const { progress, remainingLabel } = useChrono(
  () => upload.value?.startedAt,
  () => upload.value?.deadlineAt,
)

/** Dernier livrable refusé de la vidéo en cours (pas de `.at` : lib TS < ES2022). */
const rejected = computed<Deliverable | null>(() => {
  const matches = props.deliverables.filter(
    (deliverable) =>
      deliverable.kind === upload.value?.kind
      && (deliverable.validation_status === 'rejected' || deliverable.validation_status === 'retouche_requested'),
  )
  return matches[matches.length - 1] ?? null
})

const percentage = computed(() => props.uploadProgress?.percentage ?? 0)

const fileInputRef = ref<HTMLInputElement | null>(null)
const isDragging = ref(false)

/** Ouvre le choix du fichier ; exposé pour l'action principale de la page. */
function openPicker(): void {
  if (props.isUploading) return
  fileInputRef.value?.click()
}

function emitFile(file: File | undefined | null): void {
  if (props.isUploading || !file) return
  emit('upload', file)
}

function handleFileSelect(event: Event): void {
  const input = event.target as HTMLInputElement
  emitFile(input.files?.[0])
  input.value = '' // permet de re-sélectionner le même fichier
}

function handleDrop(event: DragEvent): void {
  isDragging.value = false
  emitFile(event.dataTransfer?.files?.[0])
}

function handleDragOver(): void {
  if (!props.isUploading) isDragging.value = true
}

defineExpose({ openPicker })
</script>

<template>
  <div
    v-if="upload"
    class="rounded-[10px] border border-[rgba(25,132,150,0.3)] bg-[rgba(25,132,150,0.04)] p-3.5"
    data-testid="ugc-chrono-section"
  >
    <div class="flex items-center gap-3.5">
      <ChronoRing class="shrink-0" :progress="progress" :size="60" :stroke="5" :label="remainingLabel" sublabel="rest." />
      <div class="min-w-0 flex-1">
        <p class="text-xs font-semibold text-weact-700">À faire maintenant</p>
        <p class="mt-0.5 text-[15px] font-bold leading-5 text-balance text-gray-900">Envoyez votre vidéo {{ kindLabel }}</p>
        <p v-if="!compact" class="mt-0.5 text-xs text-gray-600">30 à 60 secondes · format vertical 9:16</p>
        <p class="mt-0.5 text-[13px] leading-[18px] text-gray-700">
          Avant le {{ formatBusinessDateTime(upload.deadlineAt, 'long') }}
        </p>
      </div>
    </div>

    <!-- Motif du refus, au-dessus du choix de fichier. Le délai reste celui d'origine. -->
    <div
      v-if="rejected"
      class="mt-3 flex items-start gap-2 rounded-md border p-3"
      :class="rejected.validation_status === 'rejected' ? 'border-red-200 bg-red-50' : 'border-orange-200 bg-orange-50'"
      data-testid="ugc-rejection-banner"
    >
      <AlertTriangle
        class="mt-0.5 h-3.5 w-3.5 shrink-0"
        :class="rejected.validation_status === 'rejected' ? 'text-[#DC2626]' : 'text-[#EA580C]'"
        aria-hidden="true"
      />
      <div class="min-w-0">
        <p class="text-xs font-semibold text-gray-900">{{ rejected.validation_status_label }}</p>
        <p v-if="rejected.review_note" class="mt-0.5 break-words text-xs leading-snug text-gray-700">
          {{ rejected.review_note }}
        </p>
      </div>
    </div>

    <div class="mt-3.5">
      <div
        class="relative flex min-h-[76px] cursor-pointer flex-col items-center justify-center gap-1 rounded-lg border-2 border-dashed bg-white p-3 text-center transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2"
        :class="isDragging ? 'border-weact ring-2 ring-weact/20' : 'border-weact/50 hover:border-weact'"
        role="button"
        tabindex="0"
        :aria-label="`Choisir une vidéo ${kindLabel} à envoyer`"
        data-testid="ugc-upload-dropzone"
        @click="openPicker"
        @keydown.enter.prevent="openPicker"
        @keydown.space.prevent="openPicker"
        @dragover.prevent="handleDragOver"
        @dragleave="isDragging = false"
        @drop.prevent="handleDrop"
      >
        <UploadCloud class="h-[22px] w-[22px] text-weact-700" aria-hidden="true" />
        <p class="text-sm font-semibold text-gray-900">Choisir une vidéo</p>
        <p class="text-xs text-gray-500">MP4, MOV ou AVI · 200&nbsp;Mo au plus</p>

        <div
          v-if="isUploading"
          class="absolute inset-0 flex flex-col items-center justify-center gap-2 rounded-md bg-white/90"
          data-testid="ugc-upload-progress"
        >
          <div class="h-2 w-3/4 overflow-hidden rounded-full bg-gray-200">
            <div class="h-full rounded-full bg-weact transition-all duration-300" :style="{ width: `${percentage}%` }" />
          </div>
          <p class="text-xs font-medium text-gray-700">{{ percentage }}% · envoi en cours…</p>
        </div>
      </div>
      <input
        ref="fileInputRef"
        type="file"
        accept="video/mp4,video/quicktime,video/x-msvideo,.mp4,.mov,.avi"
        class="hidden"
        data-testid="ugc-upload-input"
        @change="handleFileSelect"
      />
    </div>

    <div
      v-if="!compact || unpaid"
      class="mt-3 flex items-start gap-2 rounded-md border border-orange-200 bg-orange-50 p-3"
      :data-testid="unpaid ? 'ugc-upload-unpaid' : undefined"
    >
      <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0 text-[#EA580C]" aria-hidden="true" />
      <p v-if="unpaid" class="text-xs leading-snug text-orange-900">{{ PAY_RETURNED_UPLOAD_TEXT }}</p>
      <p v-else class="text-xs leading-snug text-orange-900">
        Si vous dépassez la date limite, votre compte sera <strong>automatiquement suspendu</strong> et votre abonnement bloqué.
      </p>
    </div>
  </div>
</template>
