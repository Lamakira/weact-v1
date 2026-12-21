<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { FileText, Image as ImageIcon, Link2, Upload, X } from 'lucide-vue-next'
import { PRICE_PROOF_MAX } from './ugc'

/**
 * Preuve de prix (#315) dans le formulaire de booking UGC et de mission UGC : photos ou PDF
 * (carte, devis, facture) et liens https://, 5 au plus en tout. Facultative. Le parent possède
 * les listes (v-model:files, v-model:links) et les envoie à la création (FormData).
 * Règles calquées sur le serveur : photo JPG ou PNG de 8 Mo au plus, PDF de 10 Mo au plus.
 */
const IMAGE_TYPES = ['image/jpeg', 'image/png']
const MB = 1024 * 1024
const IMAGE_MAX_BYTES = 8 * MB
const PDF_MAX_BYTES = 10 * MB

const props = withDefaults(
  defineProps<{
    files?: File[]
    links?: string[]
    error?: string
  }>(),
  { files: () => [], links: () => [], error: undefined },
)

const emit = defineEmits<{
  'update:files': [files: File[]]
  'update:links': [links: string[]]
}>()

const fileInputRef = ref<HTMLInputElement | null>(null)
const linkInputRef = ref<HTMLInputElement | null>(null)
const listRef = ref<HTMLUListElement | null>(null)
const addFileButtonRef = ref<HTMLButtonElement | null>(null)
const addLinkButtonRef = ref<HTMLButtonElement | null>(null)
const localError = ref<string | null>(null)
const linkOpen = ref(false)
const linkDraft = ref('')

const count = computed(() => props.files.length + props.links.length)
const isFull = computed(() => count.value >= PRICE_PROOF_MAX)
const displayedError = computed(() => localError.value || props.error)

function sizeLabel(bytes: number): string {
  if (bytes < MB) return `${Math.max(1, Math.round(bytes / 1024))} Ko`
  return `${(bytes / MB).toLocaleString('fr-FR', { maximumFractionDigits: 1 })} Mo`
}

function isPdf(file: File): boolean {
  return file.type === 'application/pdf'
}

function openFilePicker(): void {
  localError.value = null
  fileInputRef.value?.click()
}

function handleFileSelect(event: Event): void {
  const input = event.target as HTMLInputElement
  const selected = Array.from(input.files ?? [])
  input.value = '' // permet de reprendre le même fichier après un retrait
  if (selected.length === 0) return

  localError.value = null
  const accepted: File[] = []
  for (const file of selected) {
    if (count.value + accepted.length >= PRICE_PROOF_MAX) {
      localError.value = `Vous pouvez joindre au plus ${PRICE_PROOF_MAX} preuves de prix.`
      break
    }
    if (!isPdf(file) && !IMAGE_TYPES.includes(file.type)) {
      localError.value = 'Chaque preuve doit être une photo (JPG ou PNG) ou un PDF.'
      continue
    }
    if (isPdf(file) && file.size > PDF_MAX_BYTES) {
      localError.value = 'Chaque PDF ne doit pas dépasser 10 Mo.'
      continue
    }
    if (!isPdf(file) && file.size > IMAGE_MAX_BYTES) {
      localError.value = 'Chaque photo ne doit pas dépasser 8 Mo.'
      continue
    }
    accepted.push(file)
  }

  if (accepted.length > 0) emit('update:files', [...props.files, ...accepted])
}

async function openLink(): Promise<void> {
  localError.value = null
  linkOpen.value = true
  await nextTick()
  linkInputRef.value?.focus()
}

/** Ferme la saisie du lien et rend le focus au bouton qui l'a ouverte (ou au voisin). */
async function closeLink(): Promise<void> {
  linkOpen.value = false
  linkDraft.value = ''
  localError.value = null
  await nextTick()
  ;(addLinkButtonRef.value ?? addFileButtonRef.value)?.focus()
}

/** Après un retrait, le focus va au bouton « Retirer » voisin, sinon à « Ajouter un fichier ». */
async function focusAfterRemoval(position: number): Promise<void> {
  await nextTick()
  const buttons = listRef.value?.querySelectorAll<HTMLButtonElement>('[data-testid="price-proof-remove"]') ?? []
  const neighbour = buttons[Math.min(position, buttons.length - 1)]
  ;(neighbour ?? addFileButtonRef.value)?.focus()
}

function isHttpsUrl(value: string): boolean {
  if (!value.startsWith('https://')) return false
  try {
    return new URL(value).hostname.includes('.')
  } catch {
    return false
  }
}

function confirmLink(): void {
  const value = linkDraft.value.trim()
  if (!isHttpsUrl(value)) {
    localError.value = 'Le lien doit commencer par https://, par exemple https://votre-site.com.'
    linkInputRef.value?.focus()
    return
  }
  emit('update:links', [...props.links, value])
  void closeLink()
}

function removeFile(index: number): void {
  localError.value = null
  emit('update:files', props.files.filter((_, i) => i !== index))
  void focusAfterRemoval(index)
}

function removeLink(index: number): void {
  localError.value = null
  emit('update:links', props.links.filter((_, i) => i !== index))
  void focusAfterRemoval(props.files.length + index)
}
</script>

