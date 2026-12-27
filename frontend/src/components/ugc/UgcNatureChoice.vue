<script setup lang="ts">
import type { UgcNature } from '@/features/booking/types'

/** « Que proposez-vous ? » : un produit expédié ou une prestation. Même choix au booking (#319) et à la mission (#333). */
const props = withDefaults(
  defineProps<{
    modelValue: UgcNature
    /** Mission : plusieurs Faces, donc « chaque Face ». */
    mission?: boolean
  }>(),
  { mission: false },
)

const emit = defineEmits<{ 'update:modelValue': [value: UgcNature] }>()

const options: Array<{ value: UgcNature; label: string; sub: string }> = [
  {
    value: 'product',
    label: 'Un produit',
    sub: props.mission ? 'Vous l’envoyez à chaque Face par un transporteur' : 'Vous l’envoyez à la Face par un transporteur',
  },
  {
    value: 'prestation',
    label: 'Une prestation',
    sub: props.mission ? 'Les Faces viennent chez vous, ou vous allez chez elles' : 'La Face vient chez vous, ou vous allez chez elle',
  },
]
</script>

<template>
  <fieldset class="min-w-0" data-testid="ugc-nature">
    <legend class="mb-1.5 text-xs font-medium text-gray-600">Que proposez-vous&nbsp;?</legend>
    <div class="flex flex-wrap gap-2">
      <label
        v-for="option in options"
        :key="option.value"
        class="flex min-h-11 min-w-0 flex-1 basis-48 cursor-pointer items-start gap-2.5 rounded-lg border px-3 py-2.5 text-sm transition-colors has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-weact/40"
        :class="modelValue === option.value ? 'border-weact bg-weact/5' : 'border-gray-300 bg-white hover:bg-gray-50'"
      >
        <input
          type="radio"
          name="ugc_nature"
          class="mt-0.5 h-4 w-4 shrink-0 accent-weact focus-visible:outline-none"
          :value="option.value"
          :checked="modelValue === option.value"
          :data-testid="`ugc-nature-${option.value}`"
          @change="emit('update:modelValue', option.value)"
        >
        <span class="flex min-w-0 flex-col gap-0.5">
          <span class="font-semibold text-gray-900">{{ option.label }}</span>
          <span class="text-[13px] leading-[18px] text-gray-500">{{ option.sub }}</span>
        </span>
      </label>
    </div>
  </fieldset>
</template>
