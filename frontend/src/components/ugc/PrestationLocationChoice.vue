<script setup lang="ts">
import type { PrestationLocation } from '@/features/booking/types'

/** « Où se passe la prestation ? » : sur place ou à domicile. */
withDefaults(
  defineProps<{
    modelValue: PrestationLocation | ''
    error?: string
  }>(),
  { error: undefined },
)

const emit = defineEmits<{ 'update:modelValue': [value: PrestationLocation] }>()

const OPTIONS: Array<{ value: PrestationLocation; label: string }> = [
  { value: 'on_site', label: 'Sur place, chez vous' },
  { value: 'at_face_home', label: 'À domicile, chez la Face' },
]
</script>

<template>
  <fieldset class="min-w-0" data-testid="prestation-location">
    <legend class="mb-1.5 text-xs font-medium text-gray-600">Où se passe la prestation&nbsp;?</legend>
    <div class="flex flex-wrap gap-2">
      <label
        v-for="option in OPTIONS"
        :key="option.value"
        class="flex min-h-11 min-w-0 flex-1 basis-48 cursor-pointer items-center gap-2.5 rounded-lg border px-3 py-2.5 text-sm text-gray-900 transition-colors has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-weact/40"
        :class="modelValue === option.value ? 'border-weact bg-weact/5' : 'border-gray-300 bg-white hover:bg-gray-50'"
      >
        <input
          type="radio"
          name="prestation_location"
          class="h-4 w-4 shrink-0 accent-weact focus-visible:outline-none"
          :value="option.value"
          :checked="modelValue === option.value"
          :data-testid="`prestation-location-${option.value}`"
          @change="emit('update:modelValue', option.value)"
        >
        {{ option.label }}
      </label>
    </div>
    <p
      v-if="error"
      class="mt-1 px-0.5 text-xs text-red-600"
      role="alert"
      data-testid="prestation-location-error"
    >
      {{ error }}
    </p>
  </fieldset>
</template>
