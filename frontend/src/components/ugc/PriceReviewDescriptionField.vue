<script setup lang="ts">
import { ref } from 'vue'
import { CircleAlert } from 'lucide-vue-next'

/** Description corrigée dans la fenêtre « Corriger et renvoyer » : celle de la demande, ou de la prestation. */
defineProps<{
  id: string
  label: string
  modelValue: string
  max: number
  error: string | null
  readonly: boolean
}>()

const emit = defineEmits<{ 'update:modelValue': [value: string] }>()

const textarea = ref<HTMLTextAreaElement | null>(null)
defineExpose({ focus: () => textarea.value?.focus() })
</script>

<template>
  <div>
    <label :for="id" class="block text-sm font-bold leading-5 text-gray-900">{{ label }}</label>
    <textarea
      :id="id"
      ref="textarea"
      :value="modelValue"
      rows="4"
      :maxlength="max"
      class="mt-1.5 block w-full rounded-lg border bg-white px-3 py-2 text-base text-gray-900 focus-visible:outline-none focus-visible:ring-2 sm:text-sm"
      :class="error ? 'border-red-600 focus-visible:ring-red-600' : 'border-gray-500 focus-visible:ring-weact-600'"
      :aria-invalid="error ? 'true' : undefined"
      :aria-describedby="error ? `${id}-error` : undefined"
      :readonly="readonly"
      :data-testid="id"
      @input="emit('update:modelValue', ($event.target as HTMLTextAreaElement).value)"
    />
    <p v-if="error" :id="`${id}-error`" class="mt-1.5 flex items-start gap-1.5 text-[13px] leading-[18px] text-red-700">
      <CircleAlert class="mt-0.5 h-3.5 w-3.5 flex-none" aria-hidden="true" />
      {{ error }}
    </p>
  </div>
</template>
