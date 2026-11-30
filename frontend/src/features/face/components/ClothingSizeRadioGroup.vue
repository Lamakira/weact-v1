<script setup lang="ts">
import { ref } from 'vue'

const props = defineProps<{
  /** Identifiant unique du groupe (ids des boutons et du libellé) */
  id: string
  label: string
  options: string[]
  modelValue: string | null
}>()

const emit = defineEmits<{
  (e: 'update:modelValue', value: string | null): void
}>()

const buttons = ref<HTMLButtonElement[]>([])

// Recliquer la taille choisie la retire : le champ est facultatif.
const choose = (option: string) => {
  emit('update:modelValue', props.modelValue === option ? null : option)
}

// Un seul bouton dans l'ordre de tabulation : la taille choisie, sinon le premier.
const isTabStop = (option: string, index: number) =>
  props.modelValue === null ? index === 0 : props.modelValue === option

// Flèches : on se déplace dans la liste et on choisit la taille atteinte (motif WAI-ARIA radiogroup).
const onKeydown = (event: KeyboardEvent, index: number) => {
  const last = props.options.length - 1
  let next: number | null = null
  if (event.key === 'ArrowRight' || event.key === 'ArrowDown') next = index === last ? 0 : index + 1
  else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') next = index === 0 ? last : index - 1
  else if (event.key === 'Home') next = 0
  else if (event.key === 'End') next = last
  if (next === null) return
  event.preventDefault()
  emit('update:modelValue', props.options[next] ?? null)
  buttons.value[next]?.focus()
}
</script>

<template>
  <div :data-testid="`${id}-group`">
    <div class="mb-1.5 flex items-center justify-between">
      <span :id="`${id}-label`" class="text-sm font-medium text-gray-700">{{ label }}</span>
      <button
        v-if="modelValue !== null"
        type="button"
        class="rounded px-1 text-sm font-medium text-[#198496] hover:text-[#146c7a] hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#198496]"
        :data-testid="`${id}-clear`"
        @click="emit('update:modelValue', null)"
      >
        Effacer
      </button>
    </div>
    <div
      role="radiogroup"
      :aria-labelledby="`${id}-label`"
      class="flex flex-wrap gap-1.5"
      :data-testid="`${id}-radiogroup`"
    >
      <button
        v-for="(option, index) in options"
        :key="option"
        :ref="(el) => { if (el) buttons[index] = el as HTMLButtonElement }"
        type="button"
        role="radio"
        :aria-checked="modelValue === option"
        :tabindex="isTabStop(option, index) ? 0 : -1"
        class="h-9 min-w-11 touch-manipulation rounded-lg border px-2.5 text-sm transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#198496] focus-visible:ring-offset-1"
        :class="
          modelValue === option
            ? 'border-[#198496] bg-[#198496]/10 font-semibold text-[#146c7a] shadow-[inset_0_0_0_1px_#198496]'
            : 'border-gray-200 bg-white font-medium text-gray-700 hover:border-gray-300 hover:bg-gray-50'
        "
        :data-testid="`${id}-option-${option}`"
        @click="choose(option)"
        @keydown="onKeydown($event, index)"
      >
        {{ option }}
      </button>
    </div>
  </div>
</template>
