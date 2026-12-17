<script setup lang="ts">
import { onMounted, ref, computed, nextTick } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  ArrowLeft,
  AlertCircle,
  Loader2,
  Trash2,
  Save,
  MapPin,
  Star,
  Briefcase,
  User,
  X,
  Camera,
  Video,
  ChevronLeft,
  ChevronRight,
  Ruler,
  Wallet,
  Play,
  Clock,
  Mail,
} from 'lucide-vue-next'
import { useAdminFaces } from '@/features/admin/composables/useAdminFaces'
import type { UpdateAdminFaceForm, AdminFacePhoto } from '@/features/admin/services/adminFacesApi'
import { getCategoryLabels, getNicheLabels } from '@/features/admin/utils/faceLabels'
import { labelledPortfolioVideos } from '@/features/face/lib/portfolioVideos'
import VideoPlayer from '@/components/media/VideoPlayer.vue'
import { TIER_PRESENTATION } from '@/features/face/tierPresentation'
import {
  ACCOUNT_DELETED_LABEL,
  ACCOUNT_DELETION_CONFIRM,
  ACCOUNT_DELETION_FAILURE,
  ACCOUNT_DELETION_SUCCESS,
  ACCOUNT_DELETION_TITLE,
  ACCOUNT_UPDATE_FAILURE,
  accountDeletionMessage,
  accountToggleFailure,
} from '@/features/admin/utils/accountDeletion'
import { useAdminAccountError } from '@/features/admin/composables/useAdminAccountError'
import AdminActionError from '@/features/admin/components/AdminActionError.vue'
import ConfirmModal from '@/components/ui/ConfirmModal.vue'
import AdminFaceSubscriptionSection from '@/features/admin/components/AdminFaceSubscriptionSection.vue'
import { useToast } from '@/composables/useToast'
import { useHqLightbox } from '@/composables/useHqLightbox'
import { COUNTRY_OPTIONS, COUNTRY_OPTION_VALUES } from '@/shared/constants/territoryOptions'

const route = useRoute()
const router = useRouter()
const { face, isLoading, error, fetchFace, updateFace, toggleActive, deleteFace } = useAdminFaces()
const toast = useToast()

const faceId = computed(() => route.params.id as string)
const portfolioVideos = computed(() => labelledPortfolioVideos(face.value?.videos))
const isEditing = ref(false)
const editForm = ref<UpdateAdminFaceForm>({})
const editErrors = ref<Record<string, string[]>>({})
/** Champs du formulaire qui affichent leur erreur sous la saisie. */
const FIELDS_WITH_ERROR = ['prenom', 'nom', 'username', 'is_exclusive', 'bio', 'ville', 'pays']
const isToggling = ref(false)

// L'exclusivité ne compte que si la Face est encore Élite : un drapeau resté
// sur une Face qui a perdu le palier s'affiche comme « Non ».
const exclusiveEffective = computed(
  () => face.value?.is_exclusive === true && face.value.subscription_tier === 'elite',
)

const exclusiveSlotsTaken = computed(() => face.value?.exclusive_slots_taken ?? 0)
const exclusiveSlotsMax = computed(() => face.value?.exclusive_slots_max ?? 4)
const exclusiveSlotsLabel = computed(
  () => `${exclusiveSlotsTaken.value} / ${exclusiveSlotsMax.value} places prises`,
)
// Une Face qui a déjà l'exclusivité peut toujours la décocher (la désactivation est toujours acceptée).
const exclusiveDisabledReason = computed<'tier' | 'full' | null>(() => {
  if (!face.value || face.value.is_exclusive) return null
  const tier = face.value.subscription_tier
  if (tier !== undefined && tier !== 'elite') return 'tier'
  if (exclusiveSlotsTaken.value >= exclusiveSlotsMax.value) return 'full'
  return null
})
const exclusiveDisabled = computed(() => exclusiveDisabledReason.value !== null)
const exclusiveHelp = computed(() => {
  if (exclusiveDisabledReason.value === 'tier') {
    const tier = face.value?.subscription_tier ?? 'free'
    return `Réservée aux Faces Élite. Cette Face est ${TIER_PRESENTATION[tier].name}.`
  }
  if (exclusiveDisabledReason.value === 'full') {
    return `Les ${exclusiveSlotsMax.value} places sont prises. Retirez d’abord l’exclusivité d’une autre Face.`
  }
  return `Place la Face en tête de la page 1. ${exclusiveSlotsTaken.value} / ${exclusiveSlotsMax.value} places prises.`
})
const showToggleModal = ref(false)
const showDeleteModal = ref(false)
const isDeleting = ref(false)
const { accountError, clearAccountError, showAccountError } = useAdminAccountError(() => fetchFace(faceId.value))

// Lightbox state
const lightboxModalRef = ref<HTMLDivElement | null>(null)
const lightboxIndex = ref<number | null>(null)
const lightboxPhoto = computed((): AdminFacePhoto | null => {
  if (lightboxIndex.value === null || !face.value) return null
  return face.value.photos[lightboxIndex.value] ?? null
})

// HQ à la demande : la lightbox affiche la variante large ; l'original ne se
// charge qu'au clic explicite sur « Voir l'original ». Règles src/can-view et
// reset showOriginal centralisés dans useHqLightbox.
const { showOriginal, lightboxSrc, canViewOriginal, reset: resetHqView } =
  useHqLightbox(lightboxPhoto)

