<script setup lang="ts">
import { FloatingTextarea } from '@/components/ui/form'

/** Description d'une prestation, avec son compteur : ce que la Face reçoit. */
withDefaults(
  defineProps<{
    modelValue: string
    error?: string
    /** Mission : à distinguer de la description de la mission, et lue par chaque Face. */
    mission?: boolean
  }>(),
  { error: undefined, mission: false },
)

const emit = defineEmits<{ 'update:modelValue': [value: string] }>()
</script>

<template>
  <div>
    <FloatingTextarea
      id="prestation_description"
      :model-value="modelValue"
      :label="mission ? 'Description de la prestation' : 'Description'"
      :error="error"
      :maxlength="1000"
      :rows="3"
      required
      :aria-describedby="error ? 'prestation_description-error' : 'prestation_description-hint'"
      @update:model-value="emit('update:modelValue', $event)"
    />
    <p
      v-if="!error"
      id="prestation_description-hint"
      class="mt-1 flex justify-between gap-3 px-0.5 text-xs text-gray-500"
    >
      <span>{{ mission ? 'Ce que chaque Face reçoit, en quelques phrases.' : 'Ce que la Face reçoit, en quelques phrases.' }}</span>
      <span class="shrink-0 tabular-nums" data-testid="prestation-description-count">{{ modelValue.length }} / 1 000</span>
    </p>
  </div>
</template>
