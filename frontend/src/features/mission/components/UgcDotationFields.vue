<script setup lang="ts">
import { computed } from 'vue'
import { createReusableTemplate } from '@vueuse/core'
import { Video, Package, Coins, Film, Wallet, Sparkles } from 'lucide-vue-next'
import { FloatingField } from '@/components/ui/form'
import {
  CompensationToggle,
  PrestationDescriptionField,
  PriceProofField,
  ProductPhotosUpload,
  UgcNatureChoice,
  UGC_PRESTATION_ON_SITE_DAYS,
  type UgcCompensationType,
} from '@/components/ugc'
import { UGC_PRESTATION_AVIS_DAYS } from '@/components/ugc/ugc'
import type { UgcNature } from '@/features/booking/types'

const props = withDefaults(
  defineProps<{
    compensationType: UgcCompensationType
    nomProduit: string
    valeurProduit: number | string | undefined
    nombreVideos: number | string | undefined
    montantRemuneration: number | string | undefined
    productPhotos?: File[]
    /** Upload uniquement à la création (v1) — masqué en mode édition. */
    showProductPhotos?: boolean
    /** Preuve de prix (#315) : fichiers et liens, facultatifs, création seulement (comme les photos). */
    priceProofFiles?: File[]
    priceProofLinks?: string[]
    priceProofError?: string
    compensationTypeError?: string
    nomProduitError?: string
    valeurProduitError?: string
    nombreVideosError?: string
    montantRemunerationError?: string
    productPhotosError?: string
    /** Prestation (#333) : nature et description ; lieu et période sont dans « Lieu et dates ». */
    nature?: UgcNature
    prestationDescription?: string
    prestationDescriptionError?: string
  }>(),
  {
    nature: 'product',
    prestationDescription: '',
    prestationDescriptionError: undefined,
    productPhotos: () => [],
    showProductPhotos: true,
    priceProofFiles: () => [],
    priceProofLinks: () => [],
    priceProofError: undefined,
    compensationTypeError: undefined,
    nomProduitError: undefined,
    valeurProduitError: undefined,
    nombreVideosError: undefined,
    montantRemunerationError: undefined,
    productPhotosError: undefined,
  },
)

const [DefineCompensationBlock, CompensationBlock] = createReusableTemplate()

const PRESTATION_SUBTITLES: Record<UgcCompensationType, string> = {
  product: 'La Face est payée par la prestation offerte',
  hybrid: 'La Face reçoit aussi une rémunération',
}

const isPrestation = computed(() => props.nature === 'prestation')

const emit = defineEmits<{
  'update:nature': [value: UgcNature]
  'update:prestationDescription': [value: string]
  'update:compensationType': [value: UgcCompensationType]
  'update:nomProduit': [value: string | number]
  'update:valeurProduit': [value: string | number]
  'update:nombreVideos': [value: string | number]
  'update:montantRemuneration': [value: string | number]
  'update:productPhotos': [value: File[]]
  'update:priceProofFiles': [value: File[]]
  'update:priceProofLinks': [value: string[]]
}>()
</script>

