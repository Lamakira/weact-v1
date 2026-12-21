<script setup lang="ts">
import { computed } from 'vue'
import { formatMoney } from '@/utils/money'
import { Video, Package, Coins, Film, Wallet, Info, MapPin, Sparkles } from 'lucide-vue-next'
import { FloatingDateField, FloatingField, FloatingTextarea } from '@/components/ui/form'
import type { PrestationLocation, UgcNature } from '../types'
import { PRESTATION_MAX_DAYS, PRESTATION_MIN_DAYS, prestationPeriodDays } from '@/components/ugc/prestationPeriod'
import { clothingSizeEntries, EMPTY_CLOTHING_SIZES, type ClothingSizes } from '@/features/face/clothingSizes'
import { ofName } from '@/components/ugc/ugcDisputeText'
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
    // Prestation (#319) : nature et champs propres ; nom et valeur restent nomProduit / valeurProduit.
    nature?: UgcNature
    prestationDescription?: string
    prestationLocation?: PrestationLocation | ''
    prestationAddress?: string
    validityStartsOn?: string
    validityEndsOn?: string
    /** Premier jour possible de la période (aujourd'hui au Bénin). */
    validityMin?: string
    prestationDescriptionError?: string
    prestationLocationError?: string
    prestationAddressError?: string
    validityStartsOnError?: string
    validityEndsOnError?: string
  }>(),
  {
    nature: 'product',
    prestationDescription: '',
    prestationLocation: '',
    prestationAddress: '',
    validityStartsOn: '',
    validityEndsOn: '',
    validityMin: undefined,
    prestationDescriptionError: undefined,
    prestationLocationError: undefined,
    prestationAddressError: undefined,
    validityStartsOnError: undefined,
    validityEndsOnError: undefined,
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

const isPrestation = computed(() => props.nature === 'prestation')

/** « 30 jours » sous les dates, tant que la période se lit. */
const periodDays = computed(() => prestationPeriodDays(props.validityStartsOn, props.validityEndsOn))
const periodError = computed(() => props.validityStartsOnError || props.validityEndsOnError)

const NATURE_OPTIONS: Array<{ value: UgcNature; label: string; sub: string }> = [
  { value: 'product', label: 'Un produit', sub: 'Vous l’envoyez à la Face par un transporteur' },
  { value: 'prestation', label: 'Une prestation', sub: 'La Face vient chez vous, ou vous allez chez elle' },
]

const LOCATION_OPTIONS: Array<{ value: PrestationLocation; label: string }> = [
  { value: 'on_site', label: 'Sur place, chez vous' },
  { value: 'at_face_home', label: 'À domicile, chez la Face' },
]

const emit = defineEmits<{
  'update:nature': [value: UgcNature]
  'update:prestationDescription': [value: string]
  'update:prestationLocation': [value: PrestationLocation]
  'update:prestationAddress': [value: string]
  'update:validityStartsOn': [value: string]
  'update:validityEndsOn': [value: string]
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

    <!-- Nature (#319) : un produit expédié ou une prestation -->
    <fieldset class="min-w-0" data-testid="ugc-nature">
      <legend class="mb-1.5 text-xs font-medium text-gray-600">Que proposez-vous ?</legend>
      <div class="flex flex-wrap gap-2">
        <label
          v-for="option in NATURE_OPTIONS"
          :key="option.value"
          class="flex min-h-11 min-w-0 flex-1 basis-48 cursor-pointer items-start gap-2.5 rounded-lg border px-3 py-2.5 text-sm transition-colors has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-weact/40"
          :class="nature === option.value ? 'border-weact bg-weact/5' : 'border-gray-300 bg-white hover:bg-gray-50'"
        >
          <input
            type="radio"
            name="ugc_nature"
            class="mt-0.5 h-4 w-4 shrink-0 accent-weact focus-visible:outline-none"
            :value="option.value"
            :checked="nature === option.value"
            :data-testid="`ugc-nature-${option.value}`"
            @change="emit('update:nature', option.value)"
          >
          <span class="flex min-w-0 flex-col gap-0.5">
            <span class="font-semibold text-gray-900">{{ option.label }}</span>
            <span class="text-[13px] leading-[18px] text-gray-500">{{ option.sub }}</span>
          </span>
        </label>
      </div>
    </fieldset>

    <!-- Type de compensation (produit : en tête, comme avant) -->
    <div v-if="!isPrestation">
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

    <template v-if="isPrestation">
      <!-- Description : ce que la Face reçoit -->
      <div>
        <FloatingTextarea
          id="prestation_description"
          :model-value="prestationDescription"
          label="Description"
          :error="prestationDescriptionError"
          :maxlength="1000"
          :rows="3"
          required
          :aria-describedby="prestationDescriptionError ? 'prestation_description-error' : 'prestation_description-hint'"
          @update:model-value="emit('update:prestationDescription', $event)"
        />
        <p
          v-if="!prestationDescriptionError"
          id="prestation_description-hint"
          class="mt-1 flex justify-between gap-3 px-0.5 text-xs text-gray-500"
        >
          <span>Ce que la Face reçoit, en quelques phrases.</span>
          <span class="shrink-0 tabular-nums" data-testid="prestation-description-count">{{ prestationDescription.length }} / 1 000</span>
        </p>
      </div>
    </template>

    <template v-else>
      <!-- Rappel des tailles de la Face (rien si aucune n'est renseignée) -->
      <p
        v-if="sizeEntries.length"
        class="rounded-lg border border-gray-200 bg-white px-3 py-2.5 text-[13px] text-gray-700"
        data-testid="ugc-face-sizes"
      >
        Tailles {{ ofName(faceName) }}&nbsp;:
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
    </template>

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
        @update:model-value="emit('update:valeurProduit', $event)"
      />
      <p v-if="isPrestation && !valeurProduitError" class="mt-1 px-0.5 text-xs text-gray-500">
        Le prix public de la prestation. La commission UGC se calcule sur cette valeur.
      </p>
    </div>

    <template v-if="isPrestation">
      <!-- Lieu : sur place ou à domicile -->
      <fieldset class="min-w-0" data-testid="prestation-location">
        <legend class="mb-1.5 text-xs font-medium text-gray-600">Où se passe la prestation ?</legend>
        <div class="flex flex-wrap gap-2">
          <label
            v-for="option in LOCATION_OPTIONS"
            :key="option.value"
            class="flex min-h-11 min-w-0 flex-1 basis-48 cursor-pointer items-center gap-2.5 rounded-lg border px-3 py-2.5 text-sm text-gray-900 transition-colors has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-weact/40"
            :class="prestationLocation === option.value ? 'border-weact bg-weact/5' : 'border-gray-300 bg-white hover:bg-gray-50'"
          >
            <input
              type="radio"
              name="prestation_location"
              class="h-4 w-4 shrink-0 accent-weact focus-visible:outline-none"
              :value="option.value"
              :checked="prestationLocation === option.value"
              :data-testid="`prestation-location-${option.value}`"
              @change="emit('update:prestationLocation', option.value)"
            >
            {{ option.label }}
          </label>
        </div>
        <p
          v-if="prestationLocationError"
          class="mt-1 px-0.5 text-xs text-red-600"
          role="alert"
          data-testid="prestation-location-error"
        >
          {{ prestationLocationError }}
        </p>
      </fieldset>

      <!-- Adresse (sur place) ou ville de la Face (à domicile) -->
      <div>
        <FloatingField
          id="prestation_address"
          :model-value="prestationAddress"
          :label="prestationLocation === 'at_face_home' ? 'Ville de la Face' : 'Adresse'"
          :icon="MapPin"
          :error="prestationAddressError"
          required
          @update:model-value="emit('update:prestationAddress', String($event))"
        />
        <p
          v-if="prestationLocation === 'at_face_home' && !prestationAddressError"
          class="mt-1 px-0.5 text-xs text-gray-500"
        >
          La Face vous donne son adresse dans la conversation.
        </p>
      </div>

      <!-- Période de validité : 7 à 60 jours -->
      <div data-testid="prestation-period">
        <p class="text-xs font-medium text-gray-600">Période de validité</p>
        <p class="mb-2 mt-0.5 text-xs text-gray-500">
          Entre {{ PRESTATION_MIN_DAYS }} et {{ PRESTATION_MAX_DAYS }} jours. La Face passe quand elle veut dans cette période ; vous fixez le créneau ensemble dans la conversation.
        </p>
        <div class="grid grid-cols-2 items-start gap-3">
          <FloatingDateField
            id="validity_starts_on"
            :model-value="validityStartsOn"
            label="Du"
            :min="validityMin"
            :error="validityStartsOnError"
            required
            @update:model-value="emit('update:validityStartsOn', $event)"
          />
          <FloatingDateField
            id="validity_ends_on"
            :model-value="validityEndsOn"
            label="Au"
            :min="validityStartsOn || validityMin"
            :error="validityEndsOnError"
            required
            @update:model-value="emit('update:validityEndsOn', $event)"
          />
        </div>
        <p v-if="periodDays && !periodError" class="mt-1 px-0.5 text-xs text-gray-500" data-testid="prestation-period-days">
          {{ periodDays }} jours
        </p>
      </div>
    </template>

    <!-- Preuve de prix (#315) : photo, PDF ou lien, facultative -->
    <PriceProofField
      :files="priceProofFiles"
      :links="priceProofLinks"
      :error="priceProofError"
      @update:files="emit('update:priceProofFiles', $event)"
      @update:links="emit('update:priceProofLinks', $event)"
    />

    <!-- Formule d'une prestation (#319) : mêmes formules qu'un produit, autres noms -->
    <div v-if="isPrestation">
      <p class="mb-1.5 text-xs font-medium text-gray-600">Formule</p>
      <CompensationToggle
        :model-value="compensationType"
        :disabled-values="paidOnly ? ['product'] : []"
        prestation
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

    <!-- Nombre de vidéos -->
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
