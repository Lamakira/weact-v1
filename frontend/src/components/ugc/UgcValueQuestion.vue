<script setup lang="ts">
import { computed, useId } from 'vue'
import { formatMoney } from '@/utils/money'
import { PRICE_VALUE_ANSWERS, type PriceValueAnswer } from './ugc'

/**
 * Question de valeur (#317, maquette F3), dans la confirmation de réception d'un deal du nouveau
 * régime. Un « Non » crée un signalement de fiabilité pour l'admin ; le Producteur ne voit jamais
 * la réponse, et le texte le dit à la Face.
 */
const props = defineProps<{
  modelValue: PriceValueAnswer | null
  /** Nom connu du Producteur ; null : « Le Producteur ». */
  producerName: string | null
  declaredValue: number | null
}>()

const emit = defineEmits<{
  'update:modelValue': [answer: PriceValueAnswer]
}>()

const name = useId()

const who = computed(() => props.producerName || 'Le Producteur')
const hint = computed(() => {
  const announced = props.declaredValue === null ? '' : `${who.value} annonce ${formatMoney(props.declaredValue)}. `
  return `${announced}${who.value} ne voit pas qui a répondu.`
})
</script>

<template>
  <fieldset class="min-w-0 border-0 p-0" data-testid="ugc-value-question">
    <legend class="mb-2 p-0 text-sm font-semibold text-gray-900">La valeur annoncée correspond-elle&nbsp;?</legend>
    <p class="text-[13px] leading-[18px] text-gray-500 text-pretty">{{ hint }}</p>
    <div class="mt-2 flex flex-wrap gap-2">
      <label
        v-for="answer in PRICE_VALUE_ANSWERS"
        :key="answer.value"
        class="flex min-h-11 flex-1 cursor-pointer items-center gap-2.5 whitespace-nowrap rounded-lg border px-3 py-2.5 text-sm text-gray-900 transition-colors has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-weact-600 has-[:focus-visible]:ring-offset-2"
        :class="modelValue === answer.value ? 'border-weact bg-weact-50' : 'border-gray-300 bg-white hover:bg-gray-50'"
        :data-testid="`ugc-value-answer-${answer.value}`"
      >
        <input
          type="radio"
          :name="name"
          :value="answer.value"
          :checked="modelValue === answer.value"
          class="h-[18px] w-[18px] shrink-0 accent-weact focus:outline-none"
          @change="emit('update:modelValue', answer.value)"
        />
        {{ answer.label }}
      </label>
    </div>
  </fieldset>
</template>