<template>
  <!-- Type de compensation : en tête pour un produit, après la preuve de prix pour une prestation -->
  <DefineCompensationBlock>
    <div>
      <p class="mb-1.5 text-xs font-medium text-gray-600">Type de compensation</p>
      <CompensationToggle
        :prestation="isPrestation"
        :subtitles="isPrestation ? PRESTATION_SUBTITLES : undefined"
        aria-label="Type de compensation"
        :model-value="compensationType"
        :aria-invalid="compensationTypeError ? 'true' : undefined"
        :aria-describedby="compensationTypeError ? 'type_compensation-error' : undefined"
        @update:model-value="emit('update:compensationType', $event)"
      />
      <p
        v-if="compensationTypeError"
        id="type_compensation-error"
        data-testid="type_compensation-error"
        class="mt-1 text-sm text-red-600"
      >
        {{ compensationTypeError }}
      </p>
    </div>
  </DefineCompensationBlock>

  <div class="space-y-4 rounded-xl bg-weact/[0.025] p-4" data-testid="ugc-dotation-fields">
    <!-- Header -->
    <div class="flex items-center gap-2">
      <Video :size="14" class="text-weact" />
      <div class="text-[10px] font-bold uppercase tracking-widest text-weact">Détails UGC</div>
      <div class="h-px flex-1 bg-weact/15" />
    </div>

    <!-- Nature (#333) : un produit expédié ou une prestation, création seulement -->
    <UgcNatureChoice v-if="showProductPhotos" :model-value="nature" mission @update:model-value="emit('update:nature', $event)" />

    <CompensationBlock v-if="!isPrestation" />

    <!-- Nom du produit, ou de la prestation -->
    <FloatingField
      id="nom_produit"
      :model-value="nomProduit"
      :label="isPrestation ? 'Nom de la prestation' : 'Nom du produit'"
      :icon="isPrestation ? Sparkles : Package"
      :error="nomProduitError"
      required
      @update:model-value="emit('update:nomProduit', $event)"
    />

    <PrestationDescriptionField
      v-if="isPrestation"
      :model-value="prestationDescription"
      :error="prestationDescriptionError"
      mission
      @update:model-value="emit('update:prestationDescription', $event)"
    />

    <!-- Photos du produit (1-2, obligatoires, création seulement — spec photos produit, symétrie réception Face) -->
    <ProductPhotosUpload
      v-if="showProductPhotos && !isPrestation"
      :model-value="productPhotos"
      :error="productPhotosError"
      hint="(obligatoire, 1 à 2)"
      @update:model-value="emit('update:productPhotos', $event)"
    />

    <!-- Valeur marchande, ou valeur déclarée de la prestation -->
    <div>
      <FloatingField
        id="valeur_produit"
        :model-value="valeurProduit ?? ''"
        type="number"
        :label="isPrestation ? 'Valeur déclarée (F CFA)' : 'Valeur marchande (F CFA)'"
        :icon="Coins"
        :error="valeurProduitError"
        required
        :aria-describedby="valeurProduitError ? 'valeur_produit-error' : isPrestation ? 'valeur_produit-hint' : undefined"
        @update:model-value="emit('update:valeurProduit', $event)"
      />
      <p v-if="isPrestation && !valeurProduitError" id="valeur_produit-hint" class="mt-1 px-0.5 text-xs text-gray-500">
        Le prix public de la prestation. La commission UGC se calcule sur cette valeur.
      </p>
    </div>

    <!-- Preuve de prix (#315) : photo, PDF ou lien, facultative, création seulement -->
    <PriceProofField
      v-if="showProductPhotos"
      :files="priceProofFiles"
      :links="priceProofLinks"
      :error="priceProofError"
      @update:files="emit('update:priceProofFiles', $event)"
      @update:links="emit('update:priceProofLinks', $event)"
    />

    <CompensationBlock v-if="isPrestation" />

    <!-- Nombre de vidéos : product verrouillé (les livrables le disent pour une prestation) / hybrid éditable -->
    <div v-if="compensationType === 'product' && !isPrestation">
      <p class="mb-1.5 text-xs font-medium text-gray-600">Nombre de vidéos</p>
      <div
        class="flex items-center justify-between rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-900"
      >
        <span class="font-semibold">2 vidéos</span>
        <span class="text-[11px] font-medium text-gray-500">1 Unboxing + 1 Avis</span>
      </div>
    </div>
    <FloatingField
      v-else-if="compensationType === 'hybrid'"
      id="nombre_videos"
      :model-value="nombreVideos ?? ''"
      type="number"
      label="Nombre de vidéos"
      :icon="Film"
      :error="nombreVideosError"
      required
      @update:model-value="emit('update:nombreVideos', $event)"
    />

    <!-- Montant de la rémunération Face (hybride uniquement) -->
    <FloatingField
      v-if="compensationType === 'hybrid'"
      id="montant_remuneration"
      :model-value="montantRemuneration ?? ''"
      type="number"
      :label="isPrestation ? 'Montant de la rémunération par Face' : 'Montant de la rémunération par face'"
      :icon="Wallet"
      :error="montantRemunerationError"
      required
      @update:model-value="emit('update:montantRemuneration', $event)"
    />

    <!-- Livrables attendus (descriptif statique — AC4) -->
    <div
      class="rounded-lg border border-weact/15 bg-weact/[0.03] p-3"
      data-testid="ugc-deliverables"
    >
      <p class="mb-2 text-[10px] font-bold uppercase tracking-widest text-weact">Livrables attendus</p>
      <ul class="space-y-1.5 text-xs text-gray-600">
        <li class="flex items-center justify-between">
          <span>{{ isPrestation ? '1. Vidéo sur place' : '1. Vidéo Unboxing' }}</span>
          <span class="font-medium text-gray-500">{{ isPrestation ? `${UGC_PRESTATION_ON_SITE_DAYS} jours après le passage` : 'à livrer sous 7 jours' }}</span>
        </li>
        <li class="flex items-center justify-between">
          <span>2. Vidéo Avis</span>
          <span class="text-right font-medium text-gray-500">{{ isPrestation ? `${UGC_PRESTATION_AVIS_DAYS} jours après la validation de la première` : 'à livrer sous 14 jours' }}</span>
        </li>
      </ul>
    </div>
  </div>
</template>