// Video modal state
const videoModalUrl = ref<string | null>(null)
const videoModalHdUrl = ref<string | null>(null)
const videoModalPoster = ref<string | null>(null)
const videoModalTitle = ref('')

onMounted(() => {
  fetchFace(faceId.value)
})

function normalizeNullableText(value: string | null | undefined): string | null {
  if (value === undefined || value === null) {
    return null
  }

  const trimmed = value.trim()

  return trimmed === '' ? null : trimmed
}

const countryOptions = computed(() => {
  const currentPays = normalizeNullableText(editForm.value.pays)

  if (currentPays === null || COUNTRY_OPTION_VALUES.has(currentPays)) {
    return COUNTRY_OPTIONS
  }

  return [...COUNTRY_OPTIONS, { value: currentPays, label: currentPays }]
})

function buildUpdatePayload(): UpdateAdminFaceForm {
  if (!face.value) {
    return {}
  }

  const payload: UpdateAdminFaceForm = {}
  const currentFace = face.value
  const currentBio = normalizeNullableText(currentFace.bio)
  const nextBio = normalizeNullableText(editForm.value.bio)
  const currentVille = normalizeNullableText(currentFace.ville)
  const currentPays = normalizeNullableText(currentFace.pays)
  const nextPays = normalizeNullableText(editForm.value.pays)
  const nextVille = normalizeNullableText(editForm.value.ville)
  const hasPaysChanged = nextPays !== currentPays

  if (editForm.value.nom !== currentFace.nom) payload.nom = editForm.value.nom
  if (editForm.value.prenom !== currentFace.prenom) payload.prenom = editForm.value.prenom
  if (editForm.value.username !== currentFace.username) payload.username = editForm.value.username
  if (nextBio !== currentBio) payload.bio = nextBio
  if (hasPaysChanged && nextPays !== 'Bénin') {
    payload.ville = null
  } else if (nextVille !== currentVille) {
    payload.ville = nextVille
  }
  if (hasPaysChanged) payload.pays = nextPays

  if (JSON.stringify(editForm.value.categories ?? []) !== JSON.stringify(currentFace.categories?.map((c) => c.value) ?? [])) {
    payload.categories = editForm.value.categories
  }

  if (JSON.stringify(editForm.value.niches ?? []) !== JSON.stringify(currentFace.niches?.map((n) => n.value) ?? [])) {
    payload.niches = editForm.value.niches
  }

  if (editForm.value.is_available !== currentFace.is_available) {
    payload.is_available = editForm.value.is_available
  }

  if (editForm.value.is_exclusive !== currentFace.is_exclusive) {
    payload.is_exclusive = editForm.value.is_exclusive
  }

  return payload
}

function startEdit(): void {
  if (!face.value) return
  editForm.value = {
    nom: face.value.nom,
    prenom: face.value.prenom,
    username: face.value.username,
    bio: face.value.bio,
    ville: face.value.ville,
    pays: face.value.pays,
    categories: face.value.categories?.map((c: { value: string }) => c.value) ?? [],
    niches: face.value.niches?.map((n: { value: string }) => n.value) ?? [],
    is_available: face.value.is_available,
    is_exclusive: face.value.is_exclusive,
  }
  editErrors.value = {}
  clearAccountError()
  isEditing.value = true
}

function cancelEdit(): void {
  isEditing.value = false
  editErrors.value = {}
  clearAccountError()
}

async function saveEdit(): Promise<void> {
  editErrors.value = {}
  clearAccountError()

  const result = await updateFace(faceId.value, buildUpdatePayload())
  if (result.success) {
    isEditing.value = false
    toast.success(result.message ?? 'Profil mis à jour')
  } else {
    editErrors.value = result.errors ?? {}
    if (result.code === 'EXCLUSIVITY_SLOTS_FULL' && face.value) {
      // Une autre Face a pris la dernière place : le compteur passe à 4 / 4
      // sur place (la case se désactive et l'aide dit pourquoi), sans recharger
      // la fiche ni toucher au reste de la saisie. La demande refusée est
      // décochée pour qu'un nouvel enregistrement ne la renvoie pas.
      face.value = { ...face.value, exclusive_slots_taken: face.value.exclusive_slots_max ?? 4 }
      editForm.value.is_exclusive = false
      delete editErrors.value.is_exclusive
      return
    }
    if (result.code === 'account_deleted') isEditing.value = false
    await showAccountError(result, ACCOUNT_UPDATE_FAILURE, FIELDS_WITH_ERROR)
  }
}

async function confirmToggleActive(): Promise<void> {
  showToggleModal.value = false
  clearAccountError()
  const wasActive = face.value?.is_active !== false
  isToggling.value = true
  const result = await toggleActive(faceId.value)
  isToggling.value = false

  if (result.success) {
    const action = face.value?.is_active !== false ? 'activé' : 'désactivé'
    toast.success(result.message ?? `Compte ${action}`)
  } else {
    await showAccountError(result, accountToggleFailure(wasActive))
  }
}

const deletionName = computed(() => `${face.value?.prenom ?? ''} ${face.value?.nom ?? ''}`.trim() || (face.value?.username ?? ''))

async function confirmDelete(): Promise<void> {
  showDeleteModal.value = false
  clearAccountError()
  isDeleting.value = true
  const result = await deleteFace(faceId.value)
  isDeleting.value = false

  if (result.success) {
    toast.success(result.message ?? ACCOUNT_DELETION_SUCCESS)
    if (result.warning) toast.warning(result.warning, { duration: 7000 })
    router.push({ name: 'admin-faces-list' })
  } else {
    await showAccountError(result, ACCOUNT_DELETION_FAILURE)
  }
}

