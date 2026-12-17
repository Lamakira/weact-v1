<script setup lang="ts">
import { computed, reactive, watch } from 'vue'
import type { PhysicalCharacteristicsInfo, PhysicalCharacteristicsPayload } from '../types'
import ClothingSizeRadioGroup from './ClothingSizeRadioGroup.vue'
import { FloatingField } from '@/components/ui/form'
import { Ruler, Weight } from 'lucide-vue-next'

const props = defineProps<{
  physicalCharacteristicsInfo: PhysicalCharacteristicsInfo | null
  isSaving: boolean
  error: string | null
}>()

const emit = defineEmits<{
  (e: 'save', data: PhysicalCharacteristicsPayload): void
  (e: 'retry'): void
}>()

const form = reactive({
  taille: '' as string | number,
  poids: '' as string | number,
  taille_tshirt: null as string | null,
  taille_veste: null as string | null,
  // Les <select> natifs portent des chaînes : '' = non renseignée.
  taille_pantalon: '' as string | number,
  pointure: '' as string | number,
})

// Les listes viennent de l'API : le serveur reste la seule source des valeurs permises.
const sizeOptions = computed(
  () => props.physicalCharacteristicsInfo?.size_options ?? { tshirt: [], veste: [], pantalon: [], pointure: [] },
)

// Watch for physicalCharacteristicsInfo changes and update form
watch(
  () => props.physicalCharacteristicsInfo,
  (info) => {
    if (info) {
      form.taille = info.taille ?? ''
      form.poids = info.poids ?? ''
      form.taille_tshirt = info.taille_tshirt ?? null
      form.taille_veste = info.taille_veste ?? null
      form.taille_pantalon = info.taille_pantalon ?? ''
      form.pointure = info.pointure ?? ''
    }
  },
  { immediate: true },
)

// Avant le chargement, ou après son échec, les champs vides ne disent rien du profil : les enregistrer
// effacerait le poids et les tailles.
const isLoaded = computed(() => props.physicalCharacteristicsInfo !== null)

const handleSubmit = () => {
  if (!isLoaded.value) return

  emit('save', {
    taille: form.taille === '' ? null : Number(form.taille),
    poids: form.poids === '' ? null : Number(form.poids),
    taille_tshirt: form.taille_tshirt,
    taille_veste: form.taille_veste,
    taille_pantalon: form.taille_pantalon === '' ? null : Number(form.taille_pantalon),
    pointure: form.pointure === '' ? null : Number(form.pointure),
  })
}
</script>

<template>
  <form @submit.prevent="handleSubmit" class="space-y-4" novalidate>
    <!-- Error State -->
    <div
      v-if="error"
      class="p-3 bg-red-50 border border-red-200 rounded-lg flex items-center gap-2"
      role="alert"
      data-testid="error-message"
    >
      <svg
        xmlns="http://www.w3.org/2000/svg"
        class="h-5 w-5 text-red-500 flex-shrink-0"
        viewBox="0 0 20 20"
        fill="currentColor"
      >
        <path
          fill-rule="evenodd"
          d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z"
          clip-rule="evenodd"
        />
      </svg>
      <span class="text-sm text-red-700 font-medium">{{ error }}</span>
      <button
        v-if="!isLoaded"
        type="button"
        class="ml-auto shrink-0 rounded px-2 py-1 text-sm font-semibold text-red-700 underline hover:no-underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red-500"
        data-testid="retry-button"
        @click="emit('retry')"
      >
        Réessayer
      </button>
    </div>
    <p v-else-if="!isLoaded" class="text-sm text-gray-600" role="status" data-testid="loading-message">
      Chargement de vos mensurations…
    </p>

    <!-- Physical Characteristics Grid -->
    <fieldset :disabled="!isLoaded" class="grid grid-cols-1 md:grid-cols-2 gap-4">
      <legend class="sr-only">Mensurations</legend>
      <FloatingField
        id="taille"
        v-model="form.taille"
        type="number"
        label="Stature (cm)"
        :icon="Ruler"
        min="50"
        max="300"
        step="1"
        data-testid="taille-input"
      />
      <FloatingField
        id="poids"
        v-model="form.poids"
        type="number"
        label="Poids (kg)"
        :icon="Weight"
        min="20"
        max="500"
        step="1"
        data-testid="poids-input"
      />
    </fieldset>

    <!-- Tailles de vêtement : facultatives, visibles des producteurs connectés -->
    <fieldset :disabled="!isLoaded" class="space-y-4 pt-2" data-testid="clothing-sizes">
      <legend class="text-sm font-semibold text-gray-900">Tailles de vêtement</legend>
      <p class="-mt-2 text-sm text-gray-500">
        Facultatif. Visible seulement par les producteurs connectés.
      </p>
      <ClothingSizeRadioGroup
        id="taille-tshirt"
        v-model="form.taille_tshirt"
        label="T-shirt"
        :options="sizeOptions.tshirt"
      />
      <ClothingSizeRadioGroup
        id="taille-veste"
        v-model="form.taille_veste"
        label="Veste"
        :options="sizeOptions.veste"
      />
      <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
        <div>
          <label for="taille-pantalon" class="mb-1.5 block text-sm font-medium text-gray-700">
            Pantalon (taille EU)
          </label>
          <select
            id="taille-pantalon"
            v-model="form.taille_pantalon"
            class="h-[46px] w-full rounded-lg border border-gray-300 bg-white px-3 text-base text-gray-900 focus-visible:border-[#198496] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#198496]/30"
            data-testid="taille-pantalon-select"
          >
            <option value="">Non renseignée</option>
            <option v-for="size in sizeOptions.pantalon" :key="size" :value="size">{{ size }}</option>
          </select>
        </div>
        <div>
          <label for="pointure" class="mb-1.5 block text-sm font-medium text-gray-700">
            Pointure (EU)
          </label>
          <select
            id="pointure"
            v-model="form.pointure"
            class="h-[46px] w-full rounded-lg border border-gray-300 bg-white px-3 text-base text-gray-900 focus-visible:border-[#198496] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#198496]/30"
            data-testid="pointure-select"
          >
            <option value="">Non renseignée</option>
            <option v-for="size in sizeOptions.pointure" :key="size" :value="size">{{ size }}</option>
          </select>
        </div>
      </div>
    </fieldset>

    <!-- Action Button -->
    <div class="pt-4 flex justify-end">
      <button
        type="submit"
        :disabled="isSaving || !isLoaded"
        class="inline-flex items-center justify-center px-6 py-2.5 bg-teal-600 text-white text-sm font-medium rounded-lg hover:bg-teal-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-teal-600 disabled:opacity-50 disabled:cursor-not-allowed transition-all shadow-sm"
        data-testid="save-button"
      >
        <svg
          v-if="isSaving"
          class="animate-spin -ml-1 mr-2 h-4 w-4 text-white"
          fill="none"
          viewBox="0 0 24 24"
        >
          <circle
            class="opacity-25"
            cx="12"
            cy="12"
            r="10"
            stroke="currentColor"
            stroke-width="4"
          ></circle>
          <path
            class="opacity-75"
            fill="currentColor"
            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
          ></path>
        </svg>
        {{ isSaving ? 'Enregistrement...' : 'Enregistrer' }}
      </button>
    </div>
  </form>
</template>
