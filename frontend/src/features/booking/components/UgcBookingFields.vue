<script setup lang="ts">
import { computed } from 'vue'
import { formatMoney } from '@/utils/money'
import { Video, Package, Coins, Film, Wallet, Info } from 'lucide-vue-next'
import { FloatingField } from '@/components/ui/form'
import { clothingSizeEntries, EMPTY_CLOTHING_SIZES, type ClothingSizes } from '@/features/face/clothingSizes'
import { CompensationToggle, PriceProofField, ProductPhotosUpload, type UgcCompensationType } from '@/components/ugc'

const props = withDefaults(
  defineProps<{
    compensationType: UgcCompensationType
    nomProduit: string
    valeurProduit: number | string | undefined
    nombreVideos: number | string | undefined
    montantRemuneration: number | string | undefined
    productPhotos?: File[]
    /** Preuve de prix (#315) : fichiers et liens, facultatifs. */
    priceProofFiles?: File[]
    priceProofLinks?: string[]
    nomProduitError?: string
    valeurProduitError?: string
    nombreVideosError?: string
    montantRemunerationError?: string
    productPhotosError?: string
    priceProofError?: string
    compensationTypeError?: string
    /** Face en « UGC payants uniquement » : produit seul indisponible, minimum de rémunération. */
    paidOnly?: boolean
    paidOnlyMinAmount?: number | null
    faceName?: string
    /** Tailles de la Face, rappelées sous le nom du produit ; rien si aucune n'est renseignée. */
    clothingSizes?: ClothingSizes
  }>(),
  {
    productPhotos: () => [],
    priceProofFiles: () => [],
    priceProofLinks: () => [],
    nomProduitError: undefined,
    valeurProduitError: undefined,
    nombreVideosError: undefined,
    montantRemunerationError: undefined,
    productPhotosError: undefined,
    priceProofError: undefined,
    compensationTypeError: undefined,
    paidOnly: false,
    paidOnlyMinAmount: null,
    faceName: 'Cette Face',
    clothingSizes: () => ({ ...EMPTY_CLOTHING_SIZES }),
  },
)

const minAmountLabel = computed(() =>
  props.paidOnlyMinAmount == null ? null : formatMoney(props.paidOnlyMinAmount),
)

// Tailles renseignées, une par morceau : libellé et valeur séparés pour mettre la valeur en gras.
const sizeEntries = computed(() => clothingSizeEntries(props.clothingSizes))

const emit = defineEmits<{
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
  <div class="space-y-4 rounded-xl bg-weact/[0.025] p-4" data-testid="ugc-booking-fields">
    <!-- Section header -->
    <div class="flex items-center gap-2">
      <Video :size="14" class="text-weact" />
      <div class="text-[10px] font-bold uppercase tracking-widest text-weact">Détails UGC</div>
      <div class="h-px flex-1 bg-weact/15" />
    </div>

    <!-- Type de compensation -->
    <div>
      <p class="mb-1.5 text-xs font-medium text-gray-600">Type de compensation</p>
      <CompensationToggle
        :model-value="compensationType"
        :disabled-values="paidOnly ? ['product'] : []"
        @update:model-value="emit('update:compensationType', $event)"
      />
      <div
        v-if="paidOnly"
        class="mt-2 flex items-start gap-2 rounded-lg border border-weact/25 bg-white px-3 py-2.5 text-[13px] text-gray-700"
        data-testid="ugc-paid-only-notice"
      >
        <Info :size="14" class="mt-0.5 shrink-0 text-weact" aria-hidden="true" />
        <span>
          {{ faceName }} accepte uniquement les UGC payants : ajoutez une rémunération<template v-if="minAmountLabel"> d'au moins {{ minAmountLabel }}</template>.
        </span>
      </div>
      <p
        v-if="compensationTypeError"
        class="mt-1 px-0.5 text-xs text-red-600"
        role="alert"
        data-testid="compensation-type-error"
      >
        {{ compensationTypeError }}
      </p>
    </div>

    <!-- Nom du produit -->
    <FloatingField
      id="nom_produit"
      :model-value="nomProduit"
      label="Nom du produit"
      :icon="Package"
      :error="nomProduitError"
      required
      @update:model-value="emit('update:nomProduit', $event)"
    />

    <!-- Rappel des tailles de la Face (rien si aucune n'est renseignée) -->
    <p
      v-if="sizeEntries.length"
      class="rounded-lg border border-gray-200 bg-white px-3 py-2.5 text-[13px] text-gray-700"
      data-testid="ugc-face-sizes"
    >
      Tailles de {{ faceName }} :
      <template v-for="({ label, value }, index) in sizeEntries" :key="label">
        <template v-if="index > 0"> · </template>{{ label }} <strong class="font-semibold">{{ value }}</strong>
      </template>
    </p>

    <!-- Photos du produit (1-2, obligatoires — spec photos produit, symétrie réception Face) -->
    <ProductPhotosUpload
      :model-value="productPhotos"
      :error="productPhotosError"
      hint="(obligatoire, 1 à 2)"
      @update:model-value="emit('update:productPhotos', $event)"
    />

    <!-- Valeur marchande -->
    <FloatingField
      id="valeur_produit"
      :model-value="valeurProduit ?? ''"
      type="number"
      label="Valeur marchande (F CFA)"
      :icon="Coins"
      :error="valeurProduitError"
      required
      @update:model-value="emit('update:valeurProduit', $event)"
    />

    <!-- Preuve de prix (#315) : photo, PDF ou lien, facultative -->
    <PriceProofField
      :files="priceProofFiles"
      :links="priceProofLinks"
      :error="priceProofError"
      @update:files="emit('update:priceProofFiles', $event)"
      @update:links="emit('update:priceProofLinks', $event)"
    />

    <!-- Nombre de vidéos -->
    <div v-if="compensationType === 'product'">
      <p class="mb-1.5 text-xs font-medium text-gray-600">Nombre de vidéos</p>
      <div
        class="flex items-center justify-between rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-900"
      >
        <span class="font-semibold">2 vidéos</span>
        <span class="text-[11px] font-medium text-gray-500">1 Unboxing + 1 Avis</span>
      </div>
    </div>
    <FloatingField
      v-else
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
    <div v-if="compensationType === 'hybrid'">
      <FloatingField
        id="montant_remuneration"
        :model-value="montantRemuneration ?? ''"
        type="number"
        label="Montant de la rémunération Face"
        :icon="Wallet"
        :error="montantRemunerationError"
        required
        @update:model-value="emit('update:montantRemuneration', $event)"
      />
      <p
        v-if="paidOnly && minAmountLabel && !montantRemunerationError"
        class="mt-1 px-0.5 text-xs text-gray-500"
        data-testid="ugc-paid-only-min-hint"
      >
        Minimum {{ minAmountLabel }} pour cette Face
      </p>
    </div>
  </div>
</template>
