<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { ImagePlus, X } from 'lucide-vue-next'

/**
 * Uploader de photos produit UGC (spec photos produit) — calque
 * AlbumPhotoUpload : jusqu'à 2 photos JPG/PNG de 8 Mo max, avec préviews
 * locales et retrait AVANT envoi (aucune édition après création, v1).
 * Le parent possède la liste (v-model) et l'envoie en FormData à la création.
 */
const MAX_SIZE_BYTES = 8 * 1024 * 1024
const ACCEPTED_TYPES = ['image/jpeg', 'image/png']

const props = withDefaults(
  defineProps<{
    modelValue?: File[]
    maxPhotos?: number
    error?: string
    /** Intitulé en gras (défaut spec A : « Photos du produit »). */
    title?: string
    /** Parenthèse d'aide à droite du titre (défaut spec A : « (facultatif, N max) »). */
    hint?: string
    /** Nom d'une photo pour le texte alternatif (« Photo du produit 1 ») ; « Photo de votre passage » pour une prestation. */
    photoLabel?: string
    /** Fin du refus au-delà du maximum : « photos du produit » ; « photos de votre passage » pour une prestation. */
    limitNoun?: string
  }>(),
  {
    modelValue: () => [],
    maxPhotos: 2,
    error: undefined,
    title: 'Photos du produit',
    hint: undefined,
    photoLabel: 'Photo du produit',
    limitNoun: 'photos du produit',
  },
)

// Défaut préservant l'affichage spec A quand aucun hint n'est passé.
const displayedHint = computed(() => props.hint ?? `(facultatif, ${props.maxPhotos} max)`)

const emit = defineEmits<{
  'update:modelValue': [files: File[]]
}>()

const fileInputRef = ref<HTMLInputElement | null>(null)
const localError = ref<string | null>(null)

// Préviews locales (une URL objet par fichier) — révoquées à chaque
// changement de liste et au démontage (pas de fuite mémoire).
const previews = ref<string[]>([])

watch(
  () => props.modelValue,
  (files) => {
    previews.value.forEach((url) => URL.revokeObjectURL(url))
    previews.value = files.map((file) => URL.createObjectURL(file))
  },
  { immediate: true },
)

onBeforeUnmount(() => {
  previews.value.forEach((url) => URL.revokeObjectURL(url))
})

const isFull = computed(() => props.modelValue.length >= props.maxPhotos)
// Le refus du dernier fichier choisi passe devant la demande du parent, qui reprend la main quand elle change.
const displayedError = computed(() => localError.value || props.error)
watch(
  () => props.error,
  (error) => {
    if (error) localError.value = null
  },
)

function triggerFileInput(): void {
  if (!isFull.value) {
    fileInputRef.value?.click()
  }
}

function handleFileSelect(event: Event): void {
  const input = event.target as HTMLInputElement
  const files = Array.from(input.files ?? [])
  // Reset pour permettre de resélectionner le même fichier après retrait.
  input.value = ''

  if (files.length === 0) return

  localError.value = null
  const accepted: File[] = []

  for (const file of files) {
    if (props.modelValue.length + accepted.length >= props.maxPhotos) {
      localError.value = `Vous ne pouvez joindre que ${props.maxPhotos} ${props.limitNoun}.`
      break
    }
    if (!ACCEPTED_TYPES.includes(file.type)) {
      localError.value = 'Chaque photo doit être au format JPG ou PNG.'
      continue
    }
    if (file.size > MAX_SIZE_BYTES) {
      localError.value = 'Chaque photo ne doit pas dépasser 8 Mo.'
      continue
    }
    accepted.push(file)
  }

  if (accepted.length > 0) {
    emit('update:modelValue', [...props.modelValue, ...accepted])
  }
}

function removePhoto(index: number): void {
  localError.value = null
  emit(
    'update:modelValue',
    props.modelValue.filter((_, i) => i !== index),
  )
}
</script>

<template>
  <div data-testid="product-photos-upload">
    <p class="mb-1.5 text-xs font-medium text-gray-600">
      {{ title }} <span class="font-normal text-gray-500">{{ displayedHint }}</span>
    </p>

    <!-- Préviews (grandes tuiles responsives, au-dessus de la zone d'ajout) -->
    <div v-if="previews.length" class="mb-3 grid grid-cols-2 gap-3 sm:grid-cols-3">
      <div
        v-for="(preview, index) in previews"
        :key="preview"
        class="relative aspect-[4/3] overflow-hidden rounded-lg border border-gray-200"
        data-testid="product-photo-preview"
      >
        <img :src="preview" :alt="`${photoLabel} ${index + 1}`" class="h-full w-full object-cover" />
        <button
          type="button"
          class="absolute right-1 top-1 flex h-6 w-6 items-center justify-center rounded-full bg-black/60 text-white transition-colors hover:bg-black/80 active:bg-black/90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-2 focus-visible:ring-offset-black/60 pointer-coarse:h-11 pointer-coarse:w-11"
          :aria-label="`Retirer la photo ${index + 1}`"
          data-testid="remove-product-photo"
          @click="removePhoto(index)"
        >
          <X :size="12" />
        </button>
      </div>
    </div>

    <!-- Zone d'ajout : pleine largeur, grande surface cliquable -->
    <button
      v-if="!isFull"
      type="button"
      class="flex w-full flex-col items-center justify-center gap-1.5 rounded-lg border-2 border-dashed border-gray-300 py-8 text-gray-600 transition-colors hover:border-weact hover:bg-weact/5 hover:text-weact focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2"
      data-testid="add-product-photo"
      @click="triggerFileInput"
    >
      <ImagePlus :size="26" />
      <span class="text-xs font-medium">Ajouter une photo</span>
    </button>

    <p class="mt-1.5 text-xs text-gray-500">Format JPG ou PNG. Taille max&nbsp;: 8&nbsp;Mo par photo.</p>

    <p
      v-if="displayedError"
      class="mt-1 text-sm text-red-600"
      role="alert"
      data-testid="product-photos-error"
    >
      {{ displayedError }}
    </p>

    <input
      ref="fileInputRef"
      type="file"
      accept="image/jpeg,image/png"
      multiple
      class="hidden"
      :disabled="isFull"
      data-testid="product-photos-input"
      @change="handleFileSelect"
    />
  </div>
</template>