<template>
  <div data-testid="price-proof-field">
    <p class="text-xs font-medium text-gray-600">
      Preuve de prix <span class="font-normal text-gray-400">(facultative)</span>
    </p>
    <p class="mt-0.5 text-[13px] leading-[18px] text-gray-500 text-pretty">
      Photo ou PDF de votre carte, d’un devis ou d’une facture, ou un lien vers votre site. L’administrateur la voit, et la Face aussi dès que la conversation s’ouvre.
      Sans preuve, un administrateur vérifie votre demande avant de l’envoyer.
    </p>

    <ul v-if="count > 0" ref="listRef" class="mt-2 space-y-2">
      <li
        v-for="(file, index) in files"
        :key="`file-${index}-${file.name}`"
        class="flex items-center gap-2.5 rounded-lg border border-gray-200 bg-white py-2 pl-3 pr-2"
        data-testid="price-proof-item"
      >
        <component :is="isPdf(file) ? FileText : ImageIcon" :size="18" class="shrink-0 text-gray-600" aria-hidden="true" />
        <div class="flex min-w-0 flex-1 flex-col">
          <span class="truncate text-sm font-medium text-gray-900" :title="file.name">{{ file.name }}</span>
          <span class="text-xs text-gray-500">{{ isPdf(file) ? 'PDF' : 'Photo' }} · {{ sizeLabel(file.size) }}</span>
        </div>
        <button
          type="button"
          class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-gray-500 transition-colors hover:bg-gray-100 hover:text-gray-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600"
          :aria-label="`Retirer ${file.name}`"
          data-testid="price-proof-remove"
          @click="removeFile(index)"
        >
          <X :size="16" aria-hidden="true" />
        </button>
      </li>
      <li
        v-for="(link, index) in links"
        :key="`link-${index}-${link}`"
        class="flex items-center gap-2.5 rounded-lg border border-gray-200 bg-white py-2 pl-3 pr-2"
        data-testid="price-proof-item"
      >
        <Link2 :size="18" class="shrink-0 text-gray-600" aria-hidden="true" />
        <div class="flex min-w-0 flex-1 flex-col">
          <span class="truncate text-sm font-medium text-gray-900" :title="link">{{ link }}</span>
          <span class="text-xs text-gray-500">Lien</span>
        </div>
        <button
          type="button"
          class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-gray-500 transition-colors hover:bg-gray-100 hover:text-gray-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600"
          :aria-label="`Retirer ${link}`"
          data-testid="price-proof-remove"
          @click="removeLink(index)"
        >
          <X :size="16" aria-hidden="true" />
        </button>
      </li>
    </ul>

    <!-- Saisie d'un lien : ajoutée à la liste seulement si l'adresse est en https:// -->
    <div v-if="linkOpen" class="mt-2 rounded-lg border border-gray-200 bg-white p-3">
      <label for="price-proof-link" class="text-xs font-medium text-gray-600">Lien vers vos prix</label>
      <input
        id="price-proof-link"
        ref="linkInputRef"
        v-model="linkDraft"
        type="url"
        inputmode="url"
        name="price_proof_link"
        autocomplete="url"
        spellcheck="false"
        placeholder="https://votre-site.com/tarifs"
        class="mt-1 block min-h-11 w-full rounded-lg border border-gray-400 px-3 text-base text-gray-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600"
        data-testid="price-proof-link-input"
        @keydown.enter.prevent="confirmLink"
        @keydown.esc.prevent.stop="closeLink"
      />
      <div class="mt-2 flex flex-wrap gap-2">
        <button
          type="button"
          class="inline-flex min-h-11 items-center justify-center rounded-lg border border-weact bg-weact px-4 text-sm font-semibold text-white transition-colors hover:bg-weact-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2"
          data-testid="price-proof-link-confirm"
          @click="confirmLink"
        >
          Ajouter ce lien
        </button>
        <button
          type="button"
          class="inline-flex min-h-11 items-center justify-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600"
          @click="closeLink"
        >
          Annuler
        </button>
      </div>
    </div>

    <div v-if="!isFull && !linkOpen" class="mt-2 flex flex-wrap gap-2">
      <button
        ref="addFileButtonRef"
        type="button"
        class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600"
        data-testid="price-proof-add-file"
        @click="openFilePicker"
      >
        <Upload :size="16" aria-hidden="true" />Ajouter un fichier
      </button>
      <button
        ref="addLinkButtonRef"
        type="button"
        class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600"
        data-testid="price-proof-add-link"
        @click="openLink"
      >
        <Link2 :size="16" aria-hidden="true" />Ajouter un lien
      </button>
    </div>
    <p v-else-if="isFull" class="mt-2 text-xs text-gray-500">
      {{ PRICE_PROOF_MAX }} preuves au plus : retirez-en une pour en ajouter une autre.
    </p>

    <p v-if="!isFull" class="mt-1.5 text-[11px] text-gray-400">Photo JPG ou PNG de 8 Mo au plus, PDF de 10 Mo au plus.</p>

    <p v-if="displayedError" class="mt-1 text-sm text-red-600" role="alert" data-testid="price-proof-error">
      {{ displayedError }}
    </p>

    <input
      ref="fileInputRef"
      type="file"
      accept="image/jpeg,image/png,application/pdf"
      multiple
      class="hidden"
      data-testid="price-proof-file-input"
      @change="handleFileSelect"
    />
  </div>
</template>
