<script setup lang="ts">
import { computed } from 'vue'
import { BadgeCheck, Loader2, PackageCheck, Truck } from 'lucide-vue-next'
import StatusPill from './StatusPill.vue'
import UgcFaceUploadPanel from './UgcFaceUploadPanel.vue'
import UgcBookingTimeline from './UgcBookingTimeline.vue'
import { activeUpload, isClosedByDispute, tunnelStatusToPillKind, UGC_UNBOXING_DAYS, type Deliverable, type Shipment, type UgcUploadProgress } from './ugc'

// Carte de suivi Face (écran 8A, story 3.4) — présentationnel pur : l'API,
// la modal de confirmation et les toasts vivent dans les pages (D-3.4.a).
// 4.2 : la carte émet `upload: [file]` (upload-on-select) ; la validation,
// l'appel API et les toasts restent dans les pages (D-4.2.a/D-4.2.l).
const props = withDefaults(
  defineProps<{
    shipment: Shipment
    /** Étape timeline dérivée par la page (ugcTunnelStep / ugcCandidatureTunnelStep). */
    current: number
    isSubmitting?: boolean
    isUploading?: boolean
    uploadProgress?: UgcUploadProgress | null
    /** Livrables du deal (4.6) — review_note du bandeau de refus + start du chrono Avis (D-4.6.b). */
    deliverables?: Deliverable[]
    /** L'envoi de la vidéo est déjà proposé ailleurs sur la page (carte du litige). */
    hideUpload?: boolean
  }>(),
  { isSubmitting: false, isUploading: false, uploadProgress: null, deliverables: () => [], hideUpload: false },
)

const emit = defineEmits<{ 'confirm-receipt': []; upload: [file: File] }>()

const pillKind = computed(() => tunnelStatusToPillKind(props.shipment.tunnel_status))
const isClosed = computed(() => isClosedByDispute(props.shipment))
const isShipped = computed(() => props.shipment.tunnel_status === 'shipped')
const hasActiveUpload = computed(() => activeUpload(props.shipment, props.deliverables) !== null)

function formatDateTime(iso: string): string {
  return new Intl.DateTimeFormat('fr-FR', { dateStyle: 'long', timeStyle: 'short' }).format(new Date(iso))
}

// --- Phase « en attente de validation » : Unboxing (4.2) OU Avis (4.6), même bloc. ---
const isUnboxingInReview = computed(() => props.shipment.tunnel_status === 'unboxing_in_review')
const isAvisInReview = computed(() => props.shipment.tunnel_status === 'avis_in_review')
const isInReview = computed(() => isUnboxingInReview.value || isAvisInReview.value)
const reviewTitle = computed(() => (isAvisInReview.value ? 'Vidéo Avis déposée' : 'Vidéo Unboxing déposée'))
</script>

<template>
  <div class="rounded-xl border border-gray-200 bg-white p-5" data-testid="ugc-face-tracking-card">
    <div class="mb-4 flex items-center justify-between">
      <h2 class="flex items-center gap-2 text-sm font-semibold text-gray-700">
        <Truck class="h-4 w-4 text-weact" />
        Suivi du colis
      </h2>
      <StatusPill :kind="pillKind">{{ shipment.tunnel_status_label }}</StatusPill>
    </div>

    <!-- Première consommation de la variante verticale (factorisée 3.2, écran 8A).
         :overdue volontairement non bindée (defer review 3.2 — épics 4-5, D-3.4.j). -->
    <UgcBookingTimeline v-if="!isClosed" :current="current" variant="vertical" class="mb-4" />

    <dl class="space-y-2 text-sm" :class="{ 'border-t border-gray-100 pt-4': !isClosed }">
      <div class="flex justify-between">
        <dt class="text-gray-500">Transporteur</dt>
        <dd class="font-medium text-gray-900">{{ shipment.transporteur }}</dd>
      </div>
      <div class="flex justify-between">
        <dt class="text-gray-500">Numéro de suivi</dt>
        <dd class="font-medium text-gray-900">{{ shipment.numero_suivi }}</dd>
      </div>
      <div class="flex justify-between">
        <dt class="text-gray-500">Expédié le</dt>
        <dd class="text-gray-900">{{ formatDateTime(shipment.shipped_at) }}</dd>
      </div>
      <div v-if="shipment.recu_le" class="flex justify-between">
        <dt class="text-gray-500">Reçu le</dt>
        <dd class="text-gray-900">{{ formatDateTime(shipment.recu_le) }}</dd>
      </div>
    </dl>

    <p v-if="shipment.note_envoi" class="mt-3 rounded-lg bg-gray-50 p-3 text-sm text-gray-700">{{ shipment.note_envoi }}</p>

    <!-- Étape 4 : « Produit reçu » (AC épic — présent avant réception) -->
    <div v-if="isShipped" class="mt-4 border-t border-gray-100 pt-4" data-testid="ugc-receipt-cta-zone">
      <p class="mb-3 text-xs text-gray-500">
        Confirmez uniquement quand le produit est entre vos mains — le chrono Unboxing
        ({{ UGC_UNBOXING_DAYS }} jours) démarre immédiatement.
      </p>
      <button
        type="button"
        class="flex w-full items-center justify-center gap-2 rounded-lg bg-weact px-4 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-weact/90 disabled:cursor-not-allowed disabled:opacity-50"
        :disabled="isSubmitting"
        data-testid="confirm-receipt-btn"
        @click="emit('confirm-receipt')"
      >
        <Loader2 v-if="isSubmitting" class="h-4 w-4 animate-spin" />
        <PackageCheck v-else class="h-4 w-4" />
        Produit reçu
      </button>
    </div>

    <!-- Étape 5/6 : vidéo attendue, Unboxing puis Avis -->
    <UgcFaceUploadPanel
      v-else-if="hasActiveUpload && !hideUpload"
      class="mt-4"
      :shipment="shipment"
      :deliverables="deliverables"
      :is-uploading="isUploading"
      :upload-progress="uploadProgress"
      @upload="emit('upload', $event)"
    />

    <!-- Post-upload : livrable déposé, en attente de validation Producteur — Unboxing (4.2) ou Avis (4.6) -->
    <div
      v-else-if="isInReview"
      class="mt-4 flex items-start gap-3 rounded-lg border border-[rgba(25,132,150,0.3)] bg-[rgba(25,132,150,0.04)] p-3"
      data-testid="ugc-deliverable-review-section"
    >
      <BadgeCheck class="mt-0.5 h-5 w-5 shrink-0 text-weact" />
      <div>
        <p class="text-sm font-semibold text-gray-900">{{ reviewTitle }}</p>
        <p class="mt-0.5 text-xs text-gray-600">
          En attente de validation du Producteur (sous 48&nbsp;h). Vous serez notifiée dès qu'il aura statué.
        </p>
      </div>
    </div>
  </div>
</template>