function goBack(): void {
  router.push({ name: 'admin-faces-list' })
}

// Lightbox functions
function openLightbox(index: number): void {
  lightboxIndex.value = index
  resetHqView()
  nextTick(() => {
    lightboxModalRef.value?.focus()
  })
}

function closeLightbox(): void {
  lightboxIndex.value = null
  resetHqView()
}

function prevPhoto(): void {
  if (lightboxIndex.value === null || !face.value) return
  lightboxIndex.value =
    lightboxIndex.value > 0 ? lightboxIndex.value - 1 : face.value.photos.length - 1
  resetHqView()
}

function nextPhoto(): void {
  if (lightboxIndex.value === null || !face.value) return
  lightboxIndex.value =
    lightboxIndex.value < face.value.photos.length - 1 ? lightboxIndex.value + 1 : 0
  resetHqView()
}

function handleLightboxKeydown(event: KeyboardEvent): void {
  if (lightboxIndex.value === null) return
  switch (event.key) {
    case 'Escape':
      closeLightbox()
      break
    case 'ArrowLeft':
      prevPhoto()
      break
    case 'ArrowRight':
      nextPhoto()
      break
  }
}

// Video modal functions
function openVideoModal(
  url: string,
  hdUrl: string | null | undefined,
  title: string,
  poster?: string | null,
): void {
  videoModalUrl.value = url
  videoModalHdUrl.value = hdUrl ?? null
  videoModalPoster.value = poster ?? null
  videoModalTitle.value = title
}

function closeVideoModal(): void {
  videoModalUrl.value = null
  videoModalHdUrl.value = null
  videoModalPoster.value = null
  videoModalTitle.value = ''
}
</script>

