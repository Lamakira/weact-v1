<script setup lang="ts">
import { onBeforeUnmount, ref, watch, type Component } from 'vue'
import { CircleAlert, Loader2, X } from 'lucide-vue-next'
import { useModalFocusTrap } from '@/composables/useModalFocusTrap'
import { useDismissOnDeactivate } from '@/composables/useDismissOnDeactivate'

/**
 * Fenêtre avant de fermer une place prestation (#337) : la Face renonce (maquette F4) ou le Producteur libère
 * (maquette P3). Une phrase, ce que l'action change point par point, puis les deux boutons. L'appelant fait
 * l'appel réseau ; le focus s'ouvre sur la fenêtre, jamais sur l'action.
 */
const props = withDefaults(defineProps<{
  isOpen: boolean
  title: string
  subtitle: string
  text: string
  points: { icon: Component; text: string }[]
  confirmText: string
  cancelText: string
  danger?: boolean
  submitting?: boolean
  /** Refus ou panne, lu dans la fenêtre restée ouverte. */
  failure?: string | null
  /** Refus définitif : réessayer ne sert à rien, il ne reste que la fermeture. */
  refused?: boolean
}>(), { danger: false, submitting: false, failure: null, refused: false })

const emit = defineEmits<{ confirm: []; close: [] }>()

const dialogRef = ref<HTMLDivElement | null>(null)
const { prepareModalFocus, restoreFocus, trapModalFocus } = useModalFocusTrap()

watch(
  () => props.isOpen,
  (open) => {
    if (open) void prepareModalFocus(dialogRef)
    else restoreFocus()
  },
  { flush: 'post' },
)
// Le bouton d'action disparaît avec un refus définitif : le focus reste dans la fenêtre.
watch(() => props.refused, (refused) => {
  if (refused) dialogRef.value?.focus()
})
onBeforeUnmount(() => {
  if (props.isOpen) restoreFocus()
})
useDismissOnDeactivate(() => props.isOpen, () => emit('close'))

function requestClose(): void {
  if (!props.submitting) emit('close')
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    event.stopPropagation()
    requestClose()
  } else if (event.key === 'Tab') {
    trapModalFocus(event, dialogRef.value)
  }
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="fixed inset-0 z-[200] flex items-end justify-center bg-black/50 sm:items-center sm:p-4"
      @click.self="requestClose"
    >
      <div
        ref="dialogRef"
        role="dialog"
        aria-modal="true"
        aria-labelledby="place-dialog-title"
        aria-describedby="place-dialog-text"
        tabindex="-1"
        class="flex max-h-[92dvh] w-full flex-col overflow-hidden rounded-t-2xl bg-white shadow-2xl focus:outline-none sm:max-w-[560px] sm:rounded-2xl"
        @keydown="onKeydown"
      >
        <header class="flex items-start justify-between gap-2 pt-4 pr-3 pl-4 sm:pt-5 sm:pr-4 sm:pl-6">
          <div class="flex min-w-0 flex-col gap-1">
            <h2 id="place-dialog-title" class="text-lg leading-6 font-bold text-balance text-gray-900">{{ title }}</h2>
            <p class="text-sm leading-5 text-pretty wrap-anywhere text-gray-500" data-testid="place-dialog-subtitle">{{ subtitle }}</p>
          </div>
          <button
            type="button"
            class="flex h-11 w-11 flex-none items-center justify-center rounded-lg text-gray-500 transition-colors hover:bg-gray-100 hover:text-gray-900 focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:outline-none"
            aria-label="Fermer"
            :disabled="submitting"
            @click="requestClose"
          >
            <X class="h-5 w-5" aria-hidden="true" />
          </button>
        </header>

        <div class="flex min-h-0 flex-1 flex-col gap-5 overflow-y-auto overscroll-contain px-4 py-4 text-sm leading-5 text-gray-700 sm:px-6 sm:py-5">
          <p id="place-dialog-text" class="text-pretty wrap-anywhere" data-testid="place-dialog-text">{{ text }}</p>
          <ul class="flex flex-col gap-2">
            <li v-for="point in points" :key="point.text" class="flex items-start gap-2.5">
              <component :is="point.icon" class="mt-0.5 h-4 w-4 flex-none text-gray-600" aria-hidden="true" />
              <span class="min-w-0 text-pretty">{{ point.text }}</span>
            </li>
          </ul>
        </div>

        <footer class="border-t border-gray-100 px-4 pt-3 pb-[calc(1.5rem+env(safe-area-inset-bottom,0px))] sm:px-6 sm:py-4">
          <p v-if="failure" role="alert" class="mb-3 flex items-start gap-1.5 text-sm leading-5 text-red-700">
            <CircleAlert class="mt-0.5 h-4 w-4 flex-none" aria-hidden="true" />
            <span class="min-w-0 text-pretty">{{ failure }}</span>
          </p>
          <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end sm:gap-2.5">
            <button
              type="button"
              class="min-h-11 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 focus-visible:outline-none disabled:text-gray-400"
              :disabled="submitting"
              data-testid="place-dialog-cancel"
              @click="requestClose"
            >
              {{ refused ? 'Fermer' : cancelText }}
            </button>
            <button
              v-if="!refused"
              type="button"
              class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg px-4 text-sm font-semibold text-white transition-colors focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none disabled:cursor-progress"
              :class="danger
                ? 'bg-red-700 hover:bg-red-800 active:bg-red-800 focus-visible:ring-red-700'
                : 'bg-weact-600 hover:bg-weact-700 active:bg-weact-700 focus-visible:ring-weact-600'"
              :disabled="submitting"
              data-testid="place-dialog-confirm"
              @click="emit('confirm')"
            >
              <Loader2 v-if="submitting" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
              {{ confirmText }}
            </button>
          </div>
        </footer>
      </div>
    </div>
  </Teleport>
</template>
