<script setup lang="ts">
import { computed, ref } from 'vue'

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

// « Effacer la taille de T-shirt » / « … de veste » : minuscule initiale sauf pour « T-shirt ».
const clearLabel = computed(() => {
  const name = props.label.charAt(1) === '-' ? props.label : props.label.charAt(0).toLowerCase() + props.label.slice(1)
  return `Effacer la taille de ${name}`
})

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
        :aria-label="clearLabel"
        class="inline-flex min-h-6 min-w-6 items-center justify-center rounded px-1 text-sm font-medium text-weact hover:text-[#146c7a] hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact"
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
        class="h-9 min-w-11 touch-manipulation pointer-coarse:h-11 rounded-lg border px-2.5 text-sm transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact focus-visible:ring-offset-1"
        :class="
          modelValue === option
            ? 'border-weact bg-weact/10 font-semibold text-[#146c7a] shadow-[inset_0_0_0_1px_var(--color-weact)]'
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