<template>
  <div class="space-y-6">
    <!-- Back button -->
    <button
      @click="goBack"
      class="inline-flex items-center gap-2 text-sm text-gray-600 hover:text-gray-900 transition-colors"
      data-testid="back-button"
    >
      <ArrowLeft class="h-4 w-4" />
      Retour à la liste
    </button>

    <!-- Loading State -->
    <div
      v-if="isLoading && !face"
      class="flex items-center justify-center py-12"
      data-testid="loading-state"
    >
      <Loader2 class="h-8 w-8 text-primary-500 animate-spin" />
    </div>

    <!-- Error State -->
    <div
      v-if="error && !face"
      class="rounded-lg bg-red-50 border border-red-200 p-4 flex items-start gap-3"
      role="alert"
      data-testid="error-message"
    >
      <AlertCircle class="h-5 w-5 text-red-500 mt-0.5 shrink-0" />
      <p class="text-sm text-red-700">{{ error }}</p>
    </div>

    <!-- Face Detail -->
    <template v-if="face">
      <!-- Header with actions -->
      <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
        <div class="flex items-center gap-4">
          <img
            v-if="face.thumbnail_url || face.profile_photo_url"
            :src="face.thumbnail_url ?? face.profile_photo_url ?? undefined"
            :alt="`${face.prenom} ${face.nom}`"
            class="h-16 w-16 rounded-full object-cover shrink-0"
          />
          <div v-else class="h-16 w-16 rounded-full bg-primary-100 flex items-center justify-center text-xl font-bold text-primary-700 shrink-0">
            {{ (face.prenom?.[0] ?? '').toUpperCase() }}{{ (face.nom?.[0] ?? '').toUpperCase() }}
          </div>
          <div>
            <h1 class="text-2xl font-bold text-gray-900" data-testid="face-name">
              {{ face.prenom }} {{ face.nom }}
            </h1>
            <div class="flex items-center gap-2">
              <p class="text-sm text-gray-500">@{{ face.username }}</p>
              <span
                v-if="!face.anonymized_at"
                class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium"
                :class="face.is_active !== false ? 'bg-green-100 text-green-700' : 'bg-gray-100 text-gray-600'"
                data-testid="status-badge"
              >
                {{ face.is_active !== false ? 'Actif' : 'Inactif' }}
              </span>
            </div>
          </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <span
            v-if="face.anonymized_at"
            class="inline-flex items-center rounded-full bg-gray-100 px-3 py-1 text-sm font-medium text-gray-700"
            data-testid="account-deleted"
          >
            {{ ACCOUNT_DELETED_LABEL }}
          </span>
          <template v-else-if="!isEditing">
            <button
              @click="showToggleModal = true"
              :disabled="isToggling"
              class="inline-flex items-center gap-2 rounded-lg border px-4 py-2 text-sm font-medium transition-colors disabled:opacity-50"
              :class="face.is_active !== false
                ? 'border-amber-300 bg-amber-50 text-amber-700 hover:bg-amber-100'
                : 'border-green-300 bg-green-50 text-green-700 hover:bg-green-100'"
              data-testid="toggle-active-button"
            >
              {{ face.is_active !== false ? 'Désactiver' : 'Activer' }}
            </button>
            <button
              @click="startEdit"
              class="inline-flex items-center gap-2 rounded-lg bg-primary-500 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700 transition-colors"
              data-testid="edit-button"
            >
              Modifier
            </button>
            <button
              @click="showDeleteModal = true"
              :disabled="isDeleting"
              class="inline-flex items-center gap-2 rounded-lg bg-red-500 px-4 py-2 text-sm font-medium text-white hover:bg-red-700 transition-colors disabled:opacity-50"
              data-testid="delete-button"
            >
              <Loader2 v-if="isDeleting" class="h-4 w-4 animate-spin" aria-hidden="true" />
              <Trash2 v-else class="h-4 w-4" aria-hidden="true" />
              Supprimer
            </button>
          </template>
          <template v-else>
            <button
              @click="saveEdit"
              :disabled="isLoading"
              class="inline-flex items-center gap-2 rounded-lg bg-primary-500 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700 transition-colors disabled:opacity-50"
              data-testid="save-button"
            >
              <Save class="h-4 w-4" />
              Enregistrer
            </button>
            <button
              @click="cancelEdit"
              class="inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 transition-colors"
              data-testid="cancel-button"
            >
              <X class="h-4 w-4" />
              Annuler
            </button>
          </template>
        </div>
      </div>

      <AdminActionError :message="accountError" />

      <!-- Premium subscription management (FEATURE-FP-1.11) -->
      <AdminFaceSubscriptionSection :face-id="faceId" :account-deleted="Boolean(face.anonymized_at)" />

      <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <!-- Section 1: Personal Info -->
        <section class="bg-white rounded-xl border border-gray-200 p-6" data-testid="personal-info-section">
          <h2 class="text-lg font-semibold text-gray-900 mb-4 flex items-center gap-2">
            <User class="h-5 w-5 text-gray-400" />
            Informations personnelles
          </h2>

          <template v-if="!isEditing">
            <dl class="space-y-3">
              <div class="flex justify-between">
                <dt class="text-sm text-gray-500">Prénom</dt>
                <dd class="text-sm font-medium text-gray-900">{{ face.prenom }}</dd>
              </div>
              <div class="flex justify-between">
                <dt class="text-sm text-gray-500">Nom</dt>
                <dd class="text-sm font-medium text-gray-900">{{ face.nom }}</dd>
              </div>
              <div class="flex justify-between">
                <dt class="text-sm text-gray-500">Username</dt>
                <dd class="text-sm font-medium text-gray-900">@{{ face.username }}</dd>
              </div>
              <div class="flex justify-between">
                <dt class="text-sm text-gray-500 flex items-center gap-1.5">
                  <Mail class="w-4 h-4" />
                  Email
                </dt>
                <dd class="text-sm font-medium text-gray-900">
                  <a v-if="face.email" :href="`mailto:${face.email}`" class="text-weact hover:underline">
                    {{ face.email }}
                  </a>
                  <span v-else>—</span>
                </dd>
              </div>
              <div class="flex justify-between items-start gap-4">
                <dt class="text-sm text-gray-500">Numéro WhatsApp</dt>
                <dd class="text-sm font-medium text-gray-900 text-right">{{ face.whatsapp_number || '—' }}</dd>
              </div>
              <div class="flex justify-between items-start">
                <dt class="text-sm text-gray-500">Catégories</dt>
                <dd class="text-sm font-medium text-gray-900 text-right">{{ getCategoryLabels(face.categories) }}</dd>
              </div>
              <div class="flex justify-between items-start">
                <dt class="text-sm text-gray-500">Niches</dt>
                <dd class="text-sm font-medium text-gray-900 text-right">{{ getNicheLabels(face.niches) }}</dd>
              </div>
              <div class="flex justify-between">
                <dt class="text-sm text-gray-500">Disponibilité</dt>
                <dd>
                  <span
                    class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium"
                    :class="face.is_available ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-700'"
                  >
                    {{ face.is_available ? 'Disponible' : 'Indisponible' }}
                  </span>
                </dd>
              </div>
              <div class="flex justify-between items-start gap-4">
                <dt class="text-sm text-gray-500">Exclusivité Élite</dt>
                <dd class="flex flex-col items-end gap-1">
                  <span
                    class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-medium"
                    :class="exclusiveEffective ? 'bg-amber-100 text-amber-800' : 'bg-gray-100 text-gray-600'"
                    data-testid="exclusive-badge"
                  >
                    <Star v-if="exclusiveEffective" class="h-3.5 w-3.5" aria-hidden="true" />
                    {{ exclusiveEffective ? 'En tête de la page 1' : 'Non' }}
                  </span>
                  <span class="text-xs text-gray-500" data-testid="exclusive-slots">{{ exclusiveSlotsLabel }}</span>
                </dd>
              </div>
            </dl>
          </template>

          <!-- Edit Form -->
          <template v-else>
            <div class="space-y-4">
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Prénom</label>
                <input
                  v-model="editForm.prenom"
                  type="text"
                  class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 focus:border-primary-500"
                  data-testid="edit-prenom"
                />
                <p v-if="editErrors.prenom" class="mt-1 text-xs text-red-600">{{ editErrors.prenom[0] }}</p>
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Nom</label>
                <input
                  v-model="editForm.nom"
                  type="text"
                  class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 focus:border-primary-500"
                  data-testid="edit-nom"
                />
                <p v-if="editErrors.nom" class="mt-1 text-xs text-red-600">{{ editErrors.nom[0] }}</p>
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Username</label>
                <input
                  v-model="editForm.username"
                  type="text"
                  class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 focus:border-primary-500"
                  data-testid="edit-username"
                />
                <p v-if="editErrors.username" class="mt-1 text-xs text-red-600">{{ editErrors.username[0] }}</p>
              </div>
              <div data-testid="edit-categories">
                <label class="block text-sm font-medium text-gray-700 mb-2">Catégories</label>
                <div class="flex flex-wrap gap-2">
                  <label
                    v-for="cat in [
                      { value: 'acteur', label: 'Acteur' },
                      { value: 'influenceur', label: 'Influenceur' },
                      { value: 'createur', label: 'Créateur de contenu' },
                      { value: 'mannequin', label: 'Mannequin' },
                      { value: 'figurant', label: 'Figurant' },
                      { value: 'modele_photo', label: 'Modèle Photo' },
                      { value: 'egerie', label: 'Égérie' },
                    ]"
                    :key="cat.value"
                    class="inline-flex items-center gap-1.5 cursor-pointer"
                  >
                    <input
                      type="checkbox"
                      :value="cat.value"
                      v-model="editForm.categories"
                      class="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500"
                    />
                    <span class="text-sm text-gray-700">{{ cat.label }}</span>
                  </label>
                </div>
              </div>
              <div data-testid="edit-niches">
                <label class="block text-sm font-medium text-gray-700 mb-2">Niches</label>
                <div class="flex flex-wrap gap-2">
                  <label
                    v-for="niche in [
                      { value: 'beaute', label: 'Beauté' },
                      { value: 'nourriture', label: 'Nourriture' },
                      { value: 'decouverte', label: 'Découverte' },
                      { value: 'mode', label: 'Mode' },
                    ]"
                    :key="niche.value"
                    class="inline-flex items-center gap-1.5 cursor-pointer"
                  >
                    <input
                      type="checkbox"
                      :value="niche.value"
                      v-model="editForm.niches"
                      class="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500"
                    />
                    <span class="text-sm text-gray-700">{{ niche.label }}</span>
                  </label>
                </div>
              </div>
              <div class="grid gap-3 sm:grid-cols-2">
                <label class="flex items-center gap-2 self-start rounded-lg border border-gray-200 px-3 py-2">
                  <input
                    v-model="editForm.is_available"
                    type="checkbox"
                    id="edit-availability"
                    class="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500"
                    data-testid="edit-availability"
                  />
                  <span class="text-sm text-gray-700">Disponible</span>
                </label>
                <div>
                  <label
                    for="edit-exclusive"
                    class="flex items-center gap-2 rounded-lg border border-amber-200 bg-amber-50/60 px-3 py-2"
                    :class="exclusiveDisabled ? 'cursor-not-allowed' : 'cursor-pointer'"
                  >
                    <input
                      v-model="editForm.is_exclusive"
                      type="checkbox"
                      id="edit-exclusive"
                      :disabled="exclusiveDisabled"
                      :aria-describedby="editErrors.is_exclusive ? 'edit-exclusive-help edit-exclusive-error' : 'edit-exclusive-help'"
                      class="h-4 w-4 rounded border-amber-300 text-amber-500 focus:ring-amber-400"
                      data-testid="edit-exclusive"
                    />
                    <Star class="h-4 w-4 text-amber-600" aria-hidden="true" />
                    <span class="text-sm text-gray-700">Exclusivité Élite</span>
                  </label>
                  <p id="edit-exclusive-help" class="mt-1 text-xs text-gray-600" aria-live="polite" data-testid="exclusive-help">
                    {{ exclusiveHelp }}
                  </p>
                  <p
                    id="edit-exclusive-error"
                    class="mt-1 text-xs text-red-700"
                    aria-live="polite"
                    data-testid="exclusive-error"
                  >
                    {{ editErrors.is_exclusive?.[0] }}
                  </p>
                </div>
              </div>
            </div>
          </template>
        </section>

        <!-- Section 2: Bio & Location -->
        <section class="bg-white rounded-xl border border-gray-200 p-6" data-testid="bio-location-section">
          <h2 class="text-lg font-semibold text-gray-900 mb-4 flex items-center gap-2">
            <MapPin class="h-5 w-5 text-gray-400" />
            Bio & Localisation
          </h2>

          <template v-if="!isEditing">
            <dl class="space-y-3">
              <div>
                <dt class="text-sm text-gray-500 mb-1">Bio</dt>
                <dd class="text-sm text-gray-900">{{ face.bio || '—' }}</dd>
              </div>
              <div class="flex justify-between">
                <dt class="text-sm text-gray-500">Ville</dt>
                <dd class="text-sm font-medium text-gray-900">{{ face.ville || '—' }}</dd>
              </div>
              <div class="flex justify-between">
                <dt class="text-sm text-gray-500">Pays de résidence</dt>
                <dd class="text-sm font-medium text-gray-900">{{ face.pays || '—' }}</dd>
              </div>
            </dl>
          </template>

          <template v-else>
            <div class="space-y-4">
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Bio</label>
                <textarea
                  v-model="editForm.bio"
                  rows="4"
                  class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 focus:border-primary-500"
                  data-testid="edit-bio"
                />
                <p v-if="editErrors.bio" class="mt-1 text-xs text-red-600">{{ editErrors.bio[0] }}</p>
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Ville</label>
                <input
                  v-model="editForm.ville"
                  type="text"
                  class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 focus:border-primary-500"
                  data-testid="edit-ville"
                />
                <p v-if="editErrors.ville" class="mt-1 text-xs text-red-600">{{ editErrors.ville[0] }}</p>
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Pays de résidence</label>
                <select
                  v-model="editForm.pays"
                  class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 focus:border-primary-500"
                  data-testid="edit-pays"
                >
                  <option value="" disabled>Sélectionnez un pays</option>
                  <option v-for="option in countryOptions" :key="option.value" :value="option.value">
                    {{ option.label }}
                  </option>
                </select>
                <p v-if="editErrors.pays" class="mt-1 text-xs text-red-600">{{ editErrors.pays[0] }}</p>
              </div>
            </div>
          </template>
        </section>
      </div>

      <!-- Section 3: Photos (full width) -->
      <section class="bg-white rounded-xl border border-gray-200 p-6" data-testid="photos-section">
        <h2 class="text-lg font-semibold text-gray-900 mb-4 flex items-center gap-2">
          <Camera class="h-5 w-5 text-gray-400" />
          Photos
          <span v-if="face.photos_count" class="text-sm font-normal text-gray-500">({{ face.photos_count }})</span>
        </h2>

        <template v-if="face.photos && face.photos.length > 0">
          <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
            <button
              v-for="(photo, index) in face.photos"
              :key="photo.id"
              type="button"
              class="group relative aspect-square overflow-hidden rounded-lg bg-gray-100"
              @click="openLightbox(index)"
              :data-testid="`photo-${index}`"
            >
              <img
                :src="photo.thumbnail_url || photo.photo_url"
                :alt="`Photo ${index + 1}`"
                class="h-full w-full object-cover transition-transform duration-300 group-hover:scale-110"
              />
              <div class="absolute inset-0 bg-black/0 transition-colors group-hover:bg-black/20" />
            </button>
          </div>
        </template>

        <div v-else class="text-center py-8 text-gray-400" data-testid="photos-empty">
          <Camera class="mx-auto h-10 w-10 mb-2" />
          <p class="text-sm">Aucune photo importée</p>
        </div>
      </section>

      <!-- Section 4: Videos -->
      <section class="bg-white rounded-xl border border-gray-200 p-6" data-testid="videos-section">
        <h2 class="text-lg font-semibold text-gray-900 mb-4 flex items-center gap-2">
          <Video class="h-5 w-5 text-gray-400" />
          Vidéos
        </h2>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <!-- Presentation Video -->
          <div class="rounded-lg border border-gray-200 p-4" data-testid="presentation-video">
            <h3 class="text-sm font-medium text-gray-700 mb-3">Vidéo de présentation</h3>
            <template v-if="face.presentation_video_url">
              <button
                type="button"
                class="relative w-full aspect-video rounded-lg bg-gray-100 overflow-hidden group"
                @click="openVideoModal(face.presentation_video_url!, face.presentation_video_hd_url, 'Vidéo de présentation', face.presentation_video_thumbnail_url)"
              >
                <img
                  v-if="face.presentation_video_thumbnail_url"
                  :src="face.presentation_video_thumbnail_url"
                  alt="Miniature vidéo de présentation"
                  class="h-full w-full object-cover"
                />
                <div class="absolute inset-0 flex items-center justify-center bg-black/30 group-hover:bg-black/40 transition-colors">
                  <div class="h-12 w-12 rounded-full bg-white/90 flex items-center justify-center">
                    <Play class="h-6 w-6 text-gray-900 ml-0.5" />
                  </div>
                </div>
              </button>
            </template>
            <div v-else class="text-center py-6 text-gray-400">
              <Video class="mx-auto h-8 w-8 mb-1" />
              <p class="text-xs">Pas de vidéo</p>
            </div>
          </div>

          <!-- Portfolio Videos -->
          <div class="rounded-lg border border-gray-200 p-4" data-testid="portfolio-videos">
            <h3 class="text-sm font-medium text-gray-700 mb-3">Vidéos du portfolio</h3>
            <div v-if="portfolioVideos.length > 0" class="space-y-4">
              <div
                v-for="(item, index) in portfolioVideos"
                :key="item.video.id"
                :data-testid="`portfolio-video-${index}`"
              >
                <p class="text-xs font-medium text-gray-600 mb-1.5">{{ item.label }}</p>
                <button
                  type="button"
                  class="relative w-full aspect-video rounded-lg bg-gray-100 overflow-hidden group"
                  @click="openVideoModal(item.video.video_url!, item.video.video_hd_url, item.label, item.video.thumbnail_url)"
                >
                  <img
                    v-if="item.video.thumbnail_url"
                    :src="item.video.thumbnail_url"
                    :alt="`Miniature ${item.label}`"
                    class="h-full w-full object-cover"
                    :class="item.video.is_locked ? 'grayscale brightness-50' : ''"
                  />
                  <span
                    v-if="item.video.is_locked"
                    class="absolute left-2 top-2 rounded-full bg-black/70 px-2.5 py-1 text-xs font-medium text-white"
                  >
                    Non visible : palier actuel
                  </span>
                  <div class="absolute inset-0 flex items-center justify-center bg-black/30 group-hover:bg-black/40 transition-colors">
                    <div class="h-12 w-12 rounded-full bg-white/90 flex items-center justify-center">
                      <Play class="h-6 w-6 text-gray-900 ml-0.5" />
                    </div>
                  </div>
                </button>
              </div>
            </div>
            <div v-else class="text-center py-6 text-gray-400">
              <Video class="mx-auto h-8 w-8 mb-1" />
              <p class="text-xs">Pas de vidéo</p>
            </div>
          </div>
        </div>
      </section>

      <!-- Section 5: Experiences -->
      <section class="bg-white rounded-xl border border-gray-200 p-6" data-testid="experiences-section">
        <h2 class="text-lg font-semibold text-gray-900 mb-4 flex items-center gap-2">
          <Briefcase class="h-5 w-5 text-gray-400" />
          Expériences professionnelles
          <span v-if="face.experiences_count" class="text-sm font-normal text-gray-500">({{ face.experiences_count }})</span>
        </h2>

        <template v-if="face.experiences && face.experiences.length > 0">
          <div class="space-y-4">
            <div
              v-for="exp in face.experiences"
              :key="exp.id"
              class="border-l-2 border-primary-200 pl-4 py-1"
              :data-testid="`experience-${exp.id}`"
            >
              <div class="flex items-center gap-2">
                <h3 class="text-sm font-semibold text-gray-900">{{ exp.titre }}</h3>
                <span
                  v-if="exp.is_ongoing"
                  class="inline-flex items-center rounded-full bg-blue-100 px-2 py-0.5 text-xs font-medium text-blue-700"
                >
                  En cours
                </span>
              </div>
              <p v-if="exp.description" class="mt-1 text-sm text-gray-600">{{ exp.description }}</p>
              <p class="mt-1 text-xs text-gray-400 flex items-center gap-1">
                <Clock class="h-3 w-3" />
                {{ exp.formatted_period }}
              </p>
            </div>
          </div>
        </template>

        <div v-else class="text-center py-8 text-gray-400" data-testid="experiences-empty">
          <Briefcase class="mx-auto h-10 w-10 mb-2" />
          <p class="text-sm">Aucune expérience renseignée</p>
        </div>
      </section>

      <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <!-- Section 6: Physical Characteristics -->
        <section class="bg-white rounded-xl border border-gray-200 p-6" data-testid="physical-section">
          <h2 class="text-lg font-semibold text-gray-900 mb-4 flex items-center gap-2">
            <Ruler class="h-5 w-5 text-gray-400" />
            Caractéristiques physiques
          </h2>
          <dl class="space-y-3">
            <div class="flex justify-between">
              <dt class="text-sm text-gray-500">Stature</dt>
              <dd class="text-sm font-medium text-gray-900">
                {{ face.taille ? `${face.taille} cm` : 'Non renseignée' }}
              </dd>
            </div>
            <div class="flex justify-between">
              <dt class="text-sm text-gray-500">T-shirt</dt>
              <dd class="text-sm font-medium text-gray-900" data-testid="face-taille-tshirt">
                {{ face.taille_tshirt || 'Non renseignée' }}
              </dd>
            </div>
            <div class="flex justify-between">
              <dt class="text-sm text-gray-500">Veste</dt>
              <dd class="text-sm font-medium text-gray-900" data-testid="face-taille-veste">
                {{ face.taille_veste || 'Non renseignée' }}
              </dd>
            </div>
            <div class="flex justify-between">
              <dt class="text-sm text-gray-500">Pantalon (taille EU)</dt>
              <dd class="text-sm font-medium text-gray-900" data-testid="face-taille-pantalon">
                {{ face.taille_pantalon || 'Non renseignée' }}
              </dd>
            </div>
            <div class="flex justify-between">
              <dt class="text-sm text-gray-500">Pointure (EU)</dt>
              <dd class="text-sm font-medium text-gray-900" data-testid="face-pointure">
                {{ face.pointure || 'Non renseignée' }}
              </dd>
            </div>
            <div class="flex justify-between">
              <dt class="text-sm text-gray-500">Poids</dt>
              <dd class="text-sm font-medium text-gray-900">
                {{ face.poids ? `${face.poids} kg` : 'Non renseigné' }}
              </dd>
            </div>
          </dl>
        </section>

        <!-- Section 7: Tariffs -->
        <section class="bg-white rounded-xl border border-gray-200 p-6" data-testid="tariffs-section">
          <h2 class="text-lg font-semibold text-gray-900 mb-4 flex items-center gap-2">
            <Wallet class="h-5 w-5 text-gray-400" />
            Tarifs
          </h2>
          <dl class="space-y-3">
            <div class="flex justify-between">
              <dt class="text-sm text-gray-500">Tarif demi-journée</dt>
              <dd class="text-sm font-medium text-gray-900">
                {{ face.formatted_tarif_horaire || 'Non renseigné' }}
              </dd>
            </div>
            <div class="flex justify-between">
              <dt class="text-sm text-gray-500">Tarif journalier</dt>
              <dd class="text-sm font-medium text-gray-900">
                {{ face.formatted_tarif_journalier || 'Non renseigné' }}
              </dd>
            </div>
          </dl>
        </section>

        <!-- Stats & Profile Completion -->
        <section class="bg-white rounded-xl border border-gray-200 p-6" data-testid="stats-section">
          <h2 class="text-lg font-semibold text-gray-900 mb-4 flex items-center gap-2">
            <Star class="h-5 w-5 text-gray-400" />
            Statistiques & Profil
          </h2>
          <dl class="space-y-3">
            <div class="flex justify-between">
              <dt class="text-sm text-gray-500">Note moyenne</dt>
              <dd class="text-sm font-medium text-gray-900">
                {{ face.average_rating ? `${face.average_rating}/5` : '—' }}
              </dd>
            </div>
            <div class="flex justify-between">
              <dt class="text-sm text-gray-500">Nombre d'avis</dt>
              <dd class="text-sm font-medium text-gray-900">{{ face.ratings_count ?? 0 }}</dd>
            </div>
            <div class="flex justify-between">
              <dt class="text-sm text-gray-500">Profil complété</dt>
              <dd class="text-sm font-medium" :class="face.profile_completion_is_complete ? 'text-green-600' : 'text-amber-600'">
                {{ face.profile_completion_percentage }}%
              </dd>
            </div>
          </dl>
          <template v-if="face.profile_completion_missing && face.profile_completion_missing.length > 0">
            <div class="mt-3 pt-3 border-t border-gray-100">
              <p class="text-xs text-gray-500 mb-1">Éléments manquants :</p>
              <ul class="space-y-1">
                <li
                  v-for="item in face.profile_completion_missing"
                  :key="item.key"
                  class="text-xs text-amber-600"
                >
                  &bull; {{ item.label }}
                </li>
              </ul>
            </div>
          </template>
        </section>

        <!-- Metadata -->
        <section class="bg-white rounded-xl border border-gray-200 p-6" data-testid="metadata-section">
          <h2 class="text-lg font-semibold text-gray-900 mb-4 flex items-center gap-2">
            <Briefcase class="h-5 w-5 text-gray-400" />
            Métadonnées
          </h2>
          <dl class="space-y-3">
            <div class="flex justify-between">
              <dt class="text-sm text-gray-500">ID</dt>
              <dd class="text-sm font-medium text-gray-900">#{{ face.id }}</dd>
            </div>
            <div class="flex justify-between">
              <dt class="text-sm text-gray-500">Date de création</dt>
              <dd class="text-sm font-medium text-gray-900">
                {{ new Date(face.created_at).toLocaleDateString('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' }) }}
              </dd>
            </div>
          </dl>
        </section>
      </div>
    </template>

    <!-- Photo Lightbox Modal -->
    <Teleport to="body">
      <div
        v-if="lightboxPhoto"
        ref="lightboxModalRef"
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/90 p-4 outline-none"
        tabindex="0"
        @click.self="closeLightbox"
        @keydown="handleLightboxKeydown"
        data-testid="lightbox-modal"
      >
        <button
          type="button"
          class="absolute right-4 top-4 flex h-10 w-10 items-center justify-center rounded-full bg-white/10 text-white transition-colors hover:bg-white/20"
          @click="closeLightbox"
        >
          <X class="h-6 w-6" />
        </button>

        <button
          v-if="face && face.photos.length > 1"
          type="button"
          class="absolute left-4 flex h-12 w-12 items-center justify-center rounded-full bg-white/10 text-white transition-colors hover:bg-white/20"
          @click="prevPhoto"
        >
          <ChevronLeft class="h-8 w-8" />
        </button>

        <img
          :src="lightboxSrc"
          :alt="`Photo ${lightboxIndex! + 1}`"
          class="max-h-[85vh] max-w-[90vw] rounded-lg object-contain"
          data-testid="lightbox-image"
        />

        <!-- HQ à la demande -->
        <button
          v-if="!showOriginal && canViewOriginal"
          type="button"
          class="absolute bottom-16 left-1/2 -translate-x-1/2 rounded-full bg-white/10 px-4 py-2 text-sm text-white transition-colors hover:bg-white/20"
          data-testid="lightbox-view-original"
          @click="showOriginal = true"
        >
          Voir l'original
        </button>

        <button
          v-if="face && face.photos.length > 1"
          type="button"
          class="absolute right-4 flex h-12 w-12 items-center justify-center rounded-full bg-white/10 text-white transition-colors hover:bg-white/20"
          @click="nextPhoto"
        >
          <ChevronRight class="h-8 w-8" />
        </button>

        <div class="absolute bottom-4 left-1/2 -translate-x-1/2 rounded-full bg-black/50 px-4 py-2 text-sm text-white">
          {{ lightboxIndex! + 1 }} / {{ face?.photos.length }}
        </div>
      </div>
    </Teleport>

    <!-- Toggle Active Confirmation Modal -->
    <ConfirmModal
      v-if="face"
      :is-open="showToggleModal"
      :title="face.is_active !== false ? 'Désactiver ce compte' : 'Réactiver ce compte'"
      :message="face.is_active !== false
        ? `Êtes-vous sûr de vouloir désactiver le compte de ${face.prenom} ${face.nom} ? L'utilisateur ne pourra plus se connecter.`
        : `Êtes-vous sûr de vouloir réactiver le compte de ${face.prenom} ${face.nom} ?`"
      :confirm-text="face.is_active !== false ? 'Désactiver' : 'Réactiver'"
      variant="warning"
      @confirm="confirmToggleActive"
      @cancel="showToggleModal = false"
    />

    <!-- Delete Confirmation Modal -->
    <ConfirmModal
      v-if="face"
      :is-open="showDeleteModal"
      :title="ACCOUNT_DELETION_TITLE"
      :message="accountDeletionMessage(deletionName)"
      :confirm-text="ACCOUNT_DELETION_CONFIRM"
      variant="danger"
      @confirm="confirmDelete"
      @cancel="showDeleteModal = false"
    />

    <!-- Video Player Modal -->
    <Teleport to="body">
      <div
        v-if="videoModalUrl"
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/90 p-4"
        @click.self="closeVideoModal"
        data-testid="video-modal"
      >
        <button
          type="button"
          class="absolute right-4 top-4 flex h-10 w-10 items-center justify-center rounded-full bg-white/10 text-white transition-colors hover:bg-white/20"
          @click="closeVideoModal"
        >
          <X class="h-6 w-6" />
        </button>

        <div class="w-full max-w-3xl">
          <h3 class="text-white text-lg font-medium mb-3">{{ videoModalTitle }}</h3>
          <VideoPlayer
            :src="videoModalUrl"
            :hd-src="videoModalHdUrl"
            :poster="videoModalPoster"
            :label="videoModalTitle"
            variant="dark"
            autoplay
          />
        </div>
      </div>
    </Teleport>
  </div>
</template>
