<script setup lang="ts">
import { computed } from 'vue'
import type { UgcCompensationType } from './ugc'

const props = withDefaults(
  defineProps<{
    modelValue: UgcCompensationType
    /** Options affichées mais non sélectionnables (aria-disabled, sous-titre « Indisponible »). */
    disabledValues?: UgcCompensationType[]
    /** Booking prestation (#319) : mêmes formules, nommées « UGC prestation seule » et « UGC payant ». */
    prestation?: boolean
    /** Sous-titres en phrase, à la place des mentions courtes sur les vidéos (mission prestation, #333). */
    subtitles?: Record<UgcCompensationType, string>
  }>(),
  {
    disabledValues: () => [],
    prestation: false,
    subtitles: undefined,
  },
)

const emit = defineEmits<{
  'update:modelValue': [value: UgcCompensationType]
}>()

const options = computed<Array<{ value: UgcCompensationType; label: string; sub: string }>>(() => [
  { value: 'product', label: props.prestation ? 'UGC prestation seule' : 'Produit seul', sub: '2 vidéos fixes' },
  { value: 'hybrid', label: props.prestation ? 'UGC payant' : 'Produit + argent', sub: 'Nb vidéos libre' },
])

function isDisabled(value: UgcCompensationType): boolean {
  return props.disabledValues.includes(value)
}

function select(value: UgcCompensationType): void {
  if (isDisabled(value)) return
  emit('update:modelValue', value)
}
</script>

<template>
  <div class="inline-flex w-full gap-1 rounded-lg bg-gray-100 p-1" role="group" :aria-label="prestation ? 'Formule' : 'Type de compensation'">
    <button
      v-for="option in options"
      :key="option.value"
      type="button"
      :aria-pressed="modelValue === option.value"
      :aria-disabled="isDisabled(option.value) ? 'true' : undefined"
      :data-testid="`compensation-${option.value}`"
      class="flex flex-1 flex-col items-start gap-0.5 rounded-md px-4 py-2.5 text-left transition-all outline-none focus-visible:ring-2 focus-visible:ring-weact/40"
      :class="[
        isDisabled(option.value)
          ? 'cursor-not-allowed'
          : modelValue === option.value
            ? 'bg-white shadow-sm'
            : 'hover:bg-white/40',
      ]"
      @click="select(option.value)"
    >
      <span
        class="text-sm font-semibold"
        :class="
          isDisabled(option.value)
            ? 'text-gray-400'
            : modelValue === option.value ? 'text-gray-900' : 'text-gray-600'
        "
      >
        {{ option.label }}
      </span>
      <span v-if="subtitles && !isDisabled(option.value)" class="text-xs text-gray-500">{{ subtitles[option.value] }}</span>
      <span v-else class="text-[10px] font-medium uppercase tracking-wider text-gray-400">
        {{ isDisabled(option.value) ? 'Indisponible' : option.sub }}
      </span>
    </button>
  </div>
</template>
